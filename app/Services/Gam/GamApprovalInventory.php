<?php

namespace App\Services\Gam;

use App\Models\GamConnection;
use App\Services\Gam\Contracts\GamSoapTransportInterface;
use App\Services\Sites\RegistrableDomain;
use App\Services\SupplyChain\DomainNormalizer;
use RuntimeException;

final class GamApprovalInventory
{
    public const WRITES = ['SiteService.createSites', 'SiteService.performSiteAction', 'InventoryService.createAdUnits', 'InventoryService.updateAdUnits'];

    public const READS = ['SiteService.getSitesByStatement', 'InventoryService.getAdUnitSizesByStatement'];

    public function __construct(private GamSoapTransportInterface $transport, private GamOperationExecutor $operations) {}

    public function prepare(GamConnection $connection, string $domain, bool $dryRun = false): array
    {
        $host = (new DomainNormalizer)->normalize($domain) ?? throw new RuntimeException('Missing website domain.');
        $base = RegistrableDomain::forHost($host);
        $network = $this->call($connection, 'NetworkService', 'getCurrentNetwork');
        if ((string) ($network['networkCode'] ?? '') !== (string) $connection->network_code || ! ctype_digit((string) ($network['effectiveRootAdUnitId'] ?? ''))) {
            throw new RuntimeException('Google returned an unexpected network or inventory root.');
        }
        $site = $this->site($connection, $host);
        if (! $site && $host !== $base) {
            $site = $this->site($connection, $base);
        }
        if (! $site) {
            // Only the submitted hostname is represented by this publisher.
            $site = $this->call($connection, 'SiteService', 'createSites', ['sites' => [['url' => $host]]], $dryRun);
            if ($dryRun) {
                $site = ['id' => '0', 'approvalStatus' => 'DRAFT', 'url' => $host];
            }
        }
        $status = $site['approvalStatus'] ?? '';
        if (in_array($status, ['DRAFT', 'REQUIRES_REVIEW'], true)) {
            $id = $this->id($site);
            $result = $this->call($connection, 'SiteService', 'performSiteAction', [
                'siteAction' => ['__type' => 'SubmitSiteForApproval'],
                'filterStatement' => ['query' => 'WHERE id = '.$id],
            ], $dryRun);
            if (! $dryRun && empty($result['numChanges'])) {
                throw new RuntimeException('Google did not accept the site submission.');
            }
            $status = 'SUBMITTED';
        } elseif (! in_array($status, ['APPROVED', 'UNCHECKED'], true)) {
            throw new RuntimeException('Google site review requires attention: '.($status ?: 'unknown status'));
        }

        $sizes = $this->call($connection, 'InventoryService', 'getAdUnitSizesByStatement', ['filterStatement' => []]);
        if (isset($sizes['size'])) {
            $sizes = [$sizes];
        }
        $catalog = ['BROWSER' => [], 'VIDEO_PLAYER' => []];
        foreach ($sizes as $row) {
            $env = $row['environmentType'] ?? '';
            if (! isset($catalog[$env]) || ! $this->hasWritableSize($row) || ! empty($row['isAudio'])) {
                continue;
            }
            $size = array_intersect_key($row['size'], array_flip(['width', 'height', 'isAspectRatio']));
            $key = $size['width'].'x'.$size['height'].':'.(int) ($size['isAspectRatio'] ?? false);
            $catalog[$env][$key] = ['size' => $size, 'environmentType' => $env];
        }
        if (! $catalog['BROWSER'] || ! $catalog['VIDEO_PLAYER']) {
            throw new RuntimeException('Google returned an incomplete display/video size catalog.');
        }
        $catalog['BROWSER']['1x1:0'] ??= ['size' => ['width' => 1, 'height' => 1], 'environmentType' => 'BROWSER'];
        $parent = $this->unit($connection, (string) $network['effectiveRootAdUnitId'], $base, [], $dryRun);
        $inventory = ['site_status' => $status, 'site_url' => $site['url'] ?? $host];
        foreach (['display' => 'BROWSER', 'video' => 'VIDEO_PLAYER'] as $format => $env) {
            $attributes = ['adUnitSizes' => array_values($catalog[$env])];
            if ($format === 'display') {
                $attributes += ['isFluid' => true, 'isInterstitial' => true, 'isNative' => true];
            }
            $child = $this->unit($connection, $this->id($parent), $host.'-'.$format, $attributes, $dryRun);
            $inventory[$format] = ['id' => $this->id($child), 'path' => '/'.$connection->network_code.'/'.$parent['adUnitCode'].'/'.$child['adUnitCode']];
        }

        return $inventory;
    }

