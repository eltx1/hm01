<?php

namespace Tests\Fakes;

use App\Models\GamConnection;
use App\Services\Gam\Contracts\GamSoapTransportInterface;
use App\Services\Gam\GamSoapPayloadHydrator;
use App\Services\Gam\GamSoapVersionResolver;

/** In-memory Google Ad Manager for website approval: Sites, inventory sizes, ad units and the current user. */
final class FakeGamApprovalTransport implements GamSoapTransportInterface
{
    /** @var array<string,array{id:string,url:string,approvalStatus:string}> */
    public array $sites = [];

    /** @var list<array<string,mixed>> */
    public array $units = [];

    /** @var list<string> */
    public array $writes = [];

    /** @var list<string> */
    public array $connections = [];

    /** @var list<string> Hosts Google refuses as sites. */
    public array $refuseSites = [];

    public bool $failVideo = false;

    public bool $failSiteReads = false;

    /** @var list<string> Site URLs whose review submission Google does not accept. */
    public array $refuseSubmit = [];

    public string $roleName = 'Administrator';

    public string $roleId = '-1';

    public array $networkSizes = [
        ['environmentType' => 'BROWSER', 'size' => ['width' => -1, 'height' => -1]],
        ['environmentType' => 'BROWSER', 'size' => ['width' => 300, 'height' => 250]],
        ['environmentType' => 'BROWSER', 'size' => ['width' => 234, 'height' => 61]],
        ['environmentType' => 'BROWSER', 'size' => ['width' => 300, 'height' => 250], 'isAudio' => true],
        ['environmentType' => 'VIDEO_PLAYER', 'size' => ['width' => 0, 'height' => -1]],
        ['environmentType' => 'VIDEO_PLAYER', 'size' => ['width' => 640, 'height' => 480]],
    ];

    public function call(GamConnection $connection, string $service, string $method, array $payload = []): array
    {
        $this->connections[] = $connection->id;
        // Every payload must hydrate into the official SOAP request types.
        $resolver = app(GamSoapVersionResolver::class);
        $ns = $resolver->namespaceFor($resolver->resolve());
        app(GamSoapPayloadHydrator::class)->arguments((new \ReflectionClass($ns.'\\'.$service))->newInstanceWithoutConstructor(), $method, $payload, $ns);
        $query = $payload['filterStatement']['query'] ?? '';

        switch ($method) {
            case 'getCurrentNetwork':
                return ['effectiveRootAdUnitId' => '1', 'networkCode' => $connection->network_code, 'currencyCode' => 'USD', 'timeZone' => 'UTC'];
            case 'getCurrentUser':
                return ['id' => '7', 'name' => 'API user', 'roleId' => $this->roleId, 'roleName' => $this->roleName];
            case 'getSitesByStatement':
                if ($this->failSiteReads) {
                    throw new \RuntimeException('PERMISSION_DENIED on SiteService');
                }
                preg_match("/url = '([^']+)'/", $query, $match);

                return ['results' => isset($this->sites[$match[1] ?? '']) ? [$this->sites[$match[1]]] : []];
            case 'createSites':
                $url = $payload['sites'][0]['url'];
                if (in_array($url, $this->refuseSites, true)) {
                    throw new \RuntimeException('SiteError.INVALID_URL_FOR_SITE');
                }
                $this->writes[] = 'createSites:'.$url;

                return $this->sites[$url] = ['id' => (string) (100 + count($this->sites)), 'url' => $url, 'approvalStatus' => 'DRAFT'];
            case 'performSiteAction':
                preg_match('/id = (\d+)/', $query, $match);
                foreach ($this->sites as $url => $site) {
                    if ($site['id'] === $match[1]) {
                        if (in_array($url, $this->refuseSubmit, true)) {
                            return ['numChanges' => 0];
                        }
                        $this->writes[] = 'submit:'.$url;
                        $this->sites[$url]['approvalStatus'] = 'UNCHECKED';
                    }
                }

                return ['numChanges' => 1];
            case 'getAdUnitSizesByStatement':
                return $this->networkSizes;
            case 'getAdUnitsByStatement':
                // Reporting binds look units up by bound ID; approval looks them up by parent and name.
                $id = $payload['filterStatement']['values'][0]['value']['value'] ?? null;

                return ['results' => array_values(array_filter($this->units, fn ($u) => $id !== null ? $u['id'] === (string) $id
                    : str_contains($query, "'".$u['name']."'") && str_contains($query, 'parentId = '.$u['parentId'].' ')))];
            case 'createAdUnits':
                $unit = $payload['adUnits'][0];
                if ($this->failVideo && str_ends_with($unit['name'], '-video')) {
                    throw new \RuntimeException('Google video write temporarily failed');
                }
                $this->writes[] = $unit['name'];
                $this->units[] = $unit += ['id' => (string) (count($this->units) + 10), 'status' => 'ACTIVE'];

                return $unit;
            case 'updateAdUnits':
                $unit = $payload['adUnits'][0];
                $this->writes[] = 'update:'.$unit['name'];
                foreach ($this->units as $i => $existing) {
                    if ($existing['id'] === $unit['id']) {
                        $this->units[$i] = $unit;
                    }
                }

                return $unit;
            default:
                throw new \LogicException($service.'.'.$method);
        }
    }

    /** @return array<string,mixed>|null */
    public function unitNamed(string $name): ?array
    {
        return collect($this->units)->firstWhere('name', $name);
    }

    /** @return list<string> */
    public function sizesOf(string $name): array
    {
        return collect($this->unitNamed($name)['adUnitSizes'] ?? [])->map(fn ($row) => $row['size']['width'].'x'.$row['size']['height'])->all();
    }
}
