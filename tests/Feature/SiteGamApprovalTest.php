<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Enums\ServingMode;
use App\Enums\SiteStatus;
use App\Models\GamConnection;
use App\Models\Site;
use App\Models\SiteGamApproval;
use App\Models\User;
use App\Services\Gam\Contracts\GamSoapTransportInterface;
use App\Services\Gam\GamApprovalInventory;
use App\Services\Security\PublicProviderOriginValidator;
use App\Services\Sites\RegistrableDomain;
use App\Services\Sites\SiteAdsTxtInstallationService;
use App\Services\SupplyChain\HorusSellerIdentityService;
use Database\Seeders\DemandNetworkSeeder;
use Database\Seeders\InventoryDeliverySeeder;
use Database\Seeders\ReportingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithGam;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\Fakes\FakeGamApprovalTransport;
use Tests\TestCase;

class SiteGamApprovalTest extends TestCase
{
    use InteractsWithGam, InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private User $admin;

    private User $owner;

    private GamConnection $gam;

    private FakeGamApprovalTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PublicProviderOriginValidator::class, new class extends PublicProviderOriginValidator
        {
            protected function resolveAddresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        $this->seedIdentity();
        $this->seed([InventoryDeliverySeeder::class, DemandNetworkSeeder::class, ReportingSeeder::class]);
        $this->admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);
        $this->owner = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $this->makeGamConnection($this->admin->organization, $this->admin);
        $this->gam = $this->makeGamConnection($this->admin->organization, $this->admin, ['is_primary' => false, 'is_reporting_only' => true]);
        $this->transport = new FakeGamApprovalTransport;
        $this->app->instance(GamSoapTransportInterface::class, $this->transport);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['publisher.co.uk'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['news.publisher.co.uk'])]
    public function test_selected_reporting_connection_is_used_for_inventory_ads_and_reports_across_retry(string $host): void
    {
        $site = $this->pendingSite($host);
        if ($host !== 'publisher.co.uk') {
            $this->transport->sites['publisher.co.uk'] = ['id' => '22', 'url' => 'publisher.co.uk', 'approvalStatus' => 'DRAFT'];
        }
        $this->transport->failVideo = true;
        $this->actingAs($this->admin)->withSession(['two_factor_passed_at' => now()->timestamp]);

        $dry = app(GamApprovalInventory::class)->prepare($this->gam, $site->primary_domain, true);
        $this->assertSame('0', $dry['display']['id']);
        $this->assertSame([], $this->transport->writes);

        $this->post(route('admin.sites.approve', $site), ['gam_connection_id' => $this->gam->id])->assertSessionHasNoErrors();
        $this->post(route('admin.sites.approve', $site), ['gam_connection_id' => $this->gam->id])->assertSessionHasNoErrors();
        $this->assertSame(1, SiteGamApproval::count());
        $this->get(route('admin.sites.show', $site))->assertOk()->assertSee('data-gam-approval-progress', false)
            ->assertDontSee(route('admin.sites.approve', $site), false);

        $this->artisan('gam:process-site-approvals')->assertSuccessful();
        $job = SiteGamApproval::findOrFail($site->id);
        $this->assertStringContainsString('video write', $job->error ?? '');
        $this->assertSame('failed', $job->progress['video_unit']['state']);
        $this->assertSame('done', $job->progress['display_unit']['state']);
        $this->assertArrayNotHasKey('ads_display', $job->progress);
        $this->assertSame(SiteStatus::PendingReview, $site->fresh()->status);
        $this->assertCount(0, $site->placements);
        $this->get(route('admin.sites.gam-approval.show', $site))->assertOk()
            ->assertSee('data-state="failed"', false)->assertSee('Google video write temporarily failed');

        $this->travel(2)->minutes();
        $this->transport->failVideo = false;
        $this->artisan('gam:process-site-approvals')->assertSuccessful();
        $job->refresh();
        $this->assertSame('COMPLETE', $job->status, $job->error ?? '');
        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
        $this->assertCount(7, $site->placements);
        $this->assertSame($this->transport->unitNamed($host.'-display')['id'], $site->currentGamReportBinding->ad_unit_id);
        $this->assertSame($this->transport->unitNamed($host.'-video')['id'], $site->currentGamVideoReportBinding->ad_unit_id);
        $this->assertSame($this->gam->id, $site->currentGamReportBinding->gam_connection_id);
        $this->assertSame($this->gam->id, $site->currentGamVideoReportBinding->gam_connection_id);
        $this->assertSame([$this->gam->id], array_values(array_unique($this->transport->connections)));

        $expected = $host === 'publisher.co.uk'
            ? ['createSites:publisher.co.uk', 'submit:publisher.co.uk', 'publisher.co.uk', $host.'-display', $host.'-video']
            : ['submit:publisher.co.uk', 'createSites:'.$host, 'submit:'.$host, 'publisher.co.uk', $host.'-display', $host.'-video'];
        $this->assertSame($expected, $this->transport->writes);
        $display = $this->transport->unitNamed($host.'-display');
        $this->assertTrue($display['isFluid'] && $display['isInterstitial'] && $display['isNative']);
        $this->assertSame($this->transport->unitNamed('publisher.co.uk')['id'], $display['parentId']);

        $steps = collect(\App\Services\Sites\SiteGamApprovalService::steps($job));
        $this->assertSame($host !== 'publisher.co.uk', $steps->has('subsite'));
        $this->assertSame(['done'], $steps->pluck('state')->unique()->values()->all());
        $this->assertStringContainsString('Administrator', $steps['access']['detail']);

        // New websites serve through Horus Direct: the GAM ad unit paths ride the
        // direct tags while the GAM engine itself stays off.
        $this->assertSame(ServingMode::HorusDirect, $site->serving_mode);
        $payload = $site->configVersions()->latest('version')->firstOrFail()->payload;
        $this->assertSame('HORUS_DIRECT', $payload['servingMode']);
        $this->assertFalse((bool) data_get($payload, 'engines.gam.enabled'));
        $this->assertSame($this->gam->id, $site->gam_connection_id);
        $this->assertSame((string) $this->gam->network_code, (string) $site->current_gam_network_code);
        $this->assertStringContainsString($job->inventory['display']['path'], json_encode($payload, JSON_UNESCAPED_SLASHES));
        $tag = data_get($payload, 'directDemand.placements.quick_video_floating.candidates.0.tag.container.attributes.data-hm-vast-url');
        parse_str(parse_url(base64_decode($tag, true), PHP_URL_QUERY), $query);
        $this->assertSame($job->inventory['video']['path'], $query['iu']);
    }

    public function test_display_and_video_units_get_every_standard_size_plus_network_sizes_and_special_formats(): void
    {
        $inventory = app(GamApprovalInventory::class)->prepare($this->gam, 'publisher.example');

        $display = $this->transport->sizesOf('publisher.example-display');
        foreach (['300x250', '728x90', '970x250', '300x600', '320x50', '160x600', '1x1', '234x61'] as $size) {
            $this->assertContains($size, $display);
        }
        $this->assertCount(count(GamApprovalInventory::DISPLAY_SIZES) + 1, $display);
        $this->assertSame($display, array_values(array_unique($display)));
        $this->assertNotContains('-1x-1', $display);

        $video = $this->transport->sizesOf('publisher.example-video');
        foreach (['640x480', '640x360', '1280x720', '1920x1080', '400x300', '1080x1920'] as $size) {
            $this->assertContains($size, $video);
        }
        $this->assertCount(count(GamApprovalInventory::VIDEO_SIZES), $video);
        $this->assertSame(['VIDEO_PLAYER'], collect($this->transport->unitNamed('publisher.example-video')['adUnitSizes'])->pluck('environmentType')->unique()->values()->all());
        $this->assertArrayNotHasKey('isFluid', $this->transport->unitNamed('publisher.example-video'));
        $this->assertSame(count($display), $inventory['display']['sizes']);
        $this->assertSame(count($video), $inventory['video']['sizes']);
    }

    public function test_subdomain_without_primary_site_adds_and_submits_the_primary_domain_first(): void
    {
        $steps = [];
        $inventory = app(GamApprovalInventory::class)->prepare($this->gam, 'blog.example-news.com', progress: function (string $step, string $state) use (&$steps) {
            $steps[] = $step.':'.$state;
        });

        $this->assertSame([
            'createSites:example-news.com', 'submit:example-news.com',
            'createSites:blog.example-news.com', 'submit:blog.example-news.com',
            'example-news.com', 'blog.example-news.com-display', 'blog.example-news.com-video',
        ], $this->transport->writes);
        $this->assertSame('example-news.com', $inventory['site_url']);
        $this->assertSame('SUBMITTED', $inventory['site_status']);
        $this->assertSame(['url' => 'blog.example-news.com', 'state' => 'done', 'status' => 'SUBMITTED', 'detail' => 'SUBMITTED'], $inventory['subsite']);
        $this->assertStringStartsWith('/'.$this->gam->network_code.'/example-news.com/blog.example-news.com-display', $inventory['display']['path']);
        $this->assertSame(['access:running', 'access:done', 'site:running', 'site:done', 'subsite:running', 'subsite:done', 'parent:running', 'parent:done',
            'display_unit:running', 'display_unit:done', 'video_unit:running', 'video_unit:done'], $steps);
    }

    public function test_existing_parent_unit_is_reused_for_a_second_subdomain(): void
    {
        app(GamApprovalInventory::class)->prepare($this->gam, 'example-news.com');
        $this->transport->writes = [];
        app(GamApprovalInventory::class)->prepare($this->gam, 'sport.example-news.com');

        $this->assertSame(['createSites:sport.example-news.com', 'submit:sport.example-news.com', 'sport.example-news.com-display', 'sport.example-news.com-video'], $this->transport->writes);
        $parent = $this->transport->unitNamed('example-news.com');
        $this->assertSame($parent['id'], $this->transport->unitNamed('sport.example-news.com-display')['parentId']);
        $this->assertCount(1, collect($this->transport->units)->where('name', 'example-news.com'));
    }

    public function test_refused_subsite_does_not_block_setup_because_subdomains_inherit_the_primary_approval(): void
    {
        $this->transport->sites['example-news.com'] = ['id' => '40', 'url' => 'example-news.com', 'approvalStatus' => 'APPROVED'];
        $this->transport->refuseSites = ['blog.example-news.com'];

        $inventory = app(GamApprovalInventory::class)->prepare($this->gam, 'blog.example-news.com');

        $this->assertSame('APPROVED', $inventory['site_status']);
        $this->assertSame('warning', $inventory['subsite']['state']);
        $this->assertStringContainsString('INVALID_URL_FOR_SITE', $inventory['subsite']['detail']);
        $this->assertSame(['example-news.com', 'blog.example-news.com-display', 'blog.example-news.com-video'], $this->transport->writes);
    }

    public function test_existing_units_only_receive_missing_sizes_and_flags(): void
    {
        $this->transport->units = [
            ['id' => '50', 'parentId' => '1', 'name' => 'publisher.example', 'adUnitCode' => 'publisher.example', 'status' => 'ACTIVE'],
            ['id' => '51', 'parentId' => '50', 'name' => 'publisher.example-display', 'adUnitCode' => 'publisher.example-display', 'status' => 'ACTIVE',
                'adUnitSizes' => [['size' => ['width' => 300, 'height' => 250], 'environmentType' => 'BROWSER']]],
            ['id' => '52', 'parentId' => '50', 'name' => 'publisher.example-video', 'adUnitCode' => 'publisher.example-video', 'status' => 'ACTIVE',
                'adUnitSizes' => collect(GamApprovalInventory::VIDEO_SIZES)->map(fn ($s) => ['size' => ['width' => $s[0], 'height' => $s[1], 'isAspectRatio' => false], 'environmentType' => 'VIDEO_PLAYER'])->all()],
        ];
        $this->transport->sites['publisher.example'] = ['id' => '40', 'url' => 'publisher.example', 'approvalStatus' => 'APPROVED'];

        $inventory = app(GamApprovalInventory::class)->prepare($this->gam, 'publisher.example');

        $this->assertSame(['update:publisher.example-display'], $this->transport->writes);
        $display = $this->transport->sizesOf('publisher.example-display');
        $this->assertSame('300x250', $display[0]);
        $this->assertCount(count(GamApprovalInventory::DISPLAY_SIZES) + 1, $display);
        $this->assertTrue($this->transport->unitNamed('publisher.example-display')['isFluid']);
        $this->assertSame('/'.$this->gam->network_code.'/publisher.example/publisher.example-video', $inventory['video']['path']);
    }

    public function test_disapproved_primary_site_is_flagged_and_every_later_step_still_runs(): void
    {
        $this->transport->sites['publisher.example'] = ['id' => '40', 'url' => 'publisher.example', 'approvalStatus' => 'DISAPPROVED'];
        $states = [];

        $inventory = app(GamApprovalInventory::class)->prepare($this->gam, 'publisher.example', progress: function (string $step, string $state, ?string $detail) use (&$states) {
            $states[$step] = [$state, $detail];
        });

        $this->assertSame('warning', $states['site'][0]);
        $this->assertStringContainsString('publisher.example · Google site review: DISAPPROVED; setup continued', $states['site'][1]);
        $this->assertSame('DISAPPROVED', $inventory['site_status']);
        $this->assertSame('publisher.example', $inventory['site_url']);
        // A disapproved site is not submitted again; inventory is still created.
        $this->assertSame(['publisher.example', 'publisher.example-display', 'publisher.example-video'], $this->transport->writes);
        $this->assertSame(['done', 'done', 'done'], [$states['parent'][0], $states['display_unit'][0], $states['video_unit'][0]]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['refused add'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['refused submission'])]
    public function test_google_refusing_the_primary_site_does_not_block_the_setup(string $case): void
    {
        if ($case === 'refused add') {
            $this->transport->refuseSites = ['example-news.com'];
        } else {
            $this->transport->refuseSubmit = ['example-news.com'];
        }
        $states = [];

        $inventory = app(GamApprovalInventory::class)->prepare($this->gam, 'blog.example-news.com', progress: function (string $step, string $state, ?string $detail) use (&$states) {
            $states[$step] = [$state, $detail];
        });

        $this->assertSame('warning', $states['site'][0]);
        $this->assertStringContainsString($case === 'refused add' ? 'Not added; setup continued' : 'Added; submission refused, setup continued', $states['site'][1]);
        $this->assertStringContainsString($case === 'refused add' ? 'INVALID_URL_FOR_SITE' : 'did not accept the site submission', $states['site'][1]);
        $this->assertSame($case === 'refused add' ? null : 'DRAFT', $inventory['site_status']);
        $this->assertSame('done', $inventory['subsite']['state']);
        $this->assertSame(['done', 'done', 'done'], [$states['parent'][0], $states['display_unit'][0], $states['video_unit'][0]]);
        $this->assertSame(array_values(array_filter([
            $case === 'refused add' ? null : 'createSites:example-news.com',
            'createSites:blog.example-news.com', 'submit:blog.example-news.com',
            'example-news.com', 'blog.example-news.com-display', 'blog.example-news.com-video',
        ])), $this->transport->writes);
    }

    public function test_website_with_a_disapproved_google_site_is_approved_and_activated(): void
    {
        $site = $this->pendingSite('publisher.example');
        $this->transport->sites['publisher.example'] = ['id' => '40', 'url' => 'publisher.example', 'approvalStatus' => 'DISAPPROVED'];
        $this->actingAs($this->admin)->withSession(['two_factor_passed_at' => now()->timestamp]);

        $this->post(route('admin.sites.approve', $site), ['gam_connection_id' => $this->gam->id])->assertSessionHasNoErrors();
        $this->artisan('gam:process-site-approvals')->assertSuccessful();

        $job = SiteGamApproval::findOrFail($site->id);
        $this->assertSame('COMPLETE', $job->status, $job->error ?? '');
        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
        $this->assertCount(7, $site->placements);
        $this->assertSame($this->transport->unitNamed('publisher.example-display')['id'], $site->currentGamReportBinding->ad_unit_id);
        $this->assertSame($this->transport->unitNamed('publisher.example-video')['id'], $site->currentGamVideoReportBinding->ad_unit_id);
        $steps = collect(\App\Services\Sites\SiteGamApprovalService::steps($job));
        $this->assertSame('warning', $steps['site']['state']);
        $this->assertSame(['done'], $steps->except('site')->pluck('state')->unique()->values()->all());
        $this->get(route('admin.sites.gam-approval.show', $site))->assertOk()
            ->assertSee('data-step="site" data-state="warning"', false)
            ->assertSee('Google site review: DISAPPROVED')
            ->assertDontSee('data-gam-approval-retry', false);
    }

    public function test_stopped_setup_can_be_retried_in_one_click_and_finishes(): void
    {
        $site = $this->pendingSite('publisher.example');
        $this->transport->failVideo = true;
        $this->actingAs($this->admin)->withSession(['two_factor_passed_at' => now()->timestamp]);

        $this->post(route('admin.sites.gam-approval.retry', $site))->assertNotFound();
        $this->post(route('admin.sites.approve', $site), ['gam_connection_id' => $this->gam->id])->assertSessionHasNoErrors();
        $this->post(route('admin.sites.gam-approval.retry', $site))->assertSessionHasErrors('approval');
        foreach ([1, 2, 3] as $attempt) {
            $this->artisan('gam:process-site-approvals')->assertSuccessful();
            $this->travel($attempt + 1)->minutes();
        }
        $job = SiteGamApproval::findOrFail($site->id);
        $this->assertSame('FAILED', $job->status);
        $this->get(route('admin.sites.gam-approval.show', $site))->assertOk()
            ->assertSee('data-gam-approval-retry', false)
            ->assertSee(route('admin.sites.gam-approval.retry', $site), false);

        $this->transport->failVideo = false;
        $this->post(route('admin.sites.gam-approval.retry', $site))->assertRedirect()->assertSessionHasNoErrors();
        $job->refresh();
        $this->assertSame('QUEUED', $job->status);
        $this->assertSame(0, $job->attempts);
        $this->assertNull($job->progress);
        $this->assertSame($this->gam->id, $job->gam_connection_id);

        $this->artisan('gam:process-site-approvals')->assertSuccessful();
        $this->assertSame('COMPLETE', $job->fresh()->status);
        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
        // Units made before the stop are reused, not created twice.
        $this->assertCount(1, collect($this->transport->units)->where('name', 'publisher.example-display'));
        $this->post(route('admin.sites.gam-approval.retry', $site))->assertSessionHasErrors('approval');
    }

    public function test_non_administrator_google_user_is_flagged_before_writes(): void
    {
        $this->transport->roleName = 'Trafficker';
        $this->transport->roleId = '-5';
        $states = [];
        $inventory = app(GamApprovalInventory::class)->prepare($this->gam, 'publisher.example', true, function (string $step, string $state, ?string $detail) use (&$states) {
            $states[$step] = [$state, $detail];
        });

        $this->assertSame(['role' => 'Trafficker', 'administrator' => false], $inventory['access']);
        $this->assertSame('warning', $states['access'][0]);
        $this->assertStringContainsString('Trafficker', $states['access'][1]);
        $this->assertSame([], $this->transport->writes);

        $this->artisan('gam:check-site-approval')
            ->expectsOutputToContain("Google user role 'Trafficker' is not Administrator")
            ->expectsOutputToContain('GAM approval preview: 1/1 connected reporting networks passed')
            ->assertSuccessful();
        $this->assertSame([], $this->transport->writes);
    }

    public function test_administrator_check_reports_expected_write_access(): void
    {
        $this->artisan('gam:check-site-approval')
            ->expectsOutputToContain('Network #1: Google user role Administrator')
            ->assertSuccessful();
    }

    public function test_post_deploy_check_warns_about_gam_sites_without_failing_or_printing_google_text(): void
    {
        $this->transport->failSiteReads = true;

        $this->artisan('gam:check-site-approval')
            ->expectsOutputToContain("GAM Sites check needs attention; website setups continue without Google's site review")
            ->doesntExpectOutputToContain('PERMISSION_DENIED')
            ->expectsOutputToContain('GAM approval preview: 1/1 connected reporting networks passed')
            ->assertSuccessful();
        $this->assertSame([], $this->transport->writes);
    }

    public function test_urls_manual_step_is_shown_and_can_be_marked_done_and_reopened(): void
    {
        $site = $this->pendingSite('publisher.example');
        SiteGamApproval::create([
            'site_id' => $site->id, 'gam_connection_id' => $this->gam->id, 'network_code' => $this->gam->network_code, 'actor_id' => $this->admin->id,
            'domain' => 'publisher.example', 'status' => 'RUNNING', 'review' => [], 'next_attempt_at' => now(),
            'progress' => ['access' => ['state' => 'done', 'detail' => 'Administrator', 'at' => now()->toIso8601String()], 'site' => ['state' => 'running', 'detail' => 'publisher.example', 'at' => null]],
        ]);
        $this->actingAs($this->admin)->withSession(['two_factor_passed_at' => now()->timestamp]);

        $this->get(route('admin.sites.gam-approval.show', $site))->assertOk()
            ->assertSee('data-status="RUNNING"', false)
            ->assertSee('data-step="site" data-state="running"', false)
            ->assertSee('data-step="parent" data-state="pending"', false)
            ->assertDontSee('data-step="subsite"', false)
            ->assertSee('Video in-stream · Branded')
            ->assertSee('https://admanager.google.com/'.$this->gam->network_code, false)
            ->assertSee('data-step="urls" data-state="manual"', false);

        $this->post(route('admin.sites.gam-approval.urls', $site), ['done' => 1])->assertRedirect();
        $job = SiteGamApproval::findOrFail($site->id);
        $this->assertNotNull($job->urls_confirmed_at);
        $this->assertSame($this->admin->id, $job->urls_confirmed_by);
        $this->get(route('admin.sites.gam-approval.show', $site))->assertSee('data-step="urls" data-state="done"', false)->assertSee($this->admin->name);

        $this->post(route('admin.sites.gam-approval.urls', $site), ['done' => 0])->assertRedirect();
        $this->assertNull($job->fresh()->urls_confirmed_at);
    }

    public function test_publishers_cannot_read_or_change_the_gam_setup(): void
    {
        $site = $this->pendingSite('publisher.example');
        SiteGamApproval::create([
            'site_id' => $site->id, 'gam_connection_id' => $this->gam->id, 'network_code' => $this->gam->network_code, 'actor_id' => $this->admin->id,
            'domain' => 'publisher.example', 'status' => 'COMPLETE', 'review' => [],
        ]);
        $this->actingAs($this->owner)->withSession(['two_factor_passed_at' => now()->timestamp]);

        $this->get(route('admin.sites.gam-approval.show', $site))->assertForbidden();
        $this->post(route('admin.sites.gam-approval.urls', $site), ['done' => 1])->assertForbidden();
        $this->post(route('admin.sites.gam-approval.retry', $site))->assertForbidden();
        $this->get(route('publisher.sites.show', $site))->assertOk()->assertDontSee('data-gam-approval-progress', false);
        $this->assertNull(SiteGamApproval::findOrFail($site->id)->urls_confirmed_at);
    }

    public function test_registrable_domains_handle_private_and_multi_label_suffixes(): void
    {
        $this->assertSame('shop.github.io', RegistrableDomain::forHost('news.shop.github.io'));
        $this->assertSame('example.com.eg', RegistrableDomain::forHost('ads.example.com.eg'));
    }

    private function pendingSite(string $host): Site
    {
        $publisher = $this->makePublisherFor($this->owner, ['business_domain' => 'publisher.example']);
        $site = $this->makeSiteFor($publisher, $this->owner, ['primary_domain' => $host]);
        $site->update(['status' => SiteStatus::PendingReview]);
        app(HorusSellerIdentityService::class)->ensureForSite($site, $this->owner);
        $bundle = app(SiteAdsTxtInstallationService::class)->bundle($site->fresh());
        Http::fake(['*' => Http::response(implode("\n", $bundle['core_records']), 200, ['Content-Type' => 'text/plain'])]);

        return $site;
    }
}
