<?php

namespace Tests\Feature;

use App\Enums\AdsTxtComplianceStatus;
use App\Enums\ContractStatus;
use App\Enums\OrganizationType;
use App\Enums\RevenueRuleScope;
use App\Enums\RoleName;
use App\Enums\ServingMode;
use App\Enums\SiteStatus;
use App\Jobs\VerifySiteAdsTxt;
use App\Models\Publisher;
use App\Models\PublisherContract;
use App\Models\RevenueRule;
use App\Models\SellerDeclaration;
use App\Models\Site;
use App\Models\SupplyChainCheck;
use App\Models\User;
use App\Services\Compliance\AdsTxtComplianceService;
use App\Services\Compliance\AdsTxtVerifier;
use App\Services\Monetization\SiteMonetizationReadinessService;
use App\Services\Reporting\RevenueRuleService;
use App\Services\Sites\SiteLifecycleService;
use App\Services\SupplyChain\HorusSellerIdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class NewWebsiteDefaultsAndActivationAdsTxtTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    /** What the publisher's live ads.txt serves; null means the host is down. */
    private ?string $liveAdsTxt = null;

    public function test_activation_queues_ads_txt_reverification_that_clears_the_stale_state(): void
    {
        [$site, $admin] = $this->siteVerifiedForActivation();
        Queue::fake();

        $this->activate($site, $admin);

        Queue::assertPushed(VerifySiteAdsTxt::class, fn (VerifySiteAdsTxt $job): bool => $job->siteId === $site->id
            && $job->connection === 'database');

        // The bug: the activation-time check no longer matches the production file.
        $compliance = app(AdsTxtComplianceService::class);
        $before = $compliance->summary($site->refresh());
        $this->assertSame('PRODUCTION', $before['phase']);
        $this->assertSame(AdsTxtComplianceStatus::Stale->value, $before['status']);
        $this->assertSame('DEGRADED', $this->adsTxtModule($site)['status']);

        $this->liveAdsTxt = $compliance->canonical($site)['content'];
        $this->travel(1)->minutes();
        (new VerifySiteAdsTxt($site->id))->handle(app(AdsTxtVerifier::class));

        $after = $compliance->summary($site->refresh());
        $this->assertSame(AdsTxtComplianceStatus::Compliant->value, $after['status']);
        $this->assertSame('FRESH', $after['verification_state']);
        $this->assertSame('ACTIVE', $this->adsTxtModule($site)['status']);
        $this->assertSame('SCHEDULED', SupplyChainCheck::withoutGlobalScopes()->where('site_id', $site->id)->latest('checked_at')->value('trigger'));
    }

    public function test_activation_without_any_previous_check_is_verified_too(): void
    {
        $this->seedIdentity();
        $admin = $this->horusAdmin();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($publisherUser), $publisherUser);
        Queue::fake();

        $this->activate($site, $admin);

        Queue::assertPushed(VerifySiteAdsTxt::class, 1);
    }

    public function test_only_activation_queues_the_reverification(): void
    {
        $this->seedIdentity();
        $admin = $this->horusAdmin();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($publisherUser), $publisherUser);
        Queue::fake();

        $lifecycle = app(SiteLifecycleService::class);
        $lifecycle->transition($site, SiteStatus::PendingReview, $admin);
        $lifecycle->transition($site->refresh(), SiteStatus::Approved, $admin);
        $lifecycle->changeServingMode($site->refresh(), ServingMode::HorusGam, $admin, 'Use Horus GAM.');

        Queue::assertNotPushed(VerifySiteAdsTxt::class);
    }

    public function test_reverification_job_skips_websites_that_are_not_active(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($publisherUser), $publisherUser);
        Http::fake();

        (new VerifySiteAdsTxt($site->id))->handle(app(AdsTxtVerifier::class));
        (new VerifySiteAdsTxt('01JMISSINGSITE0000000000000'))->handle(app(AdsTxtVerifier::class));

        Http::assertNothingSent();
        $this->assertSame(0, SupplyChainCheck::withoutGlobalScopes()->where('site_id', $site->id)->count());
    }

    public function test_reverification_job_never_fails_the_activation_when_the_site_is_unreachable(): void
    {
        [$site, $admin] = $this->siteVerifiedForActivation();
        Queue::fake();
        $this->activate($site, $admin);
        $this->liveAdsTxt = null;
        $this->travel(1)->minutes();

        (new VerifySiteAdsTxt($site->id))->handle(app(AdsTxtVerifier::class));

        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
        $this->assertSame(AdsTxtComplianceStatus::Unreachable->value, SupplyChainCheck::withoutGlobalScopes()
            ->where('site_id', $site->id)->latest('checked_at')->value('status'));
    }

    public function test_new_websites_start_in_horus_direct_for_publisher_and_admin_creation(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $site = $this->makeSiteFor($this->makePublisherFor($publisherUser), $publisherUser);

        $this->assertSame(ServingMode::HorusDirect, SiteLifecycleService::NEW_SITE_SERVING_MODE);
        $this->assertSame(ServingMode::HorusDirect, $site->serving_mode);
        $this->assertSame(ServingMode::HorusDirect, $site->servingSettings->serving_mode);
        $this->assertDatabaseHas('audit_logs', ['event' => 'site.created', 'auditable_id' => $site->id]);
    }

    public function test_existing_websites_keep_their_serving_mode_and_share(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser);
        $existing = Site::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id,
            'publisher_id' => $publisher->id,
            'display_name' => 'Older Site',
            'primary_domain' => 'older.example',
            'content_category' => 'NEWS',
            'country' => 'US',
            'serving_mode' => ServingMode::HorusGam,
            'default_revenue_share_percent' => 70,
        ]);

        $this->makeSiteFor($publisher, $publisherUser, ['default_revenue_share_percent' => $publisher->newWebsiteRevenueShare()]);

        $existing->refresh();
        $this->assertSame(ServingMode::HorusGam, $existing->serving_mode);
        $this->assertSame('70.00', $existing->default_revenue_share_percent);
        $this->assertSame(0, RevenueRule::withoutGlobalScopes()->where('scope_id', $existing->id)->count());
    }

    public function test_new_website_share_is_80_and_the_ledger_uses_it(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser);
        $this->contract($publisher, 70);

        $this->assertSame('80.00', $publisher->newWebsiteRevenueShare());
        $site = $this->makeSiteFor($publisher, $publisherUser, ['default_revenue_share_percent' => $publisher->newWebsiteRevenueShare()]);

        $this->assertSame('80.00', $site->default_revenue_share_percent);
        $this->assertSame('80.00', $site->servingSettings->revenue_share_percent);
        $rule = RevenueRule::withoutGlobalScopes()
            ->where('scope_type', RevenueRuleScope::Website->value)
            ->where('scope_id', $site->id)
            ->where('name', 'Website revenue share override')
            ->firstOrFail();
        $this->assertSame(8000, (int) $rule->currentVersion->publisher_share_bp);
        $this->assertSame(2000, (int) $rule->currentVersion->horus_share_bp);
        $resolved = app(RevenueRuleService::class)->resolve(now(), ['publisher_id' => $publisher->id, 'site_id' => $site->id], 'USD');
        $this->assertSame(8000, (int) $resolved->publisher_share_bp);

        // Other websites of the same publisher still follow the 70% contract.
        $this->assertSame(7000, (int) app(RevenueRuleService::class)->resolve(now(), ['publisher_id' => $publisher->id, 'site_id' => '01JOTHERSITE00000000000000'], 'USD')->publisher_share_bp);
    }

    public function test_publisher_without_terms_starts_new_websites_at_80(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser);

        $site = $this->makeSiteFor($publisher, $publisherUser, ['default_revenue_share_percent' => $publisher->newWebsiteRevenueShare()]);

        $this->assertSame('80.00', $site->default_revenue_share_percent);
        $this->assertSame(8000, (int) app(RevenueRuleService::class)->resolve(now(), ['publisher_id' => $publisher->id, 'site_id' => $site->id], 'USD')->publisher_share_bp);
    }

    public function test_negotiated_contract_share_is_kept_for_new_websites(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser);
        $this->contract($publisher, 65);

        $site = $this->makeSiteFor($publisher, $publisherUser, ['default_revenue_share_percent' => $publisher->newWebsiteRevenueShare()]);

        $this->assertSame('65.00', $site->default_revenue_share_percent);
        $this->assertSame(0, RevenueRule::withoutGlobalScopes()->where('scope_type', RevenueRuleScope::Website->value)->where('scope_id', $site->id)->count());
        $this->assertSame(6500, (int) app(RevenueRuleService::class)->resolve(now(), ['publisher_id' => $publisher->id, 'site_id' => $site->id], 'USD')->publisher_share_bp);
    }

    public function test_new_default_terms_at_80_need_no_extra_website_rule(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser);
        $this->contract($publisher, 80);

        $site = $this->makeSiteFor($publisher, $publisherUser, ['default_revenue_share_percent' => $publisher->newWebsiteRevenueShare()]);

        $this->assertSame('80.00', $site->default_revenue_share_percent);
        $this->assertSame(0, RevenueRule::withoutGlobalScopes()->where('scope_type', RevenueRuleScope::Website->value)->where('scope_id', $site->id)->count());
        $this->assertSame(8000, (int) app(RevenueRuleService::class)->resolve(now(), ['publisher_id' => $publisher->id, 'site_id' => $site->id], 'USD')->publisher_share_bp);
    }

    public function test_new_website_share_is_configurable(): void
    {
        config(['reporting.new_website_publisher_share_percent' => 82.5]);
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser);

        $this->assertSame('82.50', $publisher->newWebsiteRevenueShare());
        $this->assertSame('82.5', Publisher::defaultRevenueShareLabel());
    }

    public function test_admin_can_still_change_a_new_websites_share(): void
    {
        $this->seedIdentity();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser);
        $site = $this->makeSiteFor($publisher, $publisherUser, ['default_revenue_share_percent' => $publisher->newWebsiteRevenueShare()]);
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);

        app(SiteLifecycleService::class)->changeRevenueShare($site, '75', $admin, 'Signed amendment');

        $this->assertSame('75.00', $site->refresh()->default_revenue_share_percent);
        $this->assertSame(7500, (int) app(RevenueRuleService::class)->resolve(now(), ['publisher_id' => $publisher->id, 'site_id' => $site->id], 'USD')->publisher_share_bp);
        $this->assertSame(1, RevenueRule::withoutGlobalScopes()->where('scope_type', RevenueRuleScope::Website->value)->where('scope_id', $site->id)->count());
    }

    /** @return array{0: Site, 1: User} */
    private function siteVerifiedForActivation(): array
    {
        $this->seedIdentity();
        $admin = $this->horusAdmin();
        $publisherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser, ['business_domain' => 'publisher-owner.example']);
        $site = $this->makeSiteFor($publisher, $publisherUser);
        app(HorusSellerIdentityService::class)->ensureForSite($site, $publisherUser);

        $compliance = app(AdsTxtComplianceService::class);
        $activation = $compliance->canonical($site->refresh());
        $this->assertSame('ACTIVATION', $activation['phase']);
        $this->liveAdsTxt = $activation['content'];
        Http::fake(fn () => $this->liveAdsTxt === null
            ? Http::response('', 503)
            : Http::response($this->liveAdsTxt, 200, ['Content-Type' => 'text/plain']));
        app(AdsTxtVerifier::class)->verify($site, 'PUBLISHER', $publisherUser);
        $this->assertNotSame(AdsTxtComplianceStatus::Stale->value, $compliance->summary($site->refresh())['status']);

        return [$site, $admin];
    }

    private function activate(Site $site, User $admin): void
    {
        $lifecycle = app(SiteLifecycleService::class);
        $lifecycle->transition($site->refresh(), SiteStatus::PendingReview, $admin);
        $lifecycle->transition($site->refresh(), SiteStatus::Approved, $admin);
        $lifecycle->transition($site->refresh(), SiteStatus::Active, $admin, 'Activated.');
        // Production: the reviewed HMP/HMS identities are live once the website is active.
        SellerDeclaration::withoutGlobalScopes()->update(['status' => 'ACTIVE', 'review_status' => 'VERIFIED']);
    }

    private function horusAdmin(): User
    {
        return $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);
    }

    /** @return array<string, mixed> */
    private function adsTxtModule(Site $site): array
    {
        return collect(app(SiteMonetizationReadinessService::class)->admin($site->refresh())['modules'])->firstWhere('key', 'ads_txt');
    }

    private function contract(Publisher $publisher, int $share): PublisherContract
    {
        $contract = PublisherContract::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id,
            'publisher_id' => $publisher->id,
            'contract_reference' => 'HM-TEST-'.$share,
            'starts_at' => today(),
            'revenue_share_percent' => $share,
            'payment_threshold' => 100,
            'currency' => 'USD',
            'payment_terms' => 'NET_30',
            'status' => ContractStatus::Active,
        ]);
        app(RevenueRuleService::class)->ensurePublisherRegistrationTerms($contract);

        return $contract;
    }
}
