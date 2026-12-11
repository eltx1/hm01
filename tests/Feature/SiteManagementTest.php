<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RevenueRuleScope;
use App\Enums\RoleName;
use App\Enums\ServingMode;
use App\Enums\SiteStatus;
use App\Models\RevenueRule;
use App\Models\ServingModeChange;
use App\Models\Site;
use App\Models\User;
use App\Services\Reporting\RevenueRuleService;
use App\Services\Sites\SiteAdsTxtInstallationService;
use App\Services\SupplyChain\HorusSellerIdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class SiteManagementTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    public function test_new_website_defaults_to_horus_direct_in_site_and_serving_settings(): void
    {
        $this->seedIdentity();
        $user = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($user);
        $site = $this->makeSiteFor($publisher, $user);

        $this->assertSame(ServingMode::HorusDirect, $site->serving_mode);
        $this->assertSame(ServingMode::HorusDirect, $site->servingSettings->serving_mode);
        $this->assertDatabaseHas('site_domains', ['site_id' => $site->id, 'domain' => $site->primary_domain, 'is_primary' => true]);
        $this->assertStringContainsString($site->public_key, $site->installationCode());
        $this->assertStringNotContainsString('HORUS_GAM', $site->installationCode());
        $this->assertStringNotContainsString('HORUS_DIRECT', $site->installationCode());
    }

    public function test_publisher_cannot_access_another_publishers_website_and_viewer_cannot_create(): void
    {
        $this->seedIdentity();
        $first = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $other = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($other), $other);

        $this->actingAs($first)->get(route('publisher.sites.show', $site))->assertNotFound();

        $viewer = $this->makeUser($first->organization, RoleName::PublisherViewer);
        $this->actingAs($viewer)->post(route('publisher.sites.store'), [])->assertForbidden();
    }

    public function test_publisher_cannot_override_revenue_share_and_configuration_changes_are_versioned(): void
    {
        $this->seedIdentity();
        $user = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($user), $user);

        $this->actingAs($user)->put(route('publisher.sites.update', $site), [
            'display_name' => $site->display_name,
            'primary_domain' => $site->primary_domain,
            'language' => $site->language,
            'content_category' => $site->content_category,
            'country' => $site->country,
            'main_traffic_countries' => 'US,GB',
            'estimated_monthly_pageviews' => 120000,
            'estimated_monthly_users' => 60000,
            'current_monetization_providers' => 'AdSense',
            'default_revenue_share_percent' => 5,
            'prebid_enabled' => 1,
            'native_demand_enabled' => 0,
        ])->assertRedirect();

        $site->refresh();
        $this->assertSame('70.00', $site->default_revenue_share_percent);
        $this->assertSame('70.00', $site->servingSettings->revenue_share_percent);
        $this->assertTrue($site->servingSettings->prebid_enabled);
        $this->assertSame(2, $site->servingSettings->configuration_version);
    }

    public function test_complete_website_status_workflow_is_historic_and_audited(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser, ['business_domain' => 'publisher-owner.example']);
        $site = $this->makeSiteFor($publisher, $publisherUser);
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);

        $this->actingAs($publisherUser)->post(route('publisher.sites.submit', $site))->assertRedirect();
        $this->assertSame(SiteStatus::PendingReview, $site->fresh()->status);

        $session = ['two_factor_passed_at' => now()->timestamp];
        $this->actingAs($admin)->withSession($session)
            ->post(route('admin.sites.approve', $site), ['publisher_message' => 'Approved', 'internal_reason' => 'Content reviewed'])
            ->assertRedirect()
            ->assertSessionHasErrors('approval');
        $this->assertSame(SiteStatus::PendingReview, $site->fresh()->status);

        $this->verifyCurrentHorusAdsTxt($site, $publisherUser);
        $this->actingAs($admin)->withSession($session)
            ->post(route('admin.sites.approve', $site), ['publisher_message' => 'Approved', 'internal_reason' => 'Content reviewed'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->post(route('admin.sites.suspend', $site), ['reason' => 'Operational check'])->assertRedirect();
        $this->post(route('admin.sites.reactivate', $site), ['reason' => 'Check complete'])->assertRedirect();

        $this->assertSame(SiteStatus::Active, $site->fresh()->status);
        $this->assertDatabaseCount('site_status_history', 6);
        $this->assertDatabaseHas('audit_logs', ['event' => 'site.status.changed', 'auditable_id' => $site->id]);
    }

    public function test_approval_rechecks_the_live_primary_file_when_saved_evidence_is_missing(): void
    {
        $this->seedIdentity();
        $owner = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($owner, ['business_domain' => 'publisher-owner.example']);
        $site = $this->makeSiteFor($publisher, $owner);
        $site->update(['status' => SiteStatus::PendingReview]);
        app(HorusSellerIdentityService::class)->ensureForSite($site, $owner);
        $service = app(SiteAdsTxtInstallationService::class);
        $records = $service->bundle($site->fresh())['core_records'];
        Http::fake(['*' => Http::sequence()
            ->push($records[0], 200, ['Content-Type' => 'text/plain'])
            ->push(implode("\n", $records), 200, ['Content-Type' => 'text/plain'])]);
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $this->post(route('admin.sites.approve', $site))->assertSessionHasErrors([
            'approval' => $site->primary_domain.': Missing required DIRECT record(s): '.$records[1],
        ]);
        $this->assertSame(SiteStatus::PendingReview, $site->fresh()->status);
        $this->post(route('admin.sites.approve', $site))->assertSessionHasNoErrors();
        $this->assertTrue($service->hasCurrentCoreVerification($site->fresh()));
        $this->assertSame(SiteStatus::Active, $site->fresh()->status);
    }

    public function test_super_admin_can_force_approve_and_activate_draft_website_without_ads_txt_verification(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser, ['business_domain' => 'publisher-owner.example']);
        $site = $this->makeSiteFor($publisher, $publisherUser);
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);

        $this->assertSame(SiteStatus::Draft, $site->status);
        $this->assertFalse(app(SiteAdsTxtInstallationService::class)->hasCurrentCoreVerification($site));

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.sites.force-activate', $site), [
                'reason' => 'Approved for an emergency managed launch.',
                'confirmation' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $site->refresh();
        $this->assertSame(SiteStatus::Active, $site->status);
        $this->assertNotNull($site->submitted_at);
        $this->assertNotNull($site->approved_at);
        $this->assertDatabaseHas('site_status_history', [
            'site_id' => $site->id,
            'previous_status' => SiteStatus::Draft->value,
            'new_status' => SiteStatus::PendingReview->value,
        ]);
        $this->assertDatabaseHas('site_status_history', [
            'site_id' => $site->id,
            'previous_status' => SiteStatus::PendingReview->value,
            'new_status' => SiteStatus::Approved->value,
        ]);
        $this->assertDatabaseHas('site_status_history', [
            'site_id' => $site->id,
            'previous_status' => SiteStatus::Approved->value,
            'new_status' => SiteStatus::Active->value,
        ]);
        $this->assertDatabaseHas('site_reviews', [
            'site_id' => $site->id,
            'decision' => 'APPROVED',
            'internal_reason' => 'Approved for an emergency managed launch.',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'site.force_approved_and_activated',
            'auditable_id' => $site->id,
        ]);
        $this->assertDatabaseHas('config_versions', [
            'site_id' => $site->id,
            'environment' => 'PRODUCTION',
        ]);
    }

    public function test_force_activation_is_restricted_to_super_admin_even_when_other_admin_can_review_sites(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($publisherUser), $publisherUser);
        $operationsAdmin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::OperationsAdmin);

        $this->actingAs($operationsAdmin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.sites.force-activate', $site), [
                'reason' => 'Attempted operational override.',
                'confirmation' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(SiteStatus::Draft, $site->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', [
            'event' => 'site.force_approved_and_activated',
            'auditable_id' => $site->id,
        ]);
    }

    public function test_force_activation_requires_explicit_reason_and_confirmation(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($publisherUser), $publisherUser);
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.sites.force-activate', $site), [])
            ->assertRedirect()
            ->assertSessionHasErrors(['reason', 'confirmation']);

        $this->assertSame(SiteStatus::Draft, $site->fresh()->status);
    }

    public function test_serving_mode_can_change_back_to_horus_gam_without_changing_installation_code(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($publisherUser), $publisherUser);
        $code = $site->installationCode();
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.sites.serving-mode', $site), ['serving_mode' => 'PUBLISHER_GAM', 'reason' => 'Publisher requested test'])->assertRedirect();
        $firstChange = ServingModeChange::firstOrFail();
        $this->post(route('admin.sites.serving-mode', $site), ['serving_mode' => 'HORUS_GAM', 'reason' => 'Return to platform default', 'rollback_reference_id' => $firstChange->id])->assertRedirect();

        $site->refresh();
        $this->assertSame(ServingMode::HorusGam, $site->serving_mode);
        $this->assertSame($code, $site->installationCode());
        $this->assertDatabaseCount('serving_mode_changes', 2);
        $this->assertDatabaseHas('serving_mode_changes', ['site_id' => $site->id, 'new_mode' => 'HORUS_GAM', 'rollback_reference_id' => $firstChange->id]);
    }

    public function test_revenue_share_and_emergency_pause_are_synchronized_and_audited(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($publisherUser), $publisherUser);
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.sites.revenue-share', $site), ['revenue_share_percent' => 75.5, 'reason' => 'Signed amendment'])->assertRedirect();
        $this->post(route('admin.sites.emergency-pause', $site), ['reason' => 'Publisher request'])->assertRedirect();

        $site->refresh();
        $this->assertSame('75.50', $site->default_revenue_share_percent);
        $this->assertSame('75.50', $site->servingSettings->revenue_share_percent);
        $websiteRule = RevenueRule::withoutGlobalScopes()
            ->where('scope_type', RevenueRuleScope::Website->value)
            ->where('scope_id', $site->id)
            ->where('name', 'Website revenue share override')
            ->firstOrFail();
        $this->assertSame(7550, (int) $websiteRule->currentVersion->publisher_share_bp);
        $this->assertSame(
            $websiteRule->current_version_id,
            app(RevenueRuleService::class)->resolve(now(), [
                'publisher_id' => $site->publisher_id,
                'site_id' => $site->id,
            ], 'USD')->id,
        );
        $this->assertSame(ServingMode::Paused, $site->serving_mode);
        $this->assertSame(SiteStatus::Suspended, $site->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'site.revenue_share.changed', 'auditable_id' => $site->id]);
    }

    public function test_rejection_internal_data_is_hidden_from_publisher_and_site_can_be_archived(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($publisherUser), $publisherUser);
        $this->actingAs($publisherUser)->post(route('publisher.sites.submit', $site));
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.sites.reject', $site), ['publisher_message' => 'Please clarify ownership.', 'internal_reason' => 'PRIVATE REVIEW REASON'])->assertRedirect();
        $this->post(route('admin.sites.notes.store', $site), ['note' => 'PRIVATE SITE NOTE'])->assertRedirect();
        $this->post(route('admin.sites.archive', $site), ['reason' => 'Publisher withdrew the site'])->assertRedirect();

        $this->assertSame(SiteStatus::Archived, $site->fresh()->status);
        $this->actingAs($publisherUser)->get(route('publisher.sites.show', $site))
            ->assertOk()->assertSee('Please clarify ownership.')->assertDontSee('PRIVATE REVIEW REASON')->assertDontSee('PRIVATE SITE NOTE');
    }

    private function verifyCurrentHorusAdsTxt(Site $site, User $publisherUser): void
    {
        app(HorusSellerIdentityService::class)->ensureForSite($site, $publisherUser);
        $service = app(SiteAdsTxtInstallationService::class);
        $bundle = $service->bundle($site->fresh());
        $this->assertTrue($bundle['available']);

        Http::fake(['*' => Http::response(implode("\n", $bundle['core_records'])."\n", 200, ['Content-Type' => 'text/plain'])]);
        $domain = $site->domains()->where('is_primary', true)->firstOrFail();
        $verification = $service->verify($site->fresh(), $domain, $publisherUser);

        $this->assertSame('VERIFIED', $verification->status);
        $this->assertTrue($service->hasCurrentCoreVerification($site->fresh()));
    }
}
