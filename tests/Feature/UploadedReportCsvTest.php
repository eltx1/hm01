<?php

namespace Tests\Feature;

use App\Enums\DemandAccountScope;
use App\Enums\DemandApprovalStatus;
use App\Enums\DemandIntegrationMode;
use App\Enums\FinancialPeriodStatus;
use App\Enums\OrganizationType;
use App\Enums\ReportFinality;
use App\Enums\ReportGranularity;
use App\Enums\ReportImportStatus;
use App\Enums\ReportSourceCode;
use App\Enums\RoleName;
use App\Models\DailyReport;
use App\Models\DemandNetwork;
use App\Models\DemandReportImport;
use App\Models\ReportImportJob;
use App\Models\User;
use App\Services\Demand\DemandAccountService;
use App\Services\Reporting\FinancialPeriodService;
use App\Services\Reporting\ReportImportService;
use App\Services\Reporting\ReportingBridge;
use Carbon\CarbonImmutable;
use Database\Seeders\DemandNetworkSeeder;
use Database\Seeders\ReportingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithIdentity;
use Tests\TestCase;

final class UploadedReportCsvTest extends TestCase
{
    use InteractsWithIdentity, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedIdentity();
        $this->seed([DemandNetworkSeeder::class, ReportingSeeder::class]);
        $this->admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);
    }

    public function test_bad_uploads_never_write_partial_results_or_expose_the_row_contents(): void
    {
        $first = "date,impressions,gross_revenue_minor\n2026-12-01,100,500\n";
        $last = "2026-12-03,100,500\n";
        foreach ([
            [$first."2026-12-02,200\n".$last, 'row 3 has 2 columns. Expected 3'],
            [$first."2026-12-02,200,500,private-value\n".$last, 'row 3 has 4 columns. Expected 3'],
            [$first."2026-12-02,200,\n".$last, 'row 3 needs a valid gross_revenue_minor'],
            [$first."2026-12-02,200,999999999999999999999\n".$last, 'row 3 needs a valid gross_revenue_minor'],
            ["date,revenue,device\n2026-12-01,1,bad\"field\n2026-12-02,2,stray\"quote\n", 'row 2 has a misplaced quote'],
            ["date,revenue\n2026-12-01,9223372036854.775\n", 'row 2 needs a valid revenue'],
            [$first."2026-12-02,200,12.34\n".$last, 'row 3 needs a valid gross_revenue_minor'],
            [$first."2026-12-02,200,100private-value\n".$last, 'row 3 needs a valid gross_revenue_minor'],
            [$first."2026-02-30,200,111\n".$last, 'row 3 needs a valid calendar date'],
            [$first."2026-12-02,200,\"111\n".$last, 'row 3 has an unclosed quoted field'],
            ["date,Revenue, REVENUE \n2026-12-01,4,2\n", 'unique, non-empty'],
            ["date,earnings,revenue_minor\n2026-12-01,4,200\n", 'multiple revenue columns'],
            ["date,revenue,ivt_adjustments_minor,invalid_traffic_adjustments_minor\n2026-12-01,4,2,3\n", 'multiple invalid traffic'],
            ["date,,revenue\n2026-12-01,4,2\n", 'unique, non-empty'],
            ["date,impressions\n2026-12-01,4\n", 'requires a revenue column'],
            ["date,revenue\n\n", 'at least one data row'],
            ["date,revenue\n2026-12-01,1.2private-value\n", 'row 2 needs a valid revenue'],
            ["date,revenue,ivt_adjustments_minor\n2026-12-01,1.2,bad\n", 'row 2 needs an integer'],
        ] as [$input, $error]) {
            try {
                $this->upload($input);
                $this->fail("Expected the CSV reader to reject {$error}.");
            } catch (ValidationException $exception) {
                $message = $exception->errors()['report'][0];
                $this->assertStringContainsString($error, $message);
                $this->assertStringContainsString('No rows imported.', $message);
                $this->assertStringNotContainsString('private-value', $message);
            }
        }
        $this->assertSame(0, DailyReport::withoutGlobalScopes()->count());
        $this->assertSame(0, ReportImportJob::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('report-imports'));
    }

    public function test_bom_quoted_fields_zero_signed_amounts_blank_lines_and_repeat_uploads_are_safe(): void
    {
        $input = "\xEF\xBB\xBF\"Date\",revenue,device,viewability\r\n"
            ."2026-12-01,0,\"First, \"\"quoted\"\"\r\nline\",\r\n\r\n"
            ."2026-12-02,\"\$1,234.56\",desktop,\r\n2026-12-03,-2.50,desktop,";
        $job = $this->upload($input);
        $this->assertSame(ReportImportStatus::Completed, $job->status, (string) $job->error_message);
        $this->assertSame(3, $job->row_count);
        $this->assertSame(123206, $job->normalized_totals['gross_revenue_minor']);
        $this->assertSame($job->id, $this->upload($input)->id);
        $this->assertSame(3, DailyReport::withoutGlobalScopes()->count());
        $this->assertSame(1, $job->files()->count());

        $precision = $this->upload("date,revenue\n2026-12-05,1.005\n2026-12-06,-0.0049999999999999999\n");
        $this->assertSame(101, $precision->normalized_totals['gross_revenue_minor']);

        $metrics = $this->upload("day,impressions\n2026-12-04,200\n", ReportFinality::Estimated);
        $this->assertSame(ReportImportStatus::Completed, $metrics->status);
        $this->assertSame(200, $metrics->normalized_totals['impressions']);
    }

    public function test_admin_csv_shows_conflicts_and_separates_processing_from_financial_review(): void
    {
        $connection = app(ReportingBridge::class)->manualConnection(
            ReportSourceCode::CustomCsv, $this->admin->organization_id, 'CSV route', 'USD', $this->admin,
        );
        $this->actingAs($this->admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $submit = fn (string $csv) => $this->post(route('admin.reporting.import.csv', $connection), [
            'from' => '2026-12-01', 'to' => '2026-12-31', 'granularity' => 'DAILY', 'finality' => 'FINALIZED',
            'report' => UploadedFile::fake()->createWithContent('report.csv', $csv),
        ]);
        $submit("date,revenue\n2026-12-01,1\n2026-12-02,\n")->assertSessionHasErrors('report');
        $this->assertStringContainsString('CSV row 3', session('errors')->first('report'));
        foreach (['earnings', 'ad_server_cpm_and_cpc_revenue'] as $alias) {
            $submit("date,views,{$alias}\n2026-12-01,1,10\n2026-12-01,2,15\n")->assertSessionHasErrors('report');
            $this->assertStringContainsString('did not complete', session('errors')->first('report'));
        }
        $this->assertSame(0, DailyReport::withoutGlobalScopes()->count());
        $submit("date,placement,earnings\n2026-12-01,top,0\n2026-12-01,top,0\n2026-12-01,bottom,2\n")
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($message) => str_contains($message, '2 distinct')
                && str_contains($message, '1 repeated') && str_contains($message, 'Check Finance reconciliation'));
        $this->assertSame(2, DailyReport::withoutGlobalScopes()->count());
        $this->assertEquals(200, DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
        $this->assertDatabaseHas('reconciliation_runs', ['status' => 'WARNING']);
    }

    public function test_demand_admin_rejects_incomplete_and_invalid_dated_rows_before_the_reporting_bridge(): void
    {
        $account = app(DemandAccountService::class)->create([
            'organization_id' => $this->admin->organization_id,
            'demand_network_id' => DemandNetwork::query()->where('code', 'MGID')->firstOrFail()->id,
            'name' => 'CSV validation', 'scope' => DemandAccountScope::HorusMedia,
            'integration_mode' => DemandIntegrationMode::DirectJs, 'approval_status' => DemandApprovalStatus::Approved,
            'is_enabled' => true, 'is_default' => true, 'revenue_share_percent' => 20,
            'fallback_priority' => 10, 'account_identifier' => 'csv-test', 'configuration' => ['currency' => 'USD'],
        ], $this->admin);
        $this->actingAs($this->admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $submit = fn (string $row, string $to = '2026-12-02') => $this->post(route('admin.demand.reports.csv', $account), [
            'from' => '2026-12-01', 'to' => $to,
            'report' => UploadedFile::fake()->createWithContent('report.csv', "date,views,revenue\n2026-12-01,20,1.25\n{$row}\n"),
        ]);
        foreach (['2026-12-02,10', 'not-a-date,10,2.25', '2026-12-02,10,'] as $row) {
            $submit($row)->assertSessionHasErrors('report');
            $this->assertStringContainsString('CSV row 3', session('errors')->first('report'));
        }
        $this->assertSame(0, DemandReportImport::withoutGlobalScopes()->count());
        $this->assertSame(0, ReportImportJob::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('demand-reports'));

        $submit('2026-12-01,20,1.25')->assertSessionHasErrors('report');
        $this->assertStringContainsString('Duplicate CSV records', session('errors')->first('report'));
        $this->assertSame(0, DailyReport::withoutGlobalScopes()->count());
        $this->assertSame(0, DemandReportImport::withoutGlobalScopes()->count());
        $this->assertSame(0, ReportImportJob::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('demand-reports'));

        app(FinancialPeriodService::class)->periodFor('2027-01-01', 'USD')->update(['status' => FinancialPeriodStatus::Closed]);
        $submit('2027-01-01,10,0', '2027-01-01')->assertSessionHasErrors('report');
        $this->assertStringContainsString('period is closed', session('errors')->first('report'));
        $this->assertSame(0, DemandReportImport::withoutGlobalScopes()->count());
        $this->assertSame(0, DailyReport::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('demand-reports'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'demand.report.csv_rejected']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'demand.report.csv_imported']);

        $submit('2026-12-02,10,0')->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($message) => str_contains($message, 'Check Finance reconciliation'));
        $submit('2026-12-02,10,0')->assertSessionHasNoErrors();
        $import = DemandReportImport::withoutGlobalScopes()->sole();
        $this->assertSame(2, $import->row_count);
        $this->assertSame(125, $import->totals['revenue_minor']);
        $this->assertSame(2, DailyReport::withoutGlobalScopes()->count());
    }

    private function upload(string $input, ReportFinality $finality = ReportFinality::Finalized): ReportImportJob
    {
        $connection = app(ReportingBridge::class)->manualConnection(
            ReportSourceCode::CustomCsv, $this->admin->organization_id, 'Upload test', 'USD', $this->admin,
        );

        return app(ReportImportService::class)->importCsv(
            $connection, UploadedFile::fake()->createWithContent('report.csv', $input),
            ReportGranularity::Daily, $finality, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'), $this->admin,
        );
    }
}
