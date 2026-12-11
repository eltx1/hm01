<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RevenueRuleScope;
use App\Enums\RoleName;
use App\Enums\ServingMode;
use App\Enums\SiteStatus;
use App\Models\Publisher;
use App\Models\RevenueRule;
use App\Models\ServingModeChange;
use App\Models\Site;
use App\Models\User;
use App\Services\Reporting\RevenueRuleService;
use App\Services\Sites\NotYetActiveSiteDefaults;
use App\Services\Sites\SiteLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class NotYetActiveSiteDefaultsTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private Publisher $publisher;

    private User $publisherUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $this->publisher = $this->makePublisherFor($this->publisherUser);
    }

    public function test_draft_and_pending_websites_move_to_horus_direct_and_80_percent(): void
    {
        $sites = collect(NotYetActiveSiteDefaults::STATUSES)->map(fn (SiteStatus $status): Site => $this->legacySite($status));

        $counts = app(NotYetActiveSiteDefaults::class)->apply();

        $this->assertSame(['serving_mode' => 3, 'revenue_share' => 3], $counts);
        foreach ($sites as $site) {
            $site->refresh();
            $this->assertSame(ServingMode::HorusDirect, $site->serving_mode);
            $this->assertSame(ServingMode::HorusDirect, $site->servingSettings->serving_mode);
            $this->assertSame(2, $site->servingSettings->configuration_version);
            $this->assertSame('80.00', $site->default_revenue_share_percent);
            $this->assertSame('80.00', $site->servingSettings->revenue_share_percent);
            $this->assertSame(8000, (int) app(RevenueRuleService::class)->resolve(now(), ['publisher_id' => $site->publisher_id, 'site_id' => $site->id], 'USD')->publisher_share_bp);
            $this->assertDatabaseHas('serving_mode_changes', ['site_id' => $site->id, 'previous_mode' => 'HORUS_GAM', 'new_mode' => 'HORUS_DIRECT', 'administrator_id' => null]);
            $this->assertDatabaseHas('audit_logs', ['event' => 'site.serving_mode.changed', 'auditable_id' => $site->id]);
            $this->assertDatabaseHas('audit_logs', ['event' => 'site.revenue_share.changed', 'auditable_id' => $site->id]);
        }
    }

    public function test_active_and_later_websites_are_left_exactly_as_they_are(): void
    {
        $untouched = collect([SiteStatus::Approved, SiteStatus::Active, SiteStatus::Rejected, SiteStatus::Suspended, SiteStatus::Archived])
            ->map(fn (SiteStatus $status): Site => $this->legacySite($status));

        $this->assertSame(['serving_mode' => 0, 'revenue_share' => 0], app(NotYetActiveSiteDefaults::class)->apply());

        foreach ($untouched as $site) {
            $site->refresh();
            $this->assertSame(ServingMode::HorusGam, $site->serving_mode);
            $this->assertSame(ServingMode::HorusGam, $site->servingSettings->serving_mode);
            $this->assertSame(1, $site->servingSettings->configuration_version);
            $this->assertSame('70.00', $site->default_revenue_share_percent);
            $this->assertSame(0, RevenueRule::withoutGlobalScopes()->where('scope_id', $site->id)->count());
        }
        $this->assertSame(0, ServingModeChange::withoutGlobalScopes()->count());
    }

    public function test_paused_and_partner_modes_keep_their_mode_but_take_the_new_share(): void
    {
        $paused = $this->legacySite(SiteStatus::Draft, ServingMode::Paused);
        $partner = $this->legacySite(SiteStatus::PendingReview, ServingMode::McmPartnerGam);

        $this->assertSame(['serving_mode' => 0, 'revenue_share' => 2], app(NotYetActiveSiteDefaults::class)->apply());

        $this->assertSame(ServingMode::Paused, $paused->refresh()->serving_mode);
        $this->assertSame(ServingMode::McmPartnerGam, $partner->refresh()->serving_mode);
        $this->assertSame('80.00', $paused->default_revenue_share_percent);
        $this->assertSame('80.00', $partner->default_revenue_share_percent);
    }

    public function test_negotiated_or_deliberately_set_shares_are_kept(): void
    {
        $negotiated = $this->legacySite(SiteStatus::Draft, share: 65);
        $deliberate = $this->legacySite(SiteStatus::PendingReview);
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);
        app(SiteLifecycleService::class)->changeRevenueShare($deliberate, '70', $admin, 'Agreed 70% for this website.');

        $this->assertSame(['serving_mode' => 2, 'revenue_share' => 0], app(NotYetActiveSiteDefaults::class)->apply());

        $this->assertSame('65.00', $negotiated->refresh()->default_revenue_share_percent);
        $this->assertSame('70.00', $deliberate->refresh()->default_revenue_share_percent);
        $this->assertSame(7000, (int) app(RevenueRuleService::class)->resolve(now(), ['publisher_id' => $deliberate->publisher_id, 'site_id' => $deliberate->id], 'USD')->publisher_share_bp);
    }

    public function test_running_again_changes_nothing(): void
    {
        $site = $this->legacySite(SiteStatus::Draft);
        app(NotYetActiveSiteDefaults::class)->apply();

        $this->assertSame(['serving_mode' => 0, 'revenue_share' => 0], app(NotYetActiveSiteDefaults::class)->apply());

        $this->assertSame(1, ServingModeChange::withoutGlobalScopes()->where('site_id', $site->id)->count());
        $this->assertSame(1, RevenueRule::withoutGlobalScopes()->where('scope_type', RevenueRuleScope::Website->value)->where('scope_id', $site->id)->count());
        $this->assertSame(2, $site->refresh()->servingSettings->configuration_version);
    }

    public function test_migration_applies_the_defaults_on_deploy(): void
    {
        $draft = $this->legacySite(SiteStatus::Draft);
        $active = $this->legacySite(SiteStatus::Active);

        (require database_path('migrations/2026_12_11_130000_apply_new_website_defaults_to_not_yet_active_sites.php'))->up();

        $this->assertSame(ServingMode::HorusDirect, $draft->refresh()->serving_mode);
        $this->assertSame('80.00', $draft->default_revenue_share_percent);
        $this->assertSame(ServingMode::HorusGam, $active->refresh()->serving_mode);
        $this->assertSame('70.00', $active->default_revenue_share_percent);
    }

    /** A website created before this change: HORUS_GAM and the former 70% default. */
    private function legacySite(SiteStatus $status, ServingMode $mode = ServingMode::HorusGam, int $share = 70): Site
    {
        $site = $this->makeSiteFor($this->publisher, $this->publisherUser, [
            'serving_mode' => $mode,
            'default_revenue_share_percent' => $share,
        ]);
        $site->update(['status' => $status]);
        $site->servingSettings()->update(['revenue_share_percent' => $share]);

        return $site->refresh();
    }
}
