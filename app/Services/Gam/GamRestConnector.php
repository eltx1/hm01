<?php

namespace App\Services\Gam;

use App\Models\GamConnection;
use App\Services\Gam\Contracts\GamConnectorInterface;
use App\Services\Gam\Data\GamResult;
use App\Services\Gam\Exceptions\GamTransportException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Version-stable Google Ad Manager REST v1 connector.
 *
 * This connector never embeds a dated API version. Unsupported methods remain
 * explicit so the hybrid capability router can select the audited fallback
 * before a request is sent.
 */
final class GamRestConnector implements GamConnectorInterface
{
    public const API_ROOT = 'https://admanager.googleapis.com/v1';

    public static function baseUrl(): string
    {
        $base = rtrim((string) config('gam.rest.base_url', self::API_ROOT), '/');
        if ($base !== self::API_ROOT) throw new GamTransportException('Invalid GAM REST endpoint.', 'REST_ENDPOINT_INVALID');

        return $base;
    }

    public function __construct(
        private readonly GamConnection $gamConnection,
        private readonly GamOAuthTokenProvider $tokens,
        private readonly GamOperationExecutor $executor,
    ) {}

    public function connection(): GamConnection { return $this->gamConnection; }

    public function testConnection(array $options = []): GamResult { return $this->getCurrentNetwork($options); }

    public function getCurrentNetwork(array $options = []): GamResult
    {
        if (! $this->gamConnection->network_code) {
            return GamResult::failure('VALIDATION', 'NETWORK_CODE_REQUIRED', 'Select a GAM network code before testing this connection.');
        }

        return $this->read('getCurrentNetwork', 'networks', 'get', $this->resource('networks', $this->gamConnection->network_code), [], $options);
    }

    public function listAccessibleNetworks(array $options = []): GamResult
    {
        return $this->read('listAccessibleNetworks', 'networks', 'list', '/networks', [], $options);
    }

    public function getNetworkByCode(string $networkCode, array $options = []): GamResult
    {
        return $this->read('getNetworkByCode', 'networks', 'get', $this->resource('networks', $networkCode), [], $options);
    }

    private function converter(): GamV1Payload
    {
        return new GamV1Payload((string) $this->gamConnection->network_code);
    }

    public function createCompany(array $attributes, array $options = []): GamResult
    {
        return $this->write(__FUNCTION__, 'companies', 'create', $this->collection('companies'), $this->converter()->company($attributes, false), $options);
    }

    public function updateCompany(array $attributes, array $options = []): GamResult
    {
        return $this->patchResource(__FUNCTION__, 'companies', $this->converter()->company($attributes, true), $options);
    }

    public function createAdUnit(array $attributes, array $options = []): GamResult
    {
        return $this->write('createAdUnit', 'adUnits', 'create', $this->collection('adUnits'), $attributes, $options);
    }

    public function updateAdUnit(array $attributes, array $options = []): GamResult
    {
        return $this->patchResource('updateAdUnit', 'adUnits', $attributes, $options);
    }

    public function createPlacement(array $attributes, array $options = []): GamResult
    {
        return $this->write('createPlacement', 'placements', 'create', $this->collection('placements'), $attributes, $options);
    }

    public function createCustomTargetingKey(array $attributes, array $options = []): GamResult
    {
        if (isset($attributes['name']) && ! isset($attributes['adTagName'])) $attributes['adTagName'] = $attributes['name'];
        unset($attributes['name']);

        return $this->write('createCustomTargetingKey', 'customTargetingKeys', 'create', $this->collection('customTargetingKeys'), $attributes, $options);
    }

    public function createCustomTargetingValue(array $attributes, array $options = []): GamResult
    {
        $key = $attributes['customTargetingKey'] ?? $attributes['customTargetingKeyId'] ?? null;
        if ($key !== null) $attributes['customTargetingKey'] = $this->relatedResource('customTargetingKeys', (string) $key);
        if (isset($attributes['name']) && ! isset($attributes['adTagName'])) $attributes['adTagName'] = $attributes['name'];
        unset($attributes['customTargetingKeyId'], $attributes['name']);

        return $this->write('createCustomTargetingValue', 'customTargetingValues', 'create', $this->collection('customTargetingValues'), $attributes, $options);
    }

