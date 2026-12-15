<?php

namespace App\Services\Reporting;

use App\Enums\AccountStatus;
use App\Enums\FinancialPeriodStatus;
use App\Models\DailyReport;
use App\Models\FinancialPeriod;
use App\Models\GlobalSetting;
use App\Models\Publisher;
use App\Models\PublisherAffiliateCommission;
use App\Models\PublisherStatement;
use App\Models\User;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PublisherAffiliateService
{
    public const DEFAULT_COMMISSION_BP = 500;

    public const SETTING_KEY = 'publisher_affiliate.default_commission_bp';

    public function defaultRateBp(): int
    {
        $setting = GlobalSetting::query()->find(self::SETTING_KEY);
        $value = $setting?->value;
        $raw = is_array($value) ? ($value['commission_bp'] ?? null) : $value;

        return $this->normalizeRate($raw ?? self::DEFAULT_COMMISSION_BP);
    }

    public function effectiveRateBp(Publisher $referrer): int
    {
        return $this->normalizeRate($referrer->affiliate_commission_override_bp ?? $this->defaultRateBp());
    }

    public function ensureReferralCode(Publisher $publisher): string
    {
        if (filled($publisher->referral_code)) {
            return (string) $publisher->referral_code;
        }

        do {
            $code = 'HM'.Str::upper(Str::random(18));
        } while (Publisher::withoutGlobalScopes()->where('referral_code', $code)->exists());

        $publisher->forceFill(['referral_code' => $code])->save();

        return $code;
    }

    public function referralUrl(Publisher $publisher): string
    {
        return route('publisher-registration.create', ['ref' => $this->ensureReferralCode($publisher)]);
    }

    public function attribute(Publisher $referredPublisher, ?string $referralCode): Publisher
    {
        $this->ensureReferralCode($referredPublisher);

        if (blank($referralCode)) {
            return $referredPublisher->refresh();
        }
        if ($referredPublisher->referred_by_publisher_id) {
            return $referredPublisher->refresh();
        }

        $code = Str::upper(trim((string) $referralCode));
        $referrer = Publisher::withoutGlobalScope('organization')
            ->where('referral_code', $code)
            ->where('status', AccountStatus::Active->value)
            ->first();

        if (! $referrer) {
            throw ValidationException::withMessages([
                'referral_code' => 'This Publisher referral link is no longer valid.',
            ]);
        }
        if ($referrer->id === $referredPublisher->id) {
            throw ValidationException::withMessages([
                'referral_code' => 'A Publisher cannot refer itself.',
            ]);
        }

        $referredPublisher->forceFill([
            'referred_by_publisher_id' => $referrer->id,
            'referred_at' => now(),
        ])->save();

        return $referredPublisher->refresh();
    }

    /** Only the read-only view needs performance counters. Keep them out of the closing query. */
    private function daily(array $ids, string $from, string $to, ?FinancialPeriod $period = null, array $closed = []): Collection
    {
        $query = ReportDisplayQuery::constrain(DailyReport::withoutGlobalScopes(), $period === null)
            ->join('report_dimensions', 'report_dimensions.id', '=', 'daily_reports.report_dimension_id')
            ->join('publishers as p', 'p.id', '=', 'report_dimensions.publisher_id')
            ->whereColumn('daily_reports.organization_id', 'p.organization_id')
            ->whereColumn('report_dimensions.organization_id', 'p.organization_id')
            ->whereIn('report_dimensions.publisher_id', $ids)
            ->groupBy('report_dimensions.publisher_id', 'daily_reports.currency', 'daily_reports.report_date')
            ->selectRaw('report_dimensions.publisher_id, daily_reports.currency, daily_reports.report_date, SUM(daily_reports.publisher_earnings_minor) as net');

        if ($period) {
            $query->whereBetween('daily_reports.report_date', [$from, $to])
                ->where('daily_reports.financial_period_id', $period->id)
                ->where('daily_reports.currency', $period->currency)->where('daily_reports.settlement_eligible', true);
        } else {
            // Include today's estimates even when the driver stores midnight with the date.
            $query->where('daily_reports.report_date', '>=', $from)
                ->where('daily_reports.report_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
                ->where(fn ($q) => $q->where('daily_reports.settlement_eligible', true)
                    ->orWhere('daily_reports.finality', 'ESTIMATED'));
            foreach ($closed as $currency => $periodId) {
                $query->where(fn ($q) => $q->where('daily_reports.currency', '!=', $currency)
                    ->orWhere(fn ($q) => $q->where('daily_reports.financial_period_id', $periodId)
                        ->where('daily_reports.finality', 'FINALIZED')->where('daily_reports.settlement_eligible', true)));
            }
            app(ReportMetricBasis::class)->selectCounters($query, ['impressions', 'clicks']);
        }

        return $query->orderBy('daily_reports.report_date')->toBase()->get()->groupBy('publisher_id');
    }

    /**
     * Allocate any deductions exceeding their day proportionally across remaining days,
     * including days before attribution. Cumulative rounding conserves the exact statement net.
     * Round commissions once per source/referrer, carrying fractional cents across rates.
     */
    private function allocations(AffiliateTerms $terms, string $id, Collection $days, int $net, ?string $detailFor = null): array
    {
        $total = (int) $days->sum(fn ($day) => max(0, (int) $day->net));
        if ($total <= 0 || $net <= 0) {
            return [];
        }

        $running = $allocated = 0;
        $groups = $byDate = [];
        foreach ($days as $day) {
            $running += max(0, (int) $day->net);
            $through = $net === $total ? $running : BigInteger::of($net)->multipliedBy($running)
                ->dividedBy($total, RoundingMode::HALF_UP)->toInt();
            $basis = $through - $allocated;
            $allocated = $through;
            $date = substr($day->report_date, 0, 10);
            $parent = $terms->referrer($id, $date);
            if (! $parent || $basis === 0 || ($detailFor !== null && $parent !== $detailFor)) {
                continue;
            }
            $rate = $terms->rate($parent, $date);
            $groups[$parent][$rate] = ($groups[$parent][$rate] ?? 0) + $basis;
            if ($detailFor !== null) {
                $byDate[$rate][$date] = ($byDate[$rate][$date] ?? 0) + $basis;
            }
        }

        $lines = [];
        foreach ($groups as $parent => $rates) {
            $weighted = $credited = 0;
            foreach ($rates as $rate => $basis) {
                // Keep the original rate order and accumulated remainder. When displaying
                // dates, round the running amount instead of rounding each day in isolation.
                $daily = [];
                $before = $credited;
                foreach ($byDate[$rate] ?? [$basis] as $date => $amount) {
                    $weighted += $rate * $amount;
                    $rounded = intdiv($weighted + 5000, 10000);
                    if ($detailFor !== null) {
                        $daily[$date] = ['basis' => $amount, 'commission' => $rounded - $credited];
                    }
                    $credited = $rounded;
                }
                $commission = $credited - $before;
                $lines[] = compact('parent', 'rate', 'basis', 'commission', 'daily');
            }
        }

        return $lines;
    }

    public function preview(Publisher $publisher, string $month): array
    {
        return $this->report($publisher, $month)['preview'];
    }

    /** Monthly preview and date-level rows share the same eligibility and rounding pass. */
    public function report(Publisher $publisher, string $month): array
    {
        $from = CarbonImmutable::createFromFormat('!Y-m', $month);
        $today = CarbonImmutable::today();
        $to = $from->endOfMonth()->min($today)->toDateString();
        $closed = FinancialPeriod::query()->where('period_key', $month)->whereNull('organization_id')->where('status', 'CLOSED')->pluck('id', 'currency')->all();
        $children = Publisher::withoutGlobalScope('organization')
            ->where(fn ($q) => $q->where('referred_by_publisher_id', $publisher->id)
                ->orWhereIn('id', DB::table('affiliate_terms')->select('subject')->where('referrer_id', $publisher->id)))
            ->orderBy('display_name')->orderBy('id')
            ->get(['id', 'organization_id', 'display_name', 'referred_by_publisher_id', 'referred_at', 'affiliate_commission_override_bp']);
        $terms = new AffiliateTerms($children);
        $daily = $this->daily($children->modelKeys(), $from->toDateString(), $to, closed: $closed);
        $credits = $closed ? PublisherAffiliateCommission::query()
            ->where('referrer_publisher_id', $publisher->id)->where('status', 'EARNED')
            ->whereIn('financial_period_id', array_values($closed))
            ->with(['sourceStatement' => fn ($q) => $q->withoutGlobalScope('organization')
                ->whereNotNull('finalized_at')->where('status', '!=', 'DRAFT')
                ->select('id', 'organization_id', 'publisher_id', 'financial_period_id', 'currency', 'publisher_earnings_minor', 'line_items')])
            ->get()->groupBy(fn ($credit) => $credit->referred_publisher_id.'|'.$credit->currency) : collect();
        $metrics = app(ReportMetricBasis::class);
        $rows = $details = [];
        foreach ($children as $child) {
            $reported = false;
            foreach ($daily->get($child->id, collect())->groupBy('currency') as $currency => $days) {
                // Preserve the full month for allocating deductions, but project only dates
                // actually owned by this referrer, including genuine zero-earnings reports.
                $eligible = $days->filter(fn ($day) => $terms->referrer($child->id, substr($day->report_date, 0, 10)) === $publisher->id);
                if ($eligible->isEmpty()) {
                    continue;
                }

                $final = isset($closed[$currency]);
                if ($final) {
                    $key = $child->id.'|'.$currency;
                    $lines = $this->closedLines($terms, $child, $days, $publisher->id,
                        $closed[$currency], $credits->get($key, collect()));
                    if ($lines === null) {
                        continue;
                    }
                    $credits->forget($key);
                } else {
                    $lines = collect($this->allocations($terms, $child->id, $days, (int) $days->sum('net'), $publisher->id))->keyBy('rate');
                }

                $latestByRate = [];
                foreach ($eligible->groupBy(fn ($day) => substr($day->report_date, 0, 10)) as $date => $facts) {
                    $rate = $terms->rate($publisher->id, $date);
                    $latestByRate[$rate] = $date;
                    $details[] = [
                        'id' => $child->id, 'name' => $child->display_name,
                        'date' => $date, 'currency' => $currency, 'rate' => $rate, 'final' => $final,
                        'impressions' => $metrics->counter($facts, 'impressions'),
                        'clicks' => $metrics->counter($facts, 'clicks'),
                        'basis' => $lines[$rate]['daily'][$date]['basis'] ?? 0,
                        'commission' => $lines[$rate]['daily'][$date]['commission'] ?? 0,
                    ];
                }
                if ($final) {
                    continue;
                }
                foreach ($latestByRate as $rate => $date) {
                    $reported = true;
                    $rows[] = [
                        'name' => $child->display_name, 'currency' => $currency, 'rate' => $rate,
                        'state' => 'reported', 'date' => $date,
                        'basis' => $lines[$rate]['basis'] ?? 0, 'commission' => $lines[$rate]['commission'] ?? 0,
                    ];
                }
            }

            // Only the current month needs a placeholder. A month-end assignment can start next month.
            if ($reported || $month !== $today->format('Y-m') || $closed !== []) {
                continue;
            }
            $joined = $child->referred_at?->toDateString();
            $scheduled = $child->referred_by_publisher_id === $publisher->id && $joined !== null && $joined > $to;
            $asOf = $scheduled ? $joined : $to;
            if ($terms->referrer($child->id, $asOf) !== $publisher->id) {
                continue;
            }
            $rows[] = [
                'name' => $child->display_name, 'currency' => null, 'rate' => $terms->rate($publisher->id, $asOf),
                'state' => $scheduled ? 'scheduled' : 'waiting', 'date' => $scheduled ? $joined : null,
                'basis' => null, 'commission' => null,
            ];
        }

        return ['preview' => $rows, 'days' => collect($details), 'missingDetails' => $credits->isNotEmpty()];
    }

    /** Only show a closed breakdown if it agrees with every recorded rate and credit. */
    private function closedLines(AffiliateTerms $terms, Publisher $child, Collection $days, string $referrer,
        string $period, Collection $earned): ?Collection
    {
        $statement = $earned->first()?->sourceStatement;
        $net = (int) $days->sum('net');
        if ($statement) {
            if ($statement->publisher_id !== $child->id || $statement->organization_id !== $child->organization_id
                || $statement->financial_period_id !== $period || $statement->currency !== $days->first()->currency
                || ! $this->applyStatementAdjustments($statement, $days)) {
                return null;
            }
            $net = (int) $statement->publisher_earnings_minor;
        }

        $lines = collect($this->allocations($terms, $child->id, $days, $net, $referrer))->keyBy('rate');
        if ($lines->count() !== $earned->count()) {
            return null;
        }
        foreach ($earned as $credit) {
            $line = $lines->get($credit->commission_rate_bp);
            if (! $statement || $credit->source_publisher_statement_id !== $statement->id || $credit->financial_period_id !== $period
                || ! $line || $credit->basis_minor !== $line['basis'] || $credit->commission_minor !== $line['commission']) {
                return null;
            }
        }

        return $lines;
    }

    /** Both the closed report and the ledger must apply the same dated deductions. */
    private function applyStatementAdjustments(PublisherStatement $statement, Collection $days): bool
    {
        $deductions = collect($statement->line_items)->where('source', 'ADJUSTMENT');
        if ((int) $days->sum('net') + (int) $deductions->sum('publisher_earnings_minor') !== (int) $statement->publisher_earnings_minor) {
            return false;
        }
        $byDate = $deductions->groupBy('effective_on')->map->sum('publisher_earnings_minor');
        foreach ($days as $day) {
            $day->net += (int) $byDate->get(substr($day->report_date, 0, 10), 0);
        }

        return true;
    }

    public function reconcilePeriod(FinancialPeriod $period, ?User $actor): array
    {
        return DB::transaction(function () use ($period, $actor): array {
            $period = FinancialPeriod::query()->lockForUpdate()->findOrFail($period->id);
            if ($period->status !== FinancialPeriodStatus::Closing) {
                throw ValidationException::withMessages(['period' => 'Affiliate commissions require a closing period.']);
            }

            return $this->rebuild($period, $actor);
        });
    }

    private function rebuild(FinancialPeriod $period, ?User $actor): array
    {
        PublisherAffiliateCommission::query()->where('financial_period_id', $period->id)->delete();
        $statements = PublisherStatement::withoutGlobalScopes()
            ->with(['publisher' => fn ($q) => $q->withoutGlobalScope('organization')])
            ->where('financial_period_id', $period->id)->where('currency', $period->currency)
            ->whereNotNull('finalized_at')->where('status', '!=', 'DRAFT')
            ->where('publisher_earnings_minor', '>', 0)->get();
        // Only referral sources can produce credits. Include former parents' dates after transfers or removals.
        $historical = DB::table('affiliate_terms')->whereNotNull('referrer_id')
            ->whereIn('subject', $statements->pluck('publisher_id'))->pluck('subject')->flip();
        $statements = $statements->filter(fn ($statement) => $statement->publisher?->referred_by_publisher_id
            || $historical->has($statement->publisher_id));
        $terms = new AffiliateTerms($statements->pluck('publisher')->filter());
        $start = $period->starts_on->toDateString();
        $end = $period->ends_on->toDateString();
        $daily = $this->daily($statements->pluck('publisher_id')->all(), $start, $end, $period);
        $result = [];

        foreach ($statements as $statement) {
            $child = $statement->publisher;
            if (! $child || $child->organization_id !== $statement->organization_id) {
                continue;
            }
            $net = (int) $statement->publisher_earnings_minor;
            $days = $daily->get($child->id);
            if ($days) {
                if (! $this->applyStatementAdjustments($statement, $days)) {
                    throw ValidationException::withMessages(['period' => 'Daily net does not reconcile with '.$statement->statement_number]);
                }
            } else {
                if (! empty($statement->snapshot['monthly_report_hashes'])) {
                    throw ValidationException::withMessages(['period' => 'Missing daily data for '.$statement->statement_number]);
                }
                // Legacy statement-only data cannot safely be split at a mid-month change.
                $parent = $terms->referrer($child->id, $start);
                foreach ($period->starts_on->daysUntil($period->ends_on) as $day) {
                    $date = $day->toDateString();
                    if ($terms->referrer($child->id, $date) !== $parent
                        || ($parent && $terms->rate($parent, $date) !== $terms->rate($parent, $start))) {
                        throw ValidationException::withMessages(['period' => 'Missing daily affiliate breakdown for '.$statement->statement_number]);
                    }
                }
                $days = collect([(object) ['report_date' => $start, 'net' => $net]]);
            }

            foreach ($this->allocations($terms, $child->id, $days, $net) as $line) {
                ['parent' => $parent, 'rate' => $rate, 'basis' => $basis, 'commission' => $commission] = $line;
                if (! $period->ends_on->lt(today())) {
                    throw ValidationException::withMessages(['period' => 'Affiliate credits require an ended reporting month.']);
                }
                PublisherAffiliateCommission::query()->create([
                    'referrer_publisher_id' => $parent,
                    'referred_publisher_id' => $child->id,
                    'source_publisher_statement_id' => $statement->id,
                    'financial_period_id' => $period->id,
                    'currency' => $period->currency,
                    'basis_minor' => $basis,
                    'commission_rate_bp' => $rate,
                    'commission_minor' => $commission,
                    'status' => 'EARNED',
                    'metadata' => ['source_statement_number' => $statement->statement_number, 'basis' => 'publisher_earnings_minor'],
                    'calculated_by' => $actor?->id,
                ]);
                if ($commission === 0) {
                    continue;
                }
                $result[$parent] ??= ['total_minor' => 0, 'line_items' => []];
                $result[$parent]['total_minor'] += $commission;
                $result[$parent]['line_items'][] = [
                    'source' => 'AFFILIATE',
                    'referred_publisher_id' => $child->id,
                    'referred_publisher' => $child->display_name,
                    'description' => 'Publisher referral commission',
                    'affiliate_basis_minor' => $basis,
                    'affiliate_commission_rate_bp' => $rate,
                    'affiliate_earnings_minor' => $commission,
                ];
            }
        }

        return $result;
    }

    public function calculateCommission(int $publisherEarningsMinor, int $commissionRateBp): int
    {
        $basis = max(0, $publisherEarningsMinor);
        $rate = $this->normalizeRate($commissionRateBp);

        return intdiv(($basis * $rate) + 5000, 10000);
    }

    private function normalizeRate(mixed $value): int
    {
        if (! is_numeric($value)) {
            return self::DEFAULT_COMMISSION_BP;
        }

        return max(0, min(10000, (int) $value));
    }
}
