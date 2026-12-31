<?php

namespace Tests\Feature;

use App\Enums\DemandAccountScope;
use App\Enums\DemandApprovalStatus;
use App\Enums\DemandIntegrationMode;
use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Models\DailyReport;
use App\Models\DemandAccount;
use App\Models\DemandNetwork;
use App\Models\DemandReportImport;
use App\Models\DemandSite;
use App\Models\User;
use App\Services\Demand\DemandAccountService;
use App\Services\Demand\DemandReportService;
use Carbon\CarbonImmutable;
use Database\Seeders\DemandNetworkSeeder;
use Database\Seeders\InventoryDeliverySeeder;
use Database\Seeders\ReportingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

final class DemandReportSummaryTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private User $admin;
    private DemandReportService $reports;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedIdentity();
        $this->seed([InventoryDeliverySeeder::class, DemandNetworkSeeder::class, ReportingSeeder::class]);
        $this->admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);
        $this->reports = app(DemandReportService::class);
    }

    public function test_corrections_and_reformatted_replays_count_once_and_preserve_other_facts_and_history(): void
    {
        $account = $this->account('first');
        $this->upload($account, "2026-12-01,a.example,top,10,1,100\n2026-12-01,b.example,top,20,2,200\n"
            ."2026-12-01,a.example,bottom,30,3,300\n2026-12-02,a.example,top,40,4,400\n");
        $this->upload($account, "2026-12-01,a.example,top,15,5,150\n");
        $this->upload($account, "2026-12-01,a.example,top,15,5,150\r\n");
        $other = $this->account('second');
        $this->upload($other, "2026-12-01,a.example,top,90,9,900\n");

        $summary = $this->reports->summary($account);
        $this->assertSame(3, $summary['imports']);
        $this->assertSame(105, $summary['impressions']);
        $this->assertSame(14, $summary['clicks']);
        $this->assertSame(1050, $summary['revenue_minor']);
        $this->assertSame(['USD' => 1050], $summary['revenue_minor_by_currency']);
        $this->assertSame(900, $this->reports->summary($other)['revenue_minor']);
        $this->assertSame(5, DailyReport::withoutGlobalScopes()->count());
        $this->assertSame(4, DemandReportImport::withoutGlobalScopes()->count());
        $this->assertCount(4, Storage::disk('local')->allFiles('demand-reports'));
    }

    public function test_an_account_currency_change_cannot_add_amounts_in_different_units(): void
    {
        $account = $this->account('currency');
        $this->upload($account, "2026-12-01,a.example,top,10,1,100\n");
        $account->update(['configuration' => ['currency' => 'EGP']]);
        $this->upload($account, "2026-12-02,a.example,top,20,2,200\n");

        $summary = $this->reports->summary($account);
        $this->assertNull($summary['revenue_minor']);
        $this->assertSame(100, $summary['revenue_minor_by_currency']['USD']);
        $this->assertSame(200, $summary['revenue_minor_by_currency']['EGP']);
        $this->assertSame(30, $summary['impressions']);
    }

    public function test_identical_files_for_two_site_mappings_do_not_reuse_the_other_sites_upload(): void
    {
        $account = $this->account('mapped');
        $user = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($user);
        $mapping = fn () => app(DemandAccountService::class)->assignSite(
            $account, $this->makeSiteFor($publisher, $user), [], $this->admin,
        );
        $first = $mapping();
        $second = $mapping();
        $row = "2026-12-01,,top,10,1,100\n";
        $this->upload($account, $row, $first);
        $this->upload($account, $row, $second);
        $this->upload($account, $row, $second);

        $this->assertSame(2, $this->reports->summary($account)['imports']);
        $this->assertSame(200, $this->reports->summary($account)['revenue_minor']);
        $this->assertSame(2, DailyReport::withoutGlobalScopes()->count());
        $this->expectException(ValidationException::class);
        $this->upload($this->account('unrelated'), $row, $first);
    }

    private function account(string $name): DemandAccount
    {
        return app(DemandAccountService::class)->create([
            'organization_id' => $this->admin->organization_id,
            'demand_network_id' => DemandNetwork::query()->where('code', 'MGID')->firstOrFail()->id,
            'name' => $name, 'scope' => DemandAccountScope::HorusMedia,
            'integration_mode' => DemandIntegrationMode::DirectJs, 'approval_status' => DemandApprovalStatus::Approved,
            'is_enabled' => true, 'is_default' => false, 'revenue_share_percent' => 20,
            'fallback_priority' => 10, 'account_identifier' => $name, 'configuration' => ['currency' => 'USD'],
        ], $this->admin);
    }

    private function upload(DemandAccount $account, string $rows, ?DemandSite $site = null): void
    {
        $this->reports->importCsv(
            $account,
            UploadedFile::fake()->createWithContent('report.csv', "date,site,placement,impressions,clicks,revenue_minor\n".$rows),
            CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-02'), $this->admin, $site,
        );
    }
}