    public function createOrder(array $attributes, array $options = []): GamResult
    {
        $attributes = $this->normalizeOrder($attributes, false);
        return $this->batchWrite('createOrder', 'orders', 'batchCreate', 'batchCreate', 'order', $attributes, $options);
    }

    public function updateOrder(array $attributes, array $options = []): GamResult
    {
        $attributes = $this->normalizeOrder($attributes, true);
        return $this->batchWrite('updateOrder', 'orders', 'batchUpdate', 'batchUpdate', 'order', $attributes, $options, true);
    }

    public function createLineItem(array $attributes, array $options = []): GamResult
    {
        if (! GamV1Payload::supports(__FUNCTION__, $attributes)) return $this->unsupported(__FUNCTION__, 'lineItems.create');

        return $this->write(__FUNCTION__, 'lineItems', 'create', $this->collection('lineItems'), $this->converter()->line($attributes, false), $options);
    }

    public function updateLineItem(array $attributes, array $options = []): GamResult
    {
        if (! GamV1Payload::supports(__FUNCTION__, $attributes)) return $this->unsupported(__FUNCTION__, 'lineItems.patch');

        return $this->patchResource(__FUNCTION__, 'lineItems', $this->converter()->line($attributes, true), $options);
    }

    public function createCreative(array $attributes, array $options = []): GamResult
    {
        if (! GamV1Payload::supports(__FUNCTION__, $attributes)) return $this->unsupported(__FUNCTION__, 'creatives.create');

        return $this->write(__FUNCTION__, 'creatives', 'create', $this->collection('creatives'), $this->converter()->creative($attributes), $options);
    }

    public function associateCreative(array $attributes, array $options = []): GamResult
    {
        if (! GamV1Payload::supports(__FUNCTION__, $attributes)) return $this->unsupported(__FUNCTION__, 'lineItems.creatives.create');
        $line = $this->canonicalName((string) $attributes['lineItemId'], 'lineItems');
        $creative = $this->canonicalName((string) $attributes['creativeId'], 'creatives');

        return $this->write(__FUNCTION__, 'lineItems.creatives', 'create', '/'.$line.'/creatives', ['lineItem' => $line, 'creative' => $creative], $options);
    }

    public function pauseLineItem(array $filterStatement, array $options = []): GamResult
    {
        return $this->lineAction(__FUNCTION__, 'batchPause', $filterStatement, $options);
    }

    public function activateLineItem(array $filterStatement, array $options = []): GamResult
    {
        return $this->lineAction(__FUNCTION__, 'batchActivate', $filterStatement, $options);
    }

    public function resumeLineItem(array $filterStatement, array $options = []): GamResult
    {
        return $this->lineAction(__FUNCTION__, 'batchResume', $filterStatement, $options);
    }

    private function lineAction(string $operation, string $action, array $statement, array $options): GamResult
    {
        $id = GamV1Payload::singleId($statement);
        if ($id === null) return $this->unsupported($operation, $action);

        return $this->write($operation, 'lineItems', $action, $this->collection('lineItems').':'.$action,
            ['names' => [$this->canonicalName($id, 'lineItems')]], $options);
    }

    public function archiveObject(array $attributes, array $options = []): GamResult
    {
        $resource = (string) ($attributes['resource'] ?? '');
        $names = array_values(array_filter(array_map('strval', (array) ($attributes['names'] ?? []))));
        if (! in_array($resource, ['adUnits', 'placements', 'orders'], true) || $names === []) {
            throw new InvalidArgumentException('archiveObject requires a supported resource and one or more canonical resource names.');
        }

        return $this->write('archiveObject', $resource, 'batchArchive', $this->collection($resource).':batchArchive', ['names' => array_map(fn ($id) => $this->canonicalName($id, $resource), $names)], $options);
    }

