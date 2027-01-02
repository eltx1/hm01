<?php

namespace App\Services\Gam;

use App\Models\GamConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** No remote writes, no report runs, project hint only for the authorized setup screen. Never return provider messages or URLs. */
final class GamApiReadiness
{
    public function __construct(private readonly GamOAuthTokenProvider $tokens) {}

    public function inspect(
        GamConnection $connection,
        bool $includeApps = false,
        bool $includeSetup = false,
        bool $includeReports = false,
    ): array {
        $code = (string) $connection->network_code;
        if (! $connection->is_enabled || ! ctype_digit($code)) {
            return ['rest' => 'INACTIVE'];
        }
        $network = 'networks/'.$code;
        $summary = ['rest' => 'UNAVAILABLE'];
        try {
            $root = GamRestConnector::baseUrl().'/'.$network;
            $client = Http::withToken($this->tokens->accessToken($connection))
                ->withoutRedirecting()->acceptJson()->connectTimeout(4)->timeout(10);
            $response = $client->get($root);
            if (! $response->successful()) {
                $detail = $this->errorDetail($response);
                $reason = $detail['reason'] ?? null;
                // A provider-supplied activation URL may point anywhere. Only use
                // the typed numeric consumer returned for this specific service.
                if ($includeSetup && $response->status() === 403 && $reason === 'SERVICE_DISABLED'
                    && ($detail['@type'] ?? null) === 'type.googleapis.com/google.rpc.ErrorInfo'
                    && ($detail['domain'] ?? null) === 'googleapis.com'
                    && data_get($detail, 'metadata.service') === 'admanager.googleapis.com'
                    && is_string($consumer = data_get($detail, 'metadata.consumer'))
                    && preg_match('~^projects/([1-9][0-9]{0,18})$~D', $consumer, $match)) {
                    return ['rest' => 'SERVICE_DISABLED', 'project' => $match[1]];
                }

                return ['rest' => $this->failureStatus($response, $detail)];
            }
            if ($response->json('name') !== $network || (string) $response->json('networkCode') !== $code) {
                return ['rest' => 'NETWORK_MISMATCH'];
            }
            $summary = ['rest' => 'READY'];
            if ($includeReports) {
                $summary['reports'] = $this->reportAccess($client, $root, $code);
            }
            if (! $includeApps || $connection->is_reporting_only) {
                return $summary;
            }
            $summary['apps'] = 'UNKNOWN';
            $page = null;
            $active = $unlinked = $pending = 0;
            for ($i = 0; $i < 3; $i++) {
                $response = $client->get($root.'/applications', array_filter(['pageSize' => 100, 'pageToken' => $page]));
                if (! $response->successful() || ! is_array($response->json()) || ! is_array($response->json('applications', []))) {
                    return $summary;
                }
                foreach ($response->json('applications', []) as $app) {
                    if (! str_starts_with($app['name'] ?? '', $network.'/applications/')) {
                        return $summary;
                    }
                    if ($app['archived'] ?? false) {
                        continue;
                    }
                    $active++;
                    if (empty($app['appStoreId']) || empty($app['appStores'])) {
                        $unlinked++;
                    }
                    if (($app['approvalStatus'] ?? '') !== 'APPROVED') {
                        $pending++;
                    }
                }
                $page = $response->json('nextPageToken');
                if (! $page) {
                    $summary['apps'] = compact('active', 'unlinked', 'pending');

                    return $summary;
                }
            }
        } catch (Throwable) {
            // A failed secondary probe must not turn unknown app status into zero.
        }

        return $summary;
    }

    /** Check reports.list once. A readable catalog does not establish report execution or import success. */
    private function reportAccess(PendingRequest $client, string $root, string $code): array
    {
        try {
            // Request one resource name for scope validation. Never persist report names, IDs or tokens.
            $response = $client->get($root.'/reports', [
                'pageSize' => 1, 'fields' => 'reports.name,nextPageToken,totalSize',
            ]);
            if (! $response->successful()) {
                return ['status' => $this->failureStatus($response, $this->errorDetail($response))];
            }

            // Protobuf JSON may omit empty arrays and default-valued scalars, including totalSize.
            $body = $response->object();
            $invalid = ['status' => 'INVALID_RESPONSE'];
            if (! is_object($body) || property_exists($body, 'error')
                || (property_exists($body, 'reports') && (! is_array($body->reports) || count($body->reports) > 1))
                || (property_exists($body, 'nextPageToken') && ! is_string($body->nextPageToken))
                || (property_exists($body, 'totalSize') && (! is_int($body->totalSize) || $body->totalSize < 0))) {
                return $invalid;
            }
            $total = $body->totalSize ?? null;
            $more = ($body->nextPageToken ?? '') !== '';
            if (empty($body->reports)) {
                if ($more || $total > 0 || array_diff(array_keys((array) $body), ['reports', 'nextPageToken', 'totalSize'])) {
                    return $invalid;
                }

                return ['status' => 'EMPTY', 'count' => 0];
            }
            $name = $body->reports[0]->name ?? null;
            if (! is_string($name) || ! preg_match('~^networks/([0-9]+)/reports/[1-9][0-9]*$~D', $name, $match)) {
                return $invalid;
            }
            if ($match[1] !== $code) {
                return ['status' => 'NETWORK_MISMATCH'];
            }
            if ($total === 0 || ($total !== null && ($total > 1) !== $more)) {
                return $invalid;
            }

            return $total === null ? ['status' => 'ACCESSIBLE'] : ['status' => 'ACCESSIBLE', 'count' => $total];
        } catch (Throwable) {
            // A timeout here must not hide network readiness or block the independent app check.
            return ['status' => 'UNAVAILABLE'];
        }
    }

    private function errorDetail(Response $response): array
    {
        return collect((array) $response->json('error.details', []))
            ->first(fn ($item) => is_array($item) && is_string($item['reason'] ?? null)) ?? [];
    }

    private function failureStatus(Response $response, array $detail): string
    {
        return match (true) {
            ($detail['reason'] ?? null) === 'SERVICE_DISABLED' => 'SERVICE_DISABLED',
            ($detail['reason'] ?? null) === 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' => 'SCOPE_REQUIRED',
            $response->status() === 401 => 'AUTHENTICATION',
            $response->status() === 403 => 'PERMISSION_DENIED',
            $response->status() === 429 => 'RATE_LIMITED',
            default => 'UNAVAILABLE',
        };
    }
}