    private function site(GamConnection $connection, string $host): ?array
    {
        $page = $this->call($connection, 'SiteService', 'getSitesByStatement', ['filterStatement' => ['query' => "WHERE url = '$host' LIMIT 2"]]);
        if (count($page['results'] ?? []) > 1) {
            throw new RuntimeException('Multiple Google Sites match '.$host);
        }

        return $page['results'][0] ?? null;
    }

    private function unit(GamConnection $connection, string $parent, string $code, array $attributes, bool $dryRun): array
    {
        $page = $this->call($connection, 'InventoryService', 'getAdUnitsByStatement', ['filterStatement' => [
            'query' => "WHERE parentId = $parent AND (adUnitCode = '$code' OR name = '$code') LIMIT 2",
        ]]);
        $matches = $page['results'] ?? [];
        if (count($matches) > 1) {
            throw new RuntimeException('Ambiguous GAM ad unit: '.$code);
        }
        if ($matches) {
            $unit = $matches[0];
            if (($unit['status'] ?? '') !== 'ACTIVE') {
                throw new RuntimeException('Existing GAM ad unit is not active: '.$code);
            }
            if ($attributes) {
                $current = collect($unit['adUnitSizes'] ?? [])->filter(fn ($row) => $this->hasWritableSize($row));
                $missing = collect($attributes['adUnitSizes'])->reject(fn ($wanted) => $current->contains(fn ($have) => $have['environmentType'] === $wanted['environmentType']
                    && $have['size']['width'] === $wanted['size']['width'] && $have['size']['height'] === $wanted['size']['height']
                    && (bool) ($have['size']['isAspectRatio'] ?? false) === (bool) ($wanted['size']['isAspectRatio'] ?? false)));
                $flags = array_diff_key($attributes, ['adUnitSizes' => true]);
                if ($missing->isNotEmpty() || array_diff_assoc($flags, array_intersect_key($unit, $flags))) {
                    $updated = array_replace($unit, $flags, ['adUnitSizes' => $current->concat($missing)->values()->all()]);
                    $this->call($connection, 'InventoryService', 'updateAdUnits', ['adUnits' => [$updated]], $dryRun);
                }
            }
        } else {
            $payload = ['parentId' => $parent, 'name' => $code, 'adUnitCode' => $code] + $attributes;
            $unit = $this->call($connection, 'InventoryService', 'createAdUnits', ['adUnits' => [$payload]], $dryRun);
            if ($dryRun) {
                return ['id' => '0', 'adUnitCode' => $code];
            }
        }
        if (empty($unit['adUnitCode']) || (string) ($unit['parentId'] ?? '') !== $parent) {
            throw new RuntimeException('Google returned an unexpected ad unit for '.$code);
        }

        return $unit;
    }

    private function hasWritableSize(array $row): bool
    {
        // GAM also returns special formats as sentinel dimensions. Only flags encode them on writes.
        return ($row['size']['width'] ?? 0) > 0 && ($row['size']['height'] ?? 0) > 0;
    }

    private function id(array $object): string
    {
        $id = (string) ($object['id'] ?? '');
        if (! ctype_digit($id)) {
            throw new RuntimeException('Google did not return a numeric inventory ID.');
        }

        return $id;
    }

    private function call(GamConnection $connection, string $service, string $method, array $payload = [], bool $dryRun = false): array
    {
        $write = in_array($service.'.'.$method, self::WRITES, true);
        $transport = $this->transport instanceof GamOfficialSoapTransport ? $this->transport->forSiteApproval() : $this->transport;
        $result = $this->operations->execute($connection, 'site.approval.'.$method, $service, $method, $payload,
            fn () => $transport->call($connection, $service, $method, $payload),
            ['write' => $write, 'dry_run' => $write && $dryRun, 'max_attempts' => 1]);
        if (! $result->success) {
            throw new RuntimeException($service.'.'.$method.' — '.$result->errorMessage);
        }

        return $result->data;
    }
}
