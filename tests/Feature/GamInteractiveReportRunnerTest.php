<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Models\GamConnection;
use App\Services\Gam\GamRestConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithGam;
use Tests\Concerns\InteractsWithIdentity;
use Tests\TestCase;

final class GamInteractiveReportRunnerTest extends TestCase
{
    use InteractsWithGam, InteractsWithIdentity, RefreshDatabase;

    private const REPORT = 'networks/12345/reports/777';

    private const OP = 'networks/12345/operations/reports/runs/888';

    private const RESULT = self::REPORT.'/results/999';

    private const RANGE = [
        'startDate' => ['year' => 2026, 'month' => 12, 'day' => 1],
        'endDate' => ['year' => 2026, 'month' => 12, 'day' => 2],
    ];

    private const DEFINITION = [
        'name' => self::REPORT, 'displayName' => 'secret-report-title',
        'reportDefinition' => ['dimensions' => ['AD_UNIT_NAME'], 'metrics' => ['IMPRESSIONS', 'AD_SERVER_CTR'], 'dateRange' => ['fixed' => self::RANGE]],
    ];

    private const OPERATION = ['name' => self::OP, 'metadata' => ['report' => self::REPORT]];

    private const DONE = self::OPERATION + ['done' => true, 'response' => ['reportResult' => self::RESULT]];

