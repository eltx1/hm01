<?php

namespace App\Http\Controllers\Publisher;

use App\Http\Controllers\Controller;
use App\Models\Publisher;
use App\Models\PublisherAffiliateCommission;
use App\Services\Reporting\AffiliatePerformance;
use App\Services\Reporting\AffiliateTerms;
use App\Services\Reporting\MonthlyPayoutSummaryService;
use App\Services\Reporting\PublisherAffiliateService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

final class AffiliateController extends Controller
{
    private const ROWS_PER_PAGE = 31;

    public function index(
        Request $request,
        PublisherAffiliateService $affiliates,
        MonthlyPayoutSummaryService $months,
        AffiliatePerformance $performance,
    ): View {
        $publisher = Publisher::withoutGlobalScope('organization')
            ->where('organization_id', $request->user()->organization_id)
            ->firstOrFail();

        $referrals = Publisher::withoutGlobalScope('organization')
            ->where('referred_by_publisher_id', $publisher->id)
            ->select(['id', 'display_name', 'status', 'referred_at'])
            // Only aggregate progress for the already-authorized referral parents.
            // Keep soft-delete scope and enforce child/parent organization parity.
            ->withCount([
                'sites as active_sites_count' => fn ($sites) => $sites->withoutGlobalScope('organization')
                    ->whereColumn('sites.organization_id', 'publishers.organization_id')->where('sites.status', 'ACTIVE'),
                'sites as setup_sites_count' => fn ($sites) => $sites->withoutGlobalScope('organization')
                    ->whereColumn('sites.organization_id', 'publishers.organization_id')
                    ->whereIn('sites.status', ['DRAFT', 'PENDING_VERIFICATION', 'PENDING_REVIEW', 'APPROVED']),
            ])
            ->orderByDesc('referred_at')
            ->orderBy('display_name')
            ->paginate(25, ['*'], 'referrals_page')->withQueryString();

        $commissions = PublisherAffiliateCommission::query()
            ->with(['referredPublisher' => fn ($q) => $q->withoutGlobalScope('organization')->select('id', 'display_name'), 'period'])
            ->where('referrer_publisher_id', $publisher->id)
            ->latest('created_at')->orderByDesc('id')
            ->paginate(25, ['*'], 'commissions_page')->withQueryString();

        $earnedByCurrency = PublisherAffiliateCommission::query()
            ->selectRaw('currency, SUM(commission_minor) AS total_minor')
            ->where('referrer_publisher_id', $publisher->id)
            ->where('status', 'EARNED')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();

        $month = $months->resolveMonth($request->query('month', today()->format('Y-m')));
        $terms = new AffiliateTerms([$publisher]);

        $report = $affiliates->report($publisher, $month);
        $activity = $performance->breakdown($report['days'], $request->query('interval') === 'weekly', $request->query('referral'));
        $count = $activity['rows']->count();
        $page = min(LengthAwarePaginator::resolveCurrentPage('performance_page'), max(1, (int) ceil($count / self::ROWS_PER_PAGE)));
        $activity['rows'] = (new LengthAwarePaginator($activity['rows']->forPage($page, self::ROWS_PER_PAGE), $count, self::ROWS_PER_PAGE, $page, [
            'path' => $request->url(), 'pageName' => 'performance_page',
        ]))->withQueryString()->fragment('referral-performance');

        return view('publisher.affiliate.index', [
            'publisher' => $publisher,
            'referralUrl' => $affiliates->referralUrl($publisher),
            'effectiveRateBp' => $terms->rate($publisher->id, today()->toDateString()),
            'nextRateBp' => $terms->rate($publisher->id, today()->addDay()->toDateString()),
            'month' => $month,
            'months' => $months->months(),
            'preview' => $report['preview'],
            'activity' => $activity,
            'missingDetails' => $report['missingDetails'],
            'referralsCount' => $referrals->total(),
            'referrals' => $referrals,
            'earnedByCurrency' => $earnedByCurrency,
            'commissions' => $commissions,
        ]);
    }
}
