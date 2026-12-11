<?php

namespace App\Services\Sites;

use App\Enums\DemandNetworkCode;
use App\Enums\SiteStatus;
use App\Models\DemandNetwork;
use App\Models\Site;
use App\Models\SiteGamApproval;
use App\Models\SiteReview;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Demand\QuickMonetizeService;
use App\Services\Gam\GamApprovalInventory;
use App\Services\Reporting\SiteGamReportingService;
use App\Services\Reporting\SiteGamVideoReportingService;
use App\Services\SupplyChain\DomainNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class SiteGamApprovalService
{
    /** Ordered automatic steps shown in the website approval progress panel. */
    public const STEPS = [
        'access' => 'Google user access',
        'site' => 'Primary domain in GAM Sites, submitted for review',
        'subsite' => 'Subdomain added under its primary domain',
        'parent' => 'Parent ad unit',
        'display_unit' => 'Display ad unit: all banner sizes, fluid, out-of-page and native',
        'video_unit' => 'Video ad unit: all video sizes',
        'ads_display' => 'Responsive display ads',
        'ads_video' => 'Video ad',
        'report_display' => 'Display report',
        'report_video' => 'Video report',
        'activate' => 'Approve and activate the website',
    ];

    /** Steps that run inside one database transaction and therefore commit or roll back together. */
    private const LOCAL_STEPS = ['ads_display', 'ads_video', 'report_display', 'report_video', 'activate'];

    public function __construct(private SiteGamReportingService $reports, private GamApprovalInventory $inventory, private AuditRecorder $audit) {}

    /** @return array<string,array{label:string,state:string,detail:?string,at:?string}> */
    public static function steps(SiteGamApproval $job): array
    {
        $progress = (array) ($job->progress ?? []);
        $subdomain = $job->domain !== '' && RegistrableDomain::forHost($job->domain) !== $job->domain;
        $steps = [];
        foreach (self::STEPS as $key => $label) {
            if ($key === 'subsite' && ! $subdomain) {
                continue;
            }
            $state = (string) data_get($progress, $key.'.state', 'pending');
            if ($job->status === 'COMPLETE' && $state === 'pending') {
                $state = 'done';
            }
            $steps[$key] = ['label' => $label, 'state' => $state, 'detail' => data_get($progress, $key.'.detail'), 'at' => data_get($progress, $key.'.at')];
        }

        return $steps;
    }

    public function confirmUrls(Site $site, User $actor, bool $done): SiteGamApproval
    {
        abort_unless($actor->isActive() && $actor->isHorusAdministrator() && $actor->hasPermission('sites.review'), 403);
        $job = SiteGamApproval::findOrFail($site->id);
        $job->update(['urls_confirmed_at' => $done ? now() : null, 'urls_confirmed_by' => $done ? $actor->id : null]);
        $this->audit->record($done ? 'site.gam_approval.urls_confirmed' : 'site.gam_approval.urls_reopened', $site->organization_id, $actor, $site,
            newValues: ['network_code' => $job->network_code, 'domain' => $job->domain]);

        return $job;
    }

    private function step(SiteGamApproval $job, string $key, string $state, ?string $detail = null): void
    {
        $progress = (array) ($job->progress ?? []);
        $progress[$key] = ['state' => $state, 'detail' => $detail === null ? null : mb_substr($detail, 0, 500), 'at' => now()->toIso8601String()];
        $job->forceFill(['progress' => $progress])->save();
    }

    public static function authorized(User $actor): bool
    {
        return $actor->isActive() && $actor->isHorusAdministrator() && $actor->hasPermission('sites.review')
            && $actor->hasPermission('inventory.sync') && $actor->hasPermission('reporting.sources.manage')
            && $actor->hasPermission('demand.manage');
    }

    public function enqueue(Site $site, User $actor, string $connectionId, array $review): void
    {
        abort_unless(self::authorized($actor), 403);
        $gam = $this->reports->availableConnections($site)->findOrFail($connectionId);
        (new DomainNormalizer)->normalize($site->primary_domain);
        RegistrableDomain::forHost($site->primary_domain);
        DB::transaction(function () use ($site, $actor, $gam, $review) {
            $locked = Site::query()->lockForUpdate()->findOrFail($site->id);
            $job = SiteGamApproval::find($locked->id);
            if ($job && $job->gam_connection_id !== $gam->id) {
                throw ValidationException::withMessages(['gam_connection_id' => 'An approval already exists on another GAM network.']);
            }
            if ($job && in_array($job->status, ['QUEUED', 'RUNNING', 'COMPLETE'], true)) {
                return;
            }
            abort_unless($locked->status === SiteStatus::PendingReview, 422);
            SiteGamApproval::updateOrCreate(['site_id' => $site->id], [
                'gam_connection_id' => $gam->id, 'network_code' => $gam->network_code, 'actor_id' => $actor->id,
                'domain' => $locked->primary_domain, 'review' => $review, 'status' => 'QUEUED',
                'attempts' => 0, 'next_attempt_at' => now(), 'error' => null, 'progress' => null,
            ]);
            $this->audit->record('site.gam_approval.requested', $site->organization_id, $actor, $locked, newValues: ['network_code' => $gam->network_code]);
        });
    }

    /** Queues a stopped (FAILED) setup again on the same GAM network with the same review notes. */
    public function retry(Site $site, User $actor): void
    {
        abort_unless(self::authorized($actor), 403);
        $job = SiteGamApproval::findOrFail($site->id);
        if ($job->status !== 'FAILED') {
            throw ValidationException::withMessages(['approval' => 'Only a stopped GAM setup can be retried.']);
        }
        $this->enqueue($site, $actor, $job->gam_connection_id, (array) ($job->review ?? []));
    }

    public function process(SiteGamApproval $job): void
    {
        $lock = Cache::lock('site-gam-approval:'.$job->network_code, 900);
        if (! $lock->get()) {
            return;
        }
        $current = null;
        try {
            $job->refresh();
            if (! in_array($job->status, ['RUNNING', 'QUEUED'], true)) {
                return;
            }
            $job->update(['status' => 'RUNNING', 'attempts' => $job->attempts + 1, 'next_attempt_at' => now()->addMinutes(15)]);
            $site = Site::withoutGlobalScopes()->whereNull('deleted_at')->findOrFail($job->site_id);
            $actor = User::findOrFail($job->actor_id);
            abort_unless(self::authorized($actor), 403);
            $gam = $this->reports->availableConnections($site)->where('network_code', $job->network_code)->findOrFail($job->gam_connection_id);
            $this->assertPending($site, $job);
            $inventory = $this->inventory->prepare($gam, $job->domain, progress: fn (string $step, string $state, ?string $detail) => $this->step($job, $step, $state, $detail));
            $job->update(['inventory' => $inventory]);
            $this->step($job, 'ads_display', 'running');
            DB::transaction(function () use ($job, $site, $actor, $gam, $inventory, &$current) {
                $site = Site::withoutGlobalScopes()->whereNull('deleted_at')->lockForUpdate()->findOrFail($site->id);
                $this->assertPending($site, $job);
                $current = 'ads_display';
                if (! app(SiteAdsTxtInstallationService::class)->hasCurrentCoreVerification($site)) {
                    throw new RuntimeException('Current primary domain ads.txt verification is required.');
                }
                $network = DemandNetwork::where('code', DemandNetworkCode::CustomThirdPartyTag->value)->where('is_enabled', true)->where('supports_direct_js', true)->firstOrFail();
                $site->update(['gam_connection_id' => $gam->id, 'current_gam_network_code' => $gam->network_code]);
                $quick = app(QuickMonetizeService::class);
                $quick->activate($site, $network, $actor, $inventory['display']['path'], preset: 'responsive_display', inputKind: 'GAM_AD_UNIT_PATH', preparingApproval: true);
                $current = 'ads_video';
                $quick->activate($site->refresh(), $network, $actor, $inventory['video']['path'], preset: 'video_floating', inputKind: 'GAM_AD_UNIT_PATH', preparingApproval: true);
                $current = 'report_display';
                $this->reports->bind($site, $gam->id, $inventory['display']['id'], $actor);
                $current = 'report_video';
                app(SiteGamVideoReportingService::class)->bind($site, $gam->id, $inventory['video']['id'], $actor);
                $current = 'activate';
                $lifecycle = app(SiteLifecycleService::class);
                $lifecycle->transition($site, SiteStatus::Approved, $actor, $job->review['internal_reason'] ?? 'Approved by Horus Media.', notify: false);
                $lifecycle->transition($site->refresh(), SiteStatus::Active, $actor, 'Activated after GAM site setup.');
                self::review($site, $actor, $job->review);
                $details = [
                    'ads_display' => $inventory['display']['path'],
                    'ads_video' => $inventory['video']['path'],
                    'report_display' => 'Ad unit '.$inventory['display']['id'],
                    'report_video' => 'Ad unit '.$inventory['video']['id'],
                    'activate' => 'Active',
                ];
                $progress = (array) ($job->progress ?? []);
                foreach ($details as $step => $detail) {
                    $progress[$step] = ['state' => 'done', 'detail' => $detail, 'at' => now()->toIso8601String()];
                }
                $job->update(['status' => 'COMPLETE', 'error' => null, 'next_attempt_at' => null, 'progress' => $progress]);
                $this->audit->record('site.gam_approval.completed', $site->organization_id, $actor, $site, newValues: $inventory);
            });
        } catch (Throwable $e) {
            $error = $e instanceof ValidationException ? implode(' ', array_merge(...array_values($e->errors()))) : $e->getMessage();
            $error = mb_substr($error, 0, 1000);
            // Local steps roll back together: only the step that threw is failed, the rest are pending again.
            $job->refresh();
            $progress = (array) ($job->progress ?? []);
            foreach ($progress as $step => $row) {
                if (in_array($step, self::LOCAL_STEPS, true) || ($row['state'] ?? '') === 'running') {
                    $progress[$step] = ['state' => 'pending', 'detail' => null, 'at' => null];
                }
            }
            $failed = $current ?? collect((array) ($job->progress ?? []))->filter(fn ($row) => ($row['state'] ?? '') === 'running')->keys()->first();
            if ($failed !== null) {
                $progress[$failed] = ['state' => 'failed', 'detail' => $error, 'at' => now()->toIso8601String()];
            }
            $retry = $job->attempts < 3;
            $job->update(['status' => $retry ? 'QUEUED' : 'FAILED', 'next_attempt_at' => $retry ? now()->addMinutes($job->attempts) : null,
                'error' => $error, 'progress' => $progress]);
        } finally {
            $lock->release();
        }
    }

    private function assertPending(Site $site, SiteGamApproval $job): void
    {
        if ($site->status !== SiteStatus::PendingReview || $site->primary_domain !== $job->domain) {
            throw new RuntimeException('The pending website or hostname changed.');
        }
    }

    public static function review(Site $site, User $actor, array $data, string $decision = 'APPROVED'): void
    {
        $review = $site->reviews()->where('decision', 'PENDING')->latest()->first() ?? new SiteReview(['organization_id' => $site->organization_id, 'site_id' => $site->id, 'submitted_at' => $site->submitted_at]);
        $review->fill(['reviewer_id' => $actor->id, 'decision' => $decision, 'publisher_message' => $data['publisher_message'] ?? null, 'internal_reason' => $data['internal_reason'] ?? null, 'reviewed_at' => now()])->save();
    }
}
