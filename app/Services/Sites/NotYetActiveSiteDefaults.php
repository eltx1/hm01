<?php

namespace App\Services\Sites;

use App\Enums\RevenueRuleScope;
use App\Enums\ServingMode;
use App\Enums\SiteStatus;
use App\Models\DemandSite;
use App\Models\Publisher;
use App\Models\RevenueRule;
use App\Models\ServingModeChange;
use App\Models\Site;
use App\Models\SiteServingSetting;
use App\Services\Audit\AuditRecorder;
use App\Services\Reporting\RevenueRuleService;
use Illuminate\Support\Facades\DB;

/**
 * Brings websites that are not active yet onto the new-website defaults:
 * HORUS_DIRECT instead of the former HORUS_GAM default, and the new starting
 * share instead of the former 70% default. Active and later websites, and any
 * mode or share someone chose on purpose, are left exactly as they are.
 * Idempotent: a second run changes nothing.
 */
final class NotYetActiveSiteDefaults
{
    public const STATUSES = [
        SiteStatus::Draft,
        SiteStatus::PendingVerification,
        SiteStatus::PendingReview,
    ];

    private const REASON = 'New-website defaults applied to websites that are not active yet.';

    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly RevenueRuleService $revenueRules,
    ) {}

    /** @return array{serving_mode: int, revenue_share: int} */
    public function apply(): array
    {
        $share = number_format((float) config('reporting.new_website_publisher_share_percent', 80), 2, '.', '');
        $counts = ['serving_mode' => 0, 'revenue_share' => 0];
        $statuses = array_map(fn (SiteStatus $status): string => $status->value, self::STATUSES);

        Site::withoutGlobalScopes()->whereIn('status', $statuses)
            ->chunkById(100, function ($sites) use ($share, $statuses, &$counts): void {
                foreach ($sites as $candidate) {
                    DB::transaction(function () use ($candidate, $share, $statuses, &$counts): void {
                        $site = Site::withoutGlobalScopes()->lockForUpdate()->find($candidate->id);
                        if (! $site || ! in_array($site->status->value, $statuses, true)) {
                            return;
                        }
                        if ($this->moveToHorusDirect($site)) {
                            $counts['serving_mode']++;
                        }
                        if ($this->moveToNewShare($site, $share)) {
                            $counts['revenue_share']++;
                        }
                    });
                }
            });

        return $counts;
    }

    private function moveToHorusDirect(Site $site): bool
    {
        // Only the former default moves; PAUSED and partner/publisher GAM stay.
        if ($site->serving_mode !== ServingMode::HorusGam) {
            return false;
        }

        $site->update(['serving_mode' => ServingMode::HorusDirect]);
        $settings = SiteServingSetting::withoutGlobalScopes()->where('site_id', $site->id)->first();
        $settings?->update(['serving_mode' => ServingMode::HorusDirect, 'configuration_version' => $settings->configuration_version + 1]);
        ServingModeChange::withoutGlobalScopes()->create([
            'organization_id' => $site->organization_id, 'site_id' => $site->id,
            'previous_mode' => ServingMode::HorusGam, 'new_mode' => ServingMode::HorusDirect,
            'administrator_id' => null, 'reason' => self::REASON,
        ]);
        $this->audit->record('site.serving_mode.changed', $site->organization_id, null, $site,
            ['serving_mode' => ServingMode::HorusGam->value], ['serving_mode' => ServingMode::HorusDirect->value], ['reason' => self::REASON]);

        return true;
    }

    private function moveToNewShare(Site $site, string $share): bool
    {
        $current = number_format((float) $site->default_revenue_share_percent, 2, '.', '');
        if ($current !== Publisher::FORMER_DEFAULT_REVENUE_SHARE || $share === $current) {
            return false;
        }
        // A website rule means someone set this website's share on purpose.
        if (RevenueRule::withoutGlobalScopes()->where('scope_type', RevenueRuleScope::Website->value)->where('scope_id', $site->id)->exists()) {
            return false;
        }

        $site->update(['default_revenue_share_percent' => $share]);
        SiteServingSetting::withoutGlobalScopes()->where('site_id', $site->id)->update(['revenue_share_percent' => $share]);
        $this->revenueRules->provisionNewWebsiteRevenueShare($site, $share);
        DemandSite::withoutGlobalScopes()
            ->where('site_id', $site->id)
            ->where('configuration->quick_monetize_managed', true)
            ->update(['revenue_share_percent' => $share]);
        $this->audit->record('site.revenue_share.changed', $site->organization_id, null, $site,
            ['revenue_share_percent' => $current], ['revenue_share_percent' => $share], ['reason' => self::REASON]);

        return true;
    }
}
