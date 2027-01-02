<?php

namespace App\Services\Reporting;

use App\Models\ReportImportJob;
use App\Models\ReportSourceConnection;
use App\Models\SiteGamReportBinding;

/** Display only, after the private preview has revalidated the full snapshot. */
final class GamPreviewSourceBreakdown
{
    public function __construct(private readonly SiteGamReportScope $scopes) {}

    public function forPreview(array $entry, SiteGamReportBinding $binding): array
    {
        $context = $entry['context'];
        $source = $context['source_connection_id'];
        $facts = collect($entry['snapshot']['facts']);
        $mixed = $facts->groupBy(fn ($row) => substr($row['fact']['report_date'], 0, 10))
            ->filter(fn ($rows) => $rows->count() > 1 || $rows->first()['fact']['report_source_connection_id'] !== $source);
        if ($mixed->isEmpty()) return [];

        $video = ReportSourceConnection::query()->where('organization_id', $context['organization_id'])
            ->whereIn('id', $facts->pluck('fact.report_source_connection_id')->unique())
            ->where('connection_type', 'SITE_GAM_VIDEO_AD_UNIT')->pluck('id')->flip();
        $imports = ReportImportJob::query()->where('organization_id', $context['organization_id'])
            ->where('report_source_connection_id', $source)->where('status', 'COMPLETED')
            ->where('granularity', 'DAILY')->where('import_type', 'API')->where('finality', 'FINALIZED')
            ->whereIn('id', $facts->pluck('fact.report_import_job_id')->unique())
            ->get(['id', 'period_start', 'period_end'])->keyBy('id');

        // Older rows can predate exact-site attribution. Never create or upgrade
        // a scope from this screen, or infer a match from the amount.
        $scope = data_get($binding->connection?->configuration, 'site_report_scope');
        if (is_array($scope)) {
            try {
                $this->scopes->assertCurrent($binding, $scope);
            } catch (\RuntimeException) {
                $scope = null;
            }
        }

        $details = [];
        foreach ($mixed as $date => $rows) {
            $selected = $rows->whereStrict('fact.report_source_connection_id', $source);
            $videoCount = $rows->filter(fn ($row) => $row['fact']['report_source_connection_id'] !== $source
                && $video->has($row['fact']['report_source_connection_id']))->count();
            $subtotal = null;
            if ($selected->count() === 1 && is_array($scope) && $scope['effective_from'] <= $date) {
                $row = $selected->first();
                $job = $imports->get($row['fact']['report_import_job_id'] ?? '');
                if ($job?->period_start && $job->period_end && $job->period_start->toDateString() <= $date && $job->period_end->toDateString() >= $date
                    && $this->exact($row, $context, $scope)) {
                    $subtotal = ['gross_minor' => (int) $row['fact']['gross_revenue_minor'], 'impressions' => (int) $row['fact']['impressions']];
                }
            }
            $details[$date] = [
                'selected' => $selected->count(), 'video' => $videoCount,
                'other' => $rows->count() - $selected->count() - $videoCount, 'subtotal' => $subtotal,
            ];
        }

        return $details;
    }

    private function exact(array $row, array $context, array $scope): bool
    {
        $fact = $row['fact'];
        $dimension = $row['dimension'] ?? [];
        $raw = $dimension['external_dimensions'] ?? null;
        $external = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($external) || count($external) !== 4
            || ($external['gam_ad_unit_id'] ?? null) !== $context['ad_unit_id']
            || ($external['gam_report_site'] ?? null) !== $context['hostname']
            || ($external['gam_report_basis'] ?? null) !== SiteGamReportMetrics::BASIS
            || ($external['gam_report_scope'] ?? null) !== $scope['fingerprint']) return false;

        foreach (['organization_id', 'site_id', 'publisher_id', 'gam_connection_id'] as $key) {
            if (($dimension[$key] ?? null) !== $context[$key]) return false;
        }
        foreach (['mobile_app_id', 'placement_id', 'demand_network_id', 'bidder_id', 'advertiser_id', 'campaign_id',
            'country_code', 'device', 'browser', 'operating_system', 'ad_size'] as $key) {
            if (isset($dimension[$key]) && $dimension[$key] !== '') return false;
        }

        $gross = $fact['gross_revenue_minor'] ?? null;
        $impressions = $fact['impressions'] ?? null;
        return ($fact['organization_id'] ?? null) === $context['organization_id']
            && ($fact['currency'] ?? null) === 'USD' && ($fact['finality'] ?? null) === 'FINALIZED'
            && (is_int($gross) || is_string($gross)) && preg_match('/^-?\d{1,13}$/D', (string) $gross)
            && (is_int($impressions) || is_string($impressions)) && preg_match('/^\d{1,15}$/D', (string) $impressions);
    }
}