    // Only this fixed, hidden definition is available for admin-initiated comparison.
    // No caller-supplied filters, recipients, schedules, names or write destinations.
    public static function comparisonRequest(GamConnection $connection): array
    {
        return ['httpMethod' => 'POST', 'path' => '/networks/'.$connection->network_code.'/reports', 'query' => [],
            'body' => ['visibility' => 'HIDDEN', 'displayName' => 'Horus AdX daily comparison',
                'reportDefinition' => [
                    'reportType' => 'HISTORICAL', 'dateRange' => ['relative' => 'YESTERDAY'],
                    'timeZoneSource' => 'PUBLISHER', 'currencyCode' => 'USD',
                    'dimensions' => ['AD_UNIT_ID', 'SITE'],
                    'metrics' => ['AD_EXCHANGE_TOTAL_REQUESTS', 'AD_EXCHANGE_RESPONSES_SERVED',
                        'AD_EXCHANGE_IMPRESSIONS', 'AD_EXCHANGE_CLICKS', 'AD_EXCHANGE_REVENUE',
                        'AD_EXCHANGE_ACTIVE_VIEW_VIEWABLE_IMPRESSIONS', 'AD_EXCHANGE_ACTIVE_VIEW_MEASURABLE_IMPRESSIONS'],
                ]]];
    }

    public function comparisonReport(bool $execute = false): GamResult
    {
        $c = $this->gamConnection;
        $request = self::comparisonRequest($c);
        if (! $c->is_enabled || $c->trashed() || ! in_array($c->driver, ['HYBRID', 'REST'], true)
            || ! preg_match('/^[1-9][0-9]*$/D', (string) $c->network_code)) {
            return GamResult::failure('VALIDATION', 'INVALID_CONNECTION', 'Invalid connection.');
        }
        $key = hash('sha256', 'comparison|'.$c->id.'|'.json_encode($request, JSON_THROW_ON_ERROR));
        return $this->executor->execute($c, 'reporting.createComparison', 'REST:reports', 'create', $request,
            fn () => $this->send('POST', $request['path'], $request['body'], []),
            ['write' => true, 'dry_run' => ! $execute, 'max_attempts' => 1, 'idempotency_key' => $key]);
    }

    public function runReport(array $reportQuery, array $options = []): GamResult
    {
        $name = (string) ($reportQuery['name'] ?? '');
        if ($name === '') {
            // v1 reports.create accepts a Report wrapper, not a bare ReportDefinition.
            $report = isset($reportQuery['reportDefinition']) ? $reportQuery : ['reportDefinition' => $reportQuery];
            $createOptions = $options;
            if (isset($options['idempotency_key'])) $createOptions['idempotency_key'] = hash('sha256', 'report-create|'.$options['idempotency_key']);
            $create = $this->write('createReport', 'reports', 'create', $this->collection('reports'), $report, $createOptions);
            if (! $create->success || $create->dryRun) return $create;
            $name = (string) data_get($create->data, 'name', '');
            if ($name === '') return GamResult::failure('UPSTREAM', 'REPORT_NAME_MISSING', 'GAM created a report without returning its resource name.', $create->operationId);
        }

        $options['write'] = false;
        $options['max_attempts'] = 1;
        return $this->request('runReport', 'reports', 'run', 'POST', '/'.$this->canonicalName($name, 'reports').':run', [], [], $options);
    }

    public function getObjectByRemoteId(string $service, string $remoteId, array $options = []): GamResult
    {
        $resource = $this->resourceForService($service);
        if ($resource === null) return $this->unsupported('getObjectByRemoteId', $service.'.get');

        return $this->read('getObjectByRemoteId', $resource, 'get', $this->resource($resource, $remoteId), [], $options);
    }

