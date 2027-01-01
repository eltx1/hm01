<?php

namespace App\Services\Gam;

use App\Services\Gam\Exceptions\GamTransportException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Read-only network discovery before the reporting connection has an ID or network code. */
final class GamReportingNetworkDiscovery
{
    private const ENDPOINT = GamRestConnector::API_ROOT.'/networks';

    private const PAGE_SIZE = 1000;

    public function listNetworks(#[\SensitiveParameter] string $accessToken, callable $legacyRead): array
    {
        $query = ['pageSize' => self::PAGE_SIZE];
        $networks = [];
        $seen = [];
        $deadline = microtime(true) + 15;

        // A single result is selected automatically. Never return a partial listing on failure.
        for ($page = 0; $page < 50; $page++) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }

            $response = Http::acceptJson()->withToken($accessToken)->withoutRedirecting()
                ->connectTimeout(min(5, $remaining))->timeout($remaining)->get(self::ENDPOINT, $query);
            if (! $response->successful()) {
                if ($page === 0 && $this->unavailable($response)) {
                    return $legacyRead();
                }

                throw new GamTransportException('Google could not list networks.', 'NETWORK_DISCOVERY_FAILED');
            }

            $payload = $response->object();
            if (! is_object($payload) || property_exists($payload, 'error')
                || (property_exists($payload, 'networks') && ! is_array($payload->networks))
                || (property_exists($payload, 'nextPageToken') && ! is_string($payload->nextPageToken))) {
                throw new GamTransportException('Invalid Google network list.', 'INVALID_NETWORK_LIST');
            }
            foreach ($payload->networks ?? [] as $network) {
                $code = $network->networkCode ?? null;
                if (! is_string($code) || ! preg_match('/^[0-9]{1,64}$/D', $code)
                    || (property_exists($network, 'name') && $network->name !== 'networks/'.$code)) {
                    throw new GamTransportException('Invalid Google network code.', 'INVALID_NETWORK_CODE');
                }
                $row = ['networkCode' => $code];
                foreach (['displayName' => 255, 'timeZone' => 255, 'currencyCode' => 3] as $field => $limit) {
                    if (! isset($network->$field)) {
                        continue;
                    }
                    if (! is_string($network->$field) || mb_strlen($network->$field) > $limit) {
                        throw new GamTransportException('Invalid Google network metadata.', 'INVALID_NETWORK_LIST');
                    }
                    $row[$field] = $network->$field;
                }
                if (isset($networks[$code]) && $networks[$code] !== $row) {
                    throw new GamTransportException('Conflicting Google network metadata.', 'INVALID_NETWORK_LIST');
                }
                $networks[$code] = $row;
            }

            $next = $payload->nextPageToken ?? '';
            if ($next === '') {
                return array_values($networks);
            }
            if (isset($seen[$next]) || strlen($next) > 8192) {
                break;
            }
            $seen[$next] = true;
            $query['pageToken'] = $next;
        }

        throw new GamTransportException('Incomplete Google network listing.', 'INCOMPLETE_NETWORK_LIST');
    }

    private function unavailable(Response $response): bool
    {
        $status = $response->json('error.status');
        if (($response->status() === 501 && $status === 'UNIMPLEMENTED')
            || ($response->status() === 503 && $status === 'UNAVAILABLE')) {
            return true;
        }
        if ($response->status() !== 403) {
            return false;
        }

        // Older OAuth projects may have SOAP access without the REST service enabled.
        // Never infer this from free text or a generic permission/quota error.
        foreach ((array) $response->json('error.details') as $detail) {
            if (($detail['reason'] ?? null) === 'SERVICE_DISABLED'
                && ($detail['domain'] ?? 'googleapis.com') === 'googleapis.com'
                && ($detail['metadata']['service'] ?? 'admanager.googleapis.com') === 'admanager.googleapis.com') {
                return true;
            }
        }

        return false;
    }
}
