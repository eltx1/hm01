<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Enums\SiteStatus;
use App\Models\GamConnection;
use App\Models\SiteGamApproval;
use App\Services\Gam\Contracts\GamSoapTransportInterface;
use App\Services\Gam\GamApprovalInventory;
use App\Services\Gam\GamSoapPayloadHydrator;
use App\Services\Gam\GamSoapVersionResolver;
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
use Tests\TestCase;

class SiteGamApprovalTest extends TestCase
{
    use InteractsWithGam, InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    #[\PHPUnit\Framework\Attributes\TestWith(['publisher.co.uk'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['news.publisher.co.uk'])]
    public function test_selected_reporting_connection_is_used_for_inventory_ads_and_reports_across_retry(string $host): void
    {
        $this->app->instance(PublicProviderOriginValidator::class, new class extends PublicProviderOriginValidator
        {
            protected function resolveAddresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        $this->seedIdentity();
        $this->seed([InventoryDeliverySeeder::class, DemandNetworkSeeder::class, ReportingSeeder::class]);
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);
        $owner = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($owner, ['business_domain' => 'publisher.example']);
        $site = $this->makeSiteFor($publisher, $owner, ['primary_domain' => $host]);
        $site->update(['status' => SiteStatus::PendingReview]);
        app(HorusSellerIdentityService::class)->ensureForSite($site, $owner);
        $bundle = app(SiteAdsTxtInstallationService::class)->bundle($site->fresh());
        Http::fake(['*' => Http::response(implode("\n", $bundle['core_records']), 200, ['Content-Type' => 'text/plain'])]);
        $this->makeGamConnection($admin->organization, $admin);
        $gam = $this->makeGamConnection($admin->organization, $admin, ['is_primary' => false, 'is_reporting_only' => true]);
        $transport = new class implements GamSoapTransportInterface
        {
            public array $units = [];

            public array $connections = [];

            public array $writes = [];

            public bool $failVideo = true;

            public bool $submitted = false;

            public bool $existingSite = true;

            public function call(GamConnection $connection, string $service, string $method, array $payload = []): array
            {
                $this->connections[] = $connection->id;
                $resolver = app(GamSoapVersionResolver::class);
                $ns = $resolver->namespaceFor($resolver->resolve());
                app(GamSoapPayloadHydrator::class)->arguments((new \ReflectionClass($ns.'\\'.$service))->newInstanceWithoutConstructor(), $method, $payload, $ns);
                $query = $payload['filterStatement']['query'] ?? '';
                switch ($method) {
                    case 'getCurrentNetwork':
                        return ['effectiveRootAdUnitId' => '1', 'networkCode' => $connection->network_code, 'currencyCode' => 'USD', 'timeZone' => 'UTC'];
                    case 'getSitesByStatement':
                        return ['results' => $this->existingSite && str_contains($query, "'publisher.co.uk'") ? [['id' => '22', 'url' => 'publisher.co.uk', 'approvalStatus' => $this->submitted ? 'UNCHECKED' : 'DRAFT']] : []];
                    case 'createSites':
                        $this->existingSite = true;
                        $this->writes[] = $method;
                        return ['id' => '22', 'url' => $payload['sites'][0]['url'], 'approvalStatus' => 'DRAFT'];
                    case 'performSiteAction':
                        $this->writes[] = $method;
                        $this->submitted = true;

                        return ['numChanges' => 1];
                    case 'getAdUnitSizesByStatement':
                        return [['environmentType' => 'BROWSER', 'size' => ['width' => -1, 'height' => -1]],
                            ['environmentType' => 'BROWSER', 'size' => ['width' => 300, 'height' => 250]],
                            ['environmentType' => 'VIDEO_PLAYER', 'size' => ['width' => 0, 'height' => -1]],
                            ['environmentType' => 'VIDEO_PLAYER', 'size' => ['width' => 640, 'height' => 480]]];
                    case 'getAdUnitsByStatement':
                        $id = $payload['filterStatement']['values'][0]['value']['value'] ?? null;

                        return ['results' => array_values(array_filter($this->units, fn ($u) => $id ? $u['id'] === $id : str_contains($query, "'".$u['name']."'") && str_contains($query, 'parentId = '.$u['parentId'].' ')))];
                    case 'createAdUnits':
                        $unit = $payload['adUnits'][0];
                        if ($this->failVideo && str_ends_with($unit['name'], '-video')) {
                            throw new \RuntimeException('Google video write temporarily failed');
                        }
                        $this->writes[] = $unit['name'];
                        $this->units[] = $unit += ['id' => (string) (count($this->units) + 10), 'status' => 'ACTIVE'];

                        return $unit;
                    default: throw new \LogicException($method);
                }
            }
        };
        $transport->existingSite = $host !== 'publisher.co.uk';
        $this->app->instance(GamSoapTransportInterface::class, $transport);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $dry = app(GamApprovalInventory::class)->prepare($gam, $site->primary_domain, true);
        $this->assertSame('0', $dry['display']['id']);
        $this->assertSame([], $transport->writes);
        $this->post(route('admin.sites.approve', $site), ['gam_connection_id' => $gam->id])->assertSessionHasNoErrors();
        $this->post(route('admin.sites.approve', $site), ['gam_connection_id' => $gam->id])->assertSessionHasNoErrors();
        $this->assertSame(1, SiteGamApproval::count());
        $this->artisan('gam:process-site-approvals')->assertSuccessful();
        $job = SiteGamApproval::findOrFail($site->id);
        $this->assertStringContainsString('video write', $job->error ?? '');
        $this->assertSame(SiteStatus::PendingReview, $site->fresh()->status);
        $this->assertCount(0, $site->placements);
        $this->travel(2)->minutes();
        $transport->failVideo = false;
        $this->artisan('gam:process-site-approvals')->assertSuccessful();
        $job->refresh();
        $this->assertSame('COMPLETE', $job->status, $job->error ?? '');
        $this->assertSame(SiteStatus::Active, $site->refresh()->status);
        $this->assertCount(7, $site->placements);
        $this->assertSame('11', $site->currentGamReportBinding->ad_unit_id);
        $this->assertSame('12', $site->currentGamVideoReportBinding->ad_unit_id);
        $this->assertSame($gam->id, $site->currentGamReportBinding->gam_connection_id);
        $this->assertSame($gam->id, $site->currentGamVideoReportBinding->gam_connection_id);
        $this->assertSame([$gam->id], array_values(array_unique($transport->connections)));
        $expected = ['performSiteAction', 'publisher.co.uk', $host.'-display', $host.'-video'];
        if ($host === 'publisher.co.uk') array_unshift($expected, 'createSites');
        $this->assertSame($expected, $transport->writes);
        $this->assertTrue($transport->units[1]['isFluid'] && $transport->units[1]['isInterstitial']);
        $this->assertSame([300, 1], array_column(array_column($transport->units[1]['adUnitSizes'], 'size'), 'width'));
        $this->assertCount(1, $transport->units[2]['adUnitSizes']);
        $this->assertSame('VIDEO_PLAYER', $transport->units[2]['adUnitSizes'][0]['environmentType']);
        $payload = $site->configVersions()->latest('version')->firstOrFail()->payload;
        $this->assertSame((string) $gam->network_code, (string) $payload['gamNetworkCode']);
        $this->assertStringContainsString($job->inventory['display']['path'], json_encode($payload, JSON_UNESCAPED_SLASHES));
        $tag = data_get($payload, 'directDemand.placements.quick_video_floating.candidates.0.tag.container.attributes.data-hm-vast-url');
        parse_str(parse_url(base64_decode($tag, true), PHP_URL_QUERY), $query);
        $this->assertSame($job->inventory['video']['path'], $query['iu']);
    }

    public function test_registrable_domains_handle_private_and_multi_label_suffixes(): void
    {
        $this->assertSame('shop.github.io', RegistrableDomain::forHost('news.shop.github.io'));
        $this->assertSame('example.com.eg', RegistrableDomain::forHost('ads.example.com.eg'));
    }
}