    private GamConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->seedIdentity();
        $organization = $this->makeOrganization(OrganizationType::HorusMedia);
        $this->connection = $this->makeGamConnection($organization, $this->makeUser($organization, RoleName::SuperAdmin), [
            'driver' => 'HYBRID', 'network_code' => '12345', 'is_reporting_only' => true, 'is_primary' => false,
        ]);
        $key = 'gam:oauth:'.hash('sha256', $this->connection->id.'|'.$this->connection->credential->rotated_at->timestamp);
        Cache::put($key, Crypt::encryptString('secret-test-token'), now()->addMinutes(30));
    }

    private function check(array $options, int $exit): array
    {
        $status = Artisan::call('gam:interactive-report', $options + [
            'organization' => $this->connection->organization_id,
            'connection' => $this->connection->id,
            'report' => '777',
        ]);
        $output = Artisan::output();
        $this->assertStringNotContainsString('secret-', $output);
        $this->assertSame($exit, $status, $output);

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    private function row(string $count): array
    {
        return [
            'dimensionValues' => [['stringValue' => 'secret-unit']],
            'metricValueGroups' => [['primaryValues' => [['intValue' => $count], ['doubleValue' => 0.031]]]],
        ];
    }

    public function test_preview_tenant_boundaries_and_invalid_argument_guards_are_offline(): void
    {
        Http::fake();
        $this->assertSame('DRY_RUN', $this->check([], 0)['status']);
        $this->assertSame('CONNECTION_UNAVAILABLE', $this->check(['organization' => (string) Str::ulid(), '--run' => true], 1)['reason']);
        $this->assertSame('INVALID_CONNECTION_OR_REPORT', $this->check(['report' => '../reports/777', '--run' => true], 1)['reason']);
        $this->assertSame('INVALID_EXPECTED_RANGE', $this->check(['--expect-range' => '2026-02-31..2026-10-10', '--run' => true], 1)['reason']);
        $this->assertSame('INVALID_EXPECTED_COUNTER', $this->check(['--expect-sum' => ['REVENUE=123'], '--run' => true], 1)['reason']);
        config(['gam.rest.base_url' => 'https://example.test/v1']);
        $this->assertSame('INVALID_REST_ENDPOINT', $this->check(['--run' => true], 1)['reason']);
        Http::assertNothingSent();
    }

    public function test_reporting_only_connection_starts_once_polls_and_compares_all_pages_without_importing(): void
    {
        $root = GamRestConnector::API_ROOT.'/';
        Http::fake([
            $root.self::REPORT => Http::response(self::DEFINITION),
            $root.self::REPORT.':run' => Http::response(self::OPERATION),
            $root.self::OP => Http::sequence()->push([], 429)->push(self::OPERATION)->push(self::DONE),
            $root.self::RESULT.':fetchRows*' => Http::sequence()
                ->push(['rows' => [$this->row('0')], 'nextPageToken' => 'secret-page+/=', 'totalRowCount' => 2, 'dateRanges' => [self::RANGE]])
                ->push(['rows' => [$this->row('120')]]),
        ]);
        $result = $this->check(['--run' => true, '--expect-rows' => '2', '--expect-sum' => ['IMPRESSIONS=120'],
            '--expect-range' => '2026-12-01..2026-12-02'], 0);
        $this->assertSame('MATCH', $result['comparison']);
        $this->assertSame(['IMPRESSIONS' => 120], $result['counter_sums']);
        $this->assertSame(2, $result['pages']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $result['ordered_sha256']);
        Http::assertSentCount(8);
        $this->assertCount(1, Http::recorded(fn ($r) => $r->method() !== 'GET'));
        Http::assertSent(fn ($r) => $r->url() === $root.self::REPORT.':run' && $r->method() === 'POST');
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), 'pageToken=secret-page%2B%2F%3D')
            && $r->hasHeader('Authorization', 'Bearer secret-test-token'));
        $this->assertDatabaseHas('gam_api_operations', ['operation' => 'runReport', 'status' => 'SUCCEEDED']);
        $this->assertDatabaseCount('report_import_jobs', 0);
        $this->assertDatabaseCount('daily_reports', 0);
    }

    public function test_start_failure_is_not_retried_and_does_not_expose_the_google_response(): void
    {
        Http::fakeSequence()->push(self::DEFINITION)->push(['error' => ['message' => 'secret-upstream-body']], 503);
        $result = $this->check(['--run' => true], 1);
        $this->assertSame('REPORT_START_FAILED', $result['reason']);
        Http::assertSentCount(2);
    }

    public function test_digest_is_independent_of_pagination_and_counter_zero_is_valid(): void
    {
        $row = $this->row('0');
        $summary = ['totalRowCount' => 2, 'dateRanges' => [self::RANGE]];
        Http::fakeSequence()
            ->push(self::DEFINITION)->push(self::DONE)->push($summary + ['rows' => [$row, $row]])->push(self::DEFINITION)
            ->push(self::DEFINITION)->push(self::DONE)->push($summary + ['rows' => [$row], 'nextPageToken' => 'more'])
            ->push(['rows' => [$row]])->push(self::DEFINITION);
        $first = $this->check(['--run' => true, '--expect-sum' => ['IMPRESSIONS=0']], 0);
        $second = $this->check(['--run' => true, '--expect-digest' => $first['ordered_sha256']], 0);
        $this->assertSame('MATCH', $second['comparison']);
    }

    public function test_empty_rows_are_not_evidence_of_a_zero_aggregate(): void
    {
        Http::fakeSequence()->push(self::DEFINITION)->push(self::DONE)
            ->push(['totalRowCount' => 0, 'dateRanges' => [self::RANGE]])->push(self::DEFINITION);
        $result = $this->check(['--run' => true, '--expect-rows' => '0', '--expect-sum' => ['IMPRESSIONS=0']], 1);
        $this->assertSame('MISMATCH', $result['comparison']);
        $this->assertSame(['counter_sums.IMPRESSIONS'], $result['differences']);
        $this->assertSame([], $result['counter_sums']);
    }

    public static function invalidResponses(): array
    {
        $page = ['totalRowCount' => 1, 'dateRanges' => [self::RANGE]];
        $zero = ['totalRowCount' => 0, 'dateRanges' => [self::RANGE]];

        return [
            'foreign operation' => [[['name' => 'networks/54321/operations/reports/runs/444']], 'INVALID_OPERATION'],
            'metadata mismatch' => [[['name' => self::OP, 'metadata' => ['report' => 'networks/12345/reports/123']]], 'OPERATION_MISMATCH'],
            'foreign result' => [[self::OPERATION + ['done' => true, 'response' => ['reportResult' => 'networks/12345/reports/555/results/999']]], 'RESULT_MISMATCH'],
            'remote error' => [[self::OPERATION, self::OPERATION + ['done' => true, 'error' => ['message' => 'secret-Google-message']]], 'REPORT_FAILED'],
            'dropped row' => [[self::DONE, $page], 'INCOMPLETE_REPORT'],
            'missing count' => [[self::DONE, ['dateRanges' => [self::RANGE]]], 'MISSING_ROW_COUNT'],
            'invalid value' => [[self::DONE, $page + ['rows' => [['dimensionValues' => [['stringValue' => 'name']], 'metricValueGroups' => [['primaryValues' => [[], ['doubleValue' => 0]]]]]]]], 'MISSING_REPORT_VALUE'],
            'unstable definition' => [[self::DONE, $zero, ['name' => self::REPORT, 'reportDefinition' => ['filters' => [['param' => 'secret-filter']]] + self::DEFINITION['reportDefinition']]], 'REPORT_DEFINITION_CHANGED'],
            'changed count' => [[self::DONE, $page + ['nextPageToken' => 'new'], ['totalRowCount' => 2]], 'INCONSISTENT_PAGE'],
            'bad range' => [[self::DONE, ['totalRowCount' => 0, 'dateRanges' => [['startDate' => self::RANGE['endDate'], 'endDate' => self::RANGE['endDate']]]]], 'REPORT_RANGE_MISMATCH'],
            'token loop' => [[self::DONE, $page + ['nextPageToken' => 'repeat'], ['nextPageToken' => 'repeat']], 'INVALID_PAGINATION'],
            'poll limit' => [array_fill(0, 31, self::OPERATION), 'REPORT_TIMEOUT'],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function test_never_reports_a_match_on_unverified_responses(array $responses, string $reason): void
    {
        $sequence = Http::fakeSequence()->push(self::DEFINITION);
        foreach ($responses as $response) {
            $sequence->push($response);
        }

        $result = $this->check(['--run' => true], 1);
        $this->assertSame(['status' => 'FAILED', 'reason' => $reason], $result);
        Http::assertSentCount(1 + count($responses));
    }
}