    private function patchResource(string $operation, string $resource, array $attributes, array $options): GamResult
    {
        $name = $this->canonicalName((string) ($attributes['name'] ?? $attributes['id'] ?? ''), $resource);
        $attributes['name'] = $name;
        unset($attributes['id']);
        $query = [];
        if ($mask = $options['update_mask'] ?? $this->updateMask($attributes)) $query['updateMask'] = $mask;

        return $this->request($operation, $resource, 'patch', 'PATCH', '/'.$name, $attributes, $query, array_merge($options, ['write' => true]));
    }

    private function batchWrite(string $operation, string $resource, string $method, string $action, string $itemKey, array $attributes, array $options, bool $update = false): GamResult
    {
        $request = [$itemKey => $attributes];
        if ($update) {
            $request['updateMask'] = $options['update_mask'] ?? $this->updateMask($attributes);
        } else {
            // GAM follows the Google AIP batch envelope: each create request
            // repeats the same parent used by the outer batch endpoint.
            $request['parent'] = 'networks/'.$this->networkCode();
        }

        return $this->write($operation, $resource, $method, $this->collection($resource).':'.$action, ['requests' => [$request]], $options);
    }

    private function read(string $operation, string $service, string $method, string $path, array $query, array $options): GamResult
    {
        return $this->request($operation, $service, $method, 'GET', $path, [], $query, array_merge($options, ['write' => false, 'dry_run' => false]));
    }

    private function write(string $operation, string $service, string $method, string $path, array $payload, array $options): GamResult
    {
        return $this->request($operation, $service, $method, 'POST', $path, $payload, [], array_merge($options, ['write' => true]));
    }

    private function request(string $operation, string $service, string $method, string $verb, string $path, array $payload, array $query, array $options): GamResult
    {
        if ($this->gamConnection->is_reporting_only && $verb !== 'GET' && ! ($service === 'reports' && $method === 'run')) {
            return GamResult::failure('PERMISSION', 'REPORTING_ONLY_ACCOUNT', 'This account is connected for website reports only.');
        }
        $auditPayload = ['httpMethod' => $verb, 'path' => $path, 'query' => $query, 'body' => $payload];
        return $this->executor->execute(
            $this->gamConnection,
            $operation,
            'REST:'.$service,
            $method,
            $auditPayload,
            fn () => $this->send($verb, $path, $payload, $query),
            $options,
        );
    }

    private function send(string $verb, string $path, array $payload, array $query): array
    {
        $url = self::baseUrl().'/'.ltrim($path, '/');
        try {
            $request = Http::withToken($this->tokens->accessToken($this->gamConnection))
                ->withoutRedirecting()->acceptJson()->asJson()->timeout((int) config('gam.rest.timeout', 30));
            $response = match ($verb) {
                'GET' => $request->get($url, $query),
                'PATCH' => $request->patch($url.($query ? '?'.http_build_query($query) : ''), $payload),
                'POST' => $request->send('POST', $url, ['json' => $payload === [] ? (object) [] : $payload]),
            };
        } catch (Throwable $exception) {
            throw new GamTransportException('GAM REST network request failed.', 'REST_NETWORK_ERROR', true, $verb === 'GET', previous: $exception);
        }

        return $this->decode($response, $verb);
    }

    private function decode(Response $response, string $verb): array
    {
        $payload = $response->json();
        if (! $response->successful()) {
            $status = $response->status();
            $code = (string) data_get($payload, 'error.status', 'HTTP_'.$status);
            $message = (string) data_get($payload, 'error.message', 'Google Ad Manager REST request failed.');
            $retryable = $status === 429 || $status >= 500;
            throw new GamTransportException($message, $code, $retryable, $verb === 'GET' || $status === 429, $response->header('x-request-id'));
        }

        if (! is_array($payload)) return [];

        $name = data_get($payload, 'name');
        if (! is_string($name) || $name === '') {
            foreach (['orders', 'adUnits', 'placements', 'customTargetingKeys', 'customTargetingValues'] as $collection) {
                $candidate = data_get($payload, $collection.'.0.name');
                if (is_string($candidate) && $candidate !== '') { $name = $candidate; break; }
            }
        }
        if (is_string($name) && $name !== '') {
            $id = basename($name);
            // The same creative may be attached to many line items. The pair is the primary key.
            if (preg_match('~^networks/[0-9]+/lineItems/([0-9]+)/creatives/([0-9]+)$~D', $name, $parts)) {
                $payload['lineItemId'] = $parts[1];
                $payload['creativeId'] = $parts[2];
                $id = $parts[1].':'.$parts[2];
            }
            $payload['id'] ??= $id;
            $payload['resourceName'] ??= $name;
            $payload['rval'] ??= [['id' => $id, 'name' => $name]];
        }

        return $payload;
    }

