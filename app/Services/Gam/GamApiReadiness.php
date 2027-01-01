<?php

namespace App\Services\Gam;

use App\Models\GamConnection;
use Illuminate\Support\Facades\Http;
use Throwable;

/** No remote writes, no report runs, project hint only for the authorized setup screen. Never return provider messages or URLs. */
final class GamApiReadiness
{
    public function __construct(private readonly GamOAuthTokenProvider $tokens) {}

    public function inspect(GamConnection $connection, bool $includeApps = false, bool $includeSetup = false): array
    {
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
                $detail = collect((array) $response->json('error.details', []))
                    ->first(fn ($item) => is_array($item) && is_string($item['reason'] ?? null)) ?? [];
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

                return ['rest' => match (true) {
                    $reason === 'SERVICE_DISABLED' => 'SERVICE_DISABLED',
                    $reason === 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' => 'SCOPE_REQUIRED',
                    $response->status() === 401 => 'AUTHENTICATION',
                    $response->status() === 403 => 'PERMISSION_DENIED',
                    $response->status() === 429 => 'RATE_LIMITED',
                    default => 'UNAVAILABLE',
                }];
            }
            if ($response->json('name') !== $network || (string) $response->json('networkCode') !== $code) {
                return ['rest' => 'NETWORK_MISMATCH'];
            }
            $summary = ['rest' => 'READY'];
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
}
