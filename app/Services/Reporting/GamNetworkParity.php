<?php

namespace App\Services\Reporting;

use App\Models\GamConnection;
use App\Models\SiteGamReportBinding;
use App\Models\SiteGamVideoReportBinding;
use App\Services\Gam\GamInteractiveReportException as Invalid;
use App\Services\Gam\GamInteractiveReportRunner;
use App\Services\Gam\GamOAuthTokenProvider;
use App\Services\Gam\GamOperationExecutor;
use App\Services\Gam\GamRestConnector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Throwable;

/** Isolated observation. No sync checkpoints, financial imports or balance writes. */
final class GamNetworkParity
{
    public function __construct(
        private GamAdUnitReportClient $soap,
        private GamInteractiveReportRunner $runner,
        private GamOAuthTokenProvider $tokens,
        private GamOperationExecutor $executor,
    ) {}

    public function run(GamConnection $c, bool $execute = false): array
    {
        if (! $execute) return ['status' => 'DRY_RUN'];
        if (! $c->is_enabled || $c->trashed() || ! in_array($c->driver, ['HYBRID', 'REST'], true)
            || ! preg_match('/^[1-9]\d*$/D', (string) $c->network_code)) return ['status' => 'INVALID_CONNECTION'];
        $key = 'gam-parity:'.$c->id.':'.$c->network_code;
        $lock = Cache::lock($key, 600);
        if (! $lock->get()) return ['status' => 'IN_PROGRESS'];
        $step = 'NETWORK';
        try {
            $network = $this->soap->call($c, 'NetworkService', 'getCurrentNetwork');
            if (($network['networkCode'] ?? null) !== (string) $c->network_code
                || ! preg_match('/^[A-Z]{3}$/D', $network['currencyCode'] ?? '') || empty($network['timeZone'])) {
                throw new Invalid('NETWORK_IDENTITY');
            }
            $zone = $network['timeZone'];
            $date = CarbonImmutable::now($zone)->subDay();
            $day = $date->toDateString();
            $key .= ':'.$day;
            $jobs = Cache::get($key);
            if (! $jobs) {
                $step = 'REST_CREATE';
                $api = new GamRestConnector($c, $this->tokens, $this->executor);
                $report = $api->comparisonReport(true);
                if (! $report->success || $report->dryRun) return $this->failure($step, $report->errorCode);
                $name = $report->data['name'] ?? '';
                if (! preg_match("~^networks/{$c->network_code}/reports/[1-9][0-9]*$~D", $name)) throw new Invalid('REPORT_NAME');
                $step = 'REST_RUN';
                $operation = $api->runReport(['name' => $name], ['dry_run' => false]);
                if (! $operation->success || $operation->dryRun) return $this->failure($step, $operation->errorCode);
                $step = 'SOAP_RUN';
                $d = ['year' => $date->year, 'month' => $date->month, 'day' => $date->day];
                $job = $this->soap->call($c, 'ReportService', 'runReportJob', ['reportJob' => ['reportQuery' => [
                    'dimensions' => ['DATE', 'AD_UNIT_ID', 'SITE_NAME'], 'adUnitView' => 'FLAT',
                    'columns' => array_keys(SiteGamReportMetrics::COLUMNS), 'reportCurrency' => 'USD',
                    'dateRangeType' => 'CUSTOM_DATE', 'timeZoneType' => 'PUBLISHER', 'startDate' => $d, 'endDate' => $d,
                ]]]);
                $id = (string) ($job['id'] ?? '');
                if (! ctype_digit($id)) throw new Invalid('SOAP_ID');
                $jobs = ['name' => $name, 'operation' => $operation->data, 'id' => $id,
                    'confirmed' => (new GamReportMoneyParser)->confirmedCurrency($job, 'USD'), 'zone' => $zone];
                Cache::put($key, $jobs, 1200);
            }
            if ($zone !== $jobs['zone']) throw new Invalid('ZONE_CHANGED');
            $step = 'REST_RESULTS';
            $rest = new GamParityRows;
            $this->runner->compareRows($c, $jobs['name'], $jobs['operation'], $day, $rest->captureRest(...));
            $step = 'SOAP_RESULTS';
            for ($i = 0; $i < 5; $i++) {
                $status = $this->soap->call($c, 'ReportService', 'getReportJobStatus', ['reportJobId' => $jobs['id']])['value'] ?? '';
                if ($status === 'COMPLETED') break;
                if ($status === 'FAILED') throw new Invalid('SOAP_FAILED');
                Sleep::for(1)->seconds();
            }
            if ($status !== 'COMPLETED') return ['status' => 'SOAP_PENDING'];
            $soap = new GamParityRows;
            $soap->soap($this->soap->download($c, $jobs['id']), $day, $network['currencyCode'], $jobs['confirmed']);
            $step = 'BINDINGS';
            $rows = [];
            foreach (['Main' => SiteGamReportBinding::class, 'Video' => SiteGamVideoReportBinding::class] as $kind => $class) {
                $bindings = $class::withoutGlobalScopes()->where('gam_connection_id', $c->id)
                    ->whereDate('starts_on', '<=', $day)->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))
                    ->when($kind === 'Video', fn ($q) => $q->whereNull('cancelled_at'))
                    ->with(['connection' => fn ($q) => $q->withoutGlobalScopes(), 'site' => fn ($q) => $q->withoutGlobalScopes()])->get();
                foreach ($bindings as $binding) {
                    $source = $binding->connection;
                    if ($source && ! $source->is_enabled) continue;
                    $scope = data_get($source?->configuration, 'site_report_scope');
                    $identity = ['source' => $kind, 'site' => $binding->site?->primary_domain ?? $binding->site_id, 'unit' => $binding->ad_unit_id];
                    if (! is_array($scope) || ($scope['effective_from'] ?? '9999') > $day || $source->timezone !== $zone
                        || $source->currency !== 'USD' || $binding->network_code !== (string) $c->network_code) {
                        $rows[] = $identity + ['status' => 'UNVERIFIED SCOPE', 'details' => ''];
                        continue;
                    }
                    try {
                        app(SiteGamReportScope::class)->assertCurrent($binding, $scope);
                    } catch (\RuntimeException) {
                        $rows[] = $identity + ['status' => 'CHANGED SCOPE', 'details' => ''];
                        continue;
                    }
                    $host = $scope['hostname'];
                    $windows = GamSiteHostnames::exactOnlyWindows($binding, $host, $day, $day);
                    $rows[] = $identity + $soap->compare($rest, $binding->ad_unit_id, $host, $day, $windows);
                }
            }
            $matched = count(array_filter($rows, fn ($row) => $row['status'] === 'MATCH'));
            $checks = ['SOAP' => $soap->diagnostics(), 'REST' => $rest->diagnostics()];
            $complete = $matched && $matched === count($rows) && ! $checks['SOAP']['issues'] && ! $checks['REST']['issues'];
            return ['status' => $complete ? 'ALL ROWS MATCH' : 'REVIEW', 'matched' => $matched, 'checks' => $checks,
                'day' => $day, 'zone' => $zone, 'rows' => $rows];
        } catch (Invalid $e) {
            return $this->failure($step, $e->getMessage());
        } catch (Throwable) {
            return ['status' => $step.'_FAILED'];
        } finally {
            $lock->release();
        }
    }

    private function failure(string $step, ?string $code): array
    {
        return ['status' => $step.' · '.(preg_match('/^[A-Z0-9_]{1,64}$/D', $code ?? '') ? $code : 'FAILED')];
    }
}
