<?php

namespace App\Services\Gam;

use App\Models\GamConnection;
use Illuminate\Support\Facades\Http;
use Throwable;

/** No remote writes, no report runs, no identifiers or upstream error bodies in the result. */
final class GamApiReadiness
{
    public function __construct(private readonly GamOAuthTokenProvider $tokens) {}

    public function inspect(GamConnection $connection, bool $includeApps = false): array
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
                $reason = data_get($response->json(), 'error.details.0.reason');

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
