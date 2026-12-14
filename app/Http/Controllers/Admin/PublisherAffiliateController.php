<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GlobalSetting;
use App\Models\Publisher;
use App\Models\PublisherAffiliateCommission;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Reporting\AffiliateTerms;
use App\Services\Reporting\PublisherAffiliateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class PublisherAffiliateController extends Controller
{
    public function index(Request $request, PublisherAffiliateService $affiliates): View
    {
        $publishers = Publisher::withoutGlobalScope('organization')
            ->with('referrer')
            ->withCount('referrals')
            ->orderByDesc('referrals_count')
            ->orderBy('display_name')
            ->paginate(50, ['*'], 'publishers_page');

        $commissions = PublisherAffiliateCommission::query()
            ->with(['referrer', 'referredPublisher', 'period', 'sourceStatement'])
            ->latest('created_at')->orderByDesc('id')
            ->paginate(50, ['*'], 'ledger_page');

        return view('admin.publisher-affiliates.index', [
            'publishers' => $publishers,
            'commissions' => $commissions,
            'defaultRateBp' => $affiliates->defaultRateBp(),
            'publisherOptions' => Publisher::withoutGlobalScope('organization')->orderBy('display_name')
                ->get(['id', 'display_name', 'referral_code', 'referred_by_publisher_id', 'affiliate_commission_override_bp']),
        ]);
    }

    public function updateSettings(Request $request, AuditRecorder $audit): RedirectResponse
    {
        $data = $request->validate([
            'commission_percent' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
        ]);
        $rateBp = (int) round(((float) $data['commission_percent']) * 100);
        DB::transaction(function () use ($request, $audit, $rateBp): void {
            AffiliateTerms::lock();
            AffiliateTerms::scheduleDefault($rateBp);
            $setting = GlobalSetting::query()->whereKey(PublisherAffiliateService::SETTING_KEY)->first();
            $before = $setting?->value;

            $setting = GlobalSetting::query()->updateOrCreate(
                ['key' => PublisherAffiliateService::SETTING_KEY],
                ['value' => ['commission_bp' => $rateBp], 'changed_by' => $request->user()->id],
            );

            $audit->record(
                'publisher_affiliate.settings.updated',
                $request->user()->organization_id,
                $request->user(),
                $request->user()->organization,
                ['value' => $before],
                ['value' => $setting->value],
                ['setting' => PublisherAffiliateService::SETTING_KEY, 'effective_on' => today()->addDay()->toDateString()],
            );
        });

        return to_route('admin.publisher-affiliates.index', [], 303)
            ->with('status', 'Default rate saved for the next reporting day.');
    }

    public function updatePublisher(Request $request, Publisher $publisher): RedirectResponse
    {
        $request->merge([
            'referral_code' => Str::upper(trim((string) $request->input('referral_code'))),
        ]);
        $data = $request->validate([
            'referral_code' => [
                'required',
                'string',
                'min:4',
                'max:32',
                'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('publishers', 'referral_code')->ignore($publisher->id),
            ],
            'commission_percent' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'new_referral_id' => ['nullable', 'ulid', Rule::notIn([$publisher->id])],
            'referred_by_publisher_id' => [
                'nullable',
                'string',
                Rule::exists('publishers', 'id')->whereNull('deleted_at'),
                Rule::notIn([$publisher->id]),
            ],
        ]);

        DB::transaction(function () use ($request, $data, $publisher): void {
            AffiliateTerms::lock();
            $target = Publisher::withoutGlobalScope('organization')->lockForUpdate()->findOrFail($publisher->id);
            $changes = ['referral_code' => $data['referral_code']];
            if (array_key_exists('commission_percent', $data)) {
                $changes['affiliate_commission_override_bp'] = filled($data['commission_percent'])
                    ? (int) round((float) $data['commission_percent'] * 100) : null;
            }
            $parent = array_key_exists('referred_by_publisher_id', $data)
                ? $data['referred_by_publisher_id'] : $target->referred_by_publisher_id;
            AffiliateTerms::edit($target, $parent, $request->user(), $changes);
            if (filled($data['new_referral_id'] ?? null)) {
                $this->attachReferrals($target, [$data['new_referral_id']], $request->user());
            }
        });

        $page = $request->integer('publishers_page', 1);

        return to_route('admin.publisher-affiliates.index', $page > 1 ? ['publishers_page' => $page] : [], 303)
            ->with('status', "Saved {$publisher->display_name}. Changes to rates and referrals apply from the next reporting day.");
    }

    public function assign(Request $request): RedirectResponse
    {
        $valid = fn () => Rule::exists('publishers', 'id')->whereNull('deleted_at');
        $data = $request->validate([
            'referrer_id' => ['required', 'ulid', $valid()],
            'referrer_commission_percent' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'publisher_ids' => ['required', 'array', 'min:1', 'max:200'],
            'publisher_ids.*' => ['required', 'ulid', 'distinct:ignore_case', $valid()],
        ]);

        DB::transaction(function () use ($data, $request): void {
            AffiliateTerms::lock();
            $parent = Publisher::withoutGlobalScope('organization')->lockForUpdate()->findOrFail($data['referrer_id']);
            $this->attachReferrals($parent, $data['publisher_ids'], $request->user());
            if (filled($data['referrer_commission_percent'] ?? null)) {
                AffiliateTerms::edit($parent, $parent->referred_by_publisher_id, $request->user(), [
                    'affiliate_commission_override_bp' => (int) round((float) $data['referrer_commission_percent'] * 100),
                ]);
            }
        });

        return to_route('admin.publisher-affiliates.index', [], 303)
            ->with('status', 'Referrals saved. New assignments and rate changes start on the next reporting day.');
    }

    /** Both entry points hold the graph lock and update rates in the same transaction. */
    private function attachReferrals(Publisher $parent, array $ids, User $actor): void
    {
        $targets = Publisher::withoutGlobalScope('organization')->whereIn('id', $ids)
            ->orderBy('id')->lockForUpdate()->get();
        if ($targets->count() !== count($ids)) {
            throw ValidationException::withMessages(['publisher_ids' => 'Refresh the publisher list and try again.']);
        }
        foreach ($targets as $target) {
            if ($target->referred_by_publisher_id && $target->referred_by_publisher_id !== $parent->id) {
                throw ValidationException::withMessages(['publisher_ids' => 'Already assigned. Use Manage on the referred publisher to transfer an existing referral.']);
            }
            AffiliateTerms::edit($target, $parent->id, $actor);
        }
    }
}