    private function unsupported(string $operation, string $capability): GamResult
    {
        return GamResult::failure('CONFIGURATION', 'REST_CAPABILITY_UNAVAILABLE', "Unsupported Horus REST v1 request shape for {$capability}; {$operation} was not sent.");
    }

    private function collection(string $resource): string { return '/networks/'.$this->networkCode().'/'.$resource; }
    private function resource(string $resource, string $id): string { return '/'.$this->canonicalName($id, $resource); }
    private function canonicalName(string $value, string $resource): string
    {
        return $this->converter()->resource($resource, $value);
    }
    private function networkCode(): string
    {
        $code = trim((string) $this->gamConnection->network_code);
        if (! ctype_digit($code)) throw new InvalidArgumentException('A GAM network code is required for this REST operation.');
        return $code;
    }
    private function updateMask(array $attributes): string
    {
        return collect(array_keys($attributes))->reject(fn ($key) => in_array($key, ['name', 'id'], true))->implode(',');
    }
    private function normalizeOrder(array $attributes, bool $update): array
    {
        $canonical = str_starts_with((string) ($attributes['name'] ?? ''), 'networks/');
        $displayName = $attributes['displayName'] ?? ($canonical ? null : ($attributes['name'] ?? null));
        $remoteName = $attributes['id'] ?? ($update && str_starts_with((string) ($attributes['name'] ?? ''), 'networks/') ? $attributes['name'] : null);
        $advertiser = $attributes['advertiser'] ?? $attributes['advertiserId'] ?? ($update ? null : data_get($this->gamConnection->configuration, 'advertiser_company_id'));
        $trafficker = $attributes['trafficker'] ?? $attributes['traffickerId'] ?? ($update ? null : data_get($this->gamConnection->configuration, 'trafficker_user_id'));
        unset($attributes['id'], $attributes['advertiserId'], $attributes['traffickerId'], $attributes['status']);
        if ($displayName !== null) $attributes['displayName'] = $displayName;
        if ($advertiser !== null) $attributes['advertiser'] = $this->relatedResource('companies', (string) $advertiser);
        if ($trafficker !== null) $attributes['trafficker'] = $this->relatedResource('users', (string) $trafficker);
        if ($update) $attributes['name'] = $this->canonicalName((string) $remoteName, 'orders');
        else unset($attributes['name']);

        return $attributes;
    }
    private function relatedResource(string $resource, string $value): string
    {
        return $this->canonicalName($value, $resource);
    }
    private function resourceForService(string $service): ?string
    {
        return match (strtolower(str_replace('Service', '', $service))) {
            'network', 'networks' => 'networks', 'inventory', 'adunit', 'adunits' => 'adUnits',
            'placement', 'placements' => 'placements', 'company', 'companies' => 'companies',
            'order', 'orders' => 'orders', 'lineitem', 'lineitems' => 'lineItems',
            'customtargeting', 'customtargetingkey', 'customtargetingkeys' => 'customTargetingKeys',
            'customtargetingvalue', 'customtargetingvalues' => 'customTargetingValues',
            'report', 'reports' => 'reports', 'creative', 'creatives' => 'creatives', 'applications' => 'applications', default => null,
        };
    }
}
