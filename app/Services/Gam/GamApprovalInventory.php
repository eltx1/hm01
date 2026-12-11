<?php

namespace App\Services\Gam;

use App\Models\GamConnection;
use App\Services\Gam\Contracts\GamSoapTransportInterface;
use App\Services\Sites\RegistrableDomain;
use App\Services\SupplyChain\DomainNormalizer;
use RuntimeException;
use Throwable;

final class GamApprovalInventory
{
    public const WRITES = ['SiteService.createSites', 'SiteService.performSiteAction', 'InventoryService.createAdUnits', 'InventoryService.updateAdUnits'];

    public const READS = ['SiteService.getSitesByStatement', 'InventoryService.getAdUnitSizesByStatement', 'UserService.getCurrentUser'];

    /** Standard Google/IAB display sizes, added on top of the sizes the network already uses. */
    public const DISPLAY_SIZES = [
        [120, 60], [120, 90], [120, 240], [120, 600], [125, 125], [160, 600], [180, 150], [200, 200], [200, 446],
        [220, 90], [234, 60], [240, 133], [240, 400], [250, 250], [250, 360], [280, 280], [300, 31], [300, 50],
        [300, 75], [300, 100], [300, 250], [300, 600], [300, 1050], [320, 50], [320, 100], [320, 480], [336, 280],
        [468, 60], [480, 320], [580, 400], [728, 90], [750, 100], [750, 200], [750, 300], [768, 1024], [930, 180],
        [950, 90], [960, 90], [970, 66], [970, 90], [970, 250], [980, 90], [980, 120], [1024, 768], [1, 1],
    ];

    /** Standard video player sizes (landscape and vertical), added on top of the network's player sizes. */
    public const VIDEO_SIZES = [
        [300, 250], [320, 180], [320, 240], [400, 225], [400, 300], [480, 270], [480, 360], [640, 360], [640, 480],
        [854, 480], [960, 540], [1024, 576], [1280, 720], [1920, 1080], [360, 640], [720, 1280], [1080, 1920],
    ];

    /** Site states that may be submitted for review, and states that already allow setup to continue. */
    private const SUBMITTABLE = ['DRAFT', 'REQUIRES_REVIEW'];

    private const READY = ['APPROVED', 'UNCHECKED'];

    public function __construct(private GamSoapTransportInterface $transport, private GamOperationExecutor $operations) {}

    /**
     * @param  (callable(string $step, string $state, ?string $detail): void)|null  $progress
     */
    public function prepare(GamConnection $connection, string $domain, bool $dryRun = false, ?callable $progress = null): array
    {
        $progress ??= static fn () => null;
        $host = (new DomainNormalizer)->normalize($domain) ?? throw new RuntimeException('Missing website domain.');
        $base = RegistrableDomain::forHost($host);

        $progress('access', 'running', null);
        $network = $this->call($connection, 'NetworkService', 'getCurrentNetwork');
        if ((string) ($network['networkCode'] ?? '') !== (string) $connection->network_code || ! ctype_digit((string) ($network['effectiveRootAdUnitId'] ?? ''))) {
            throw new RuntimeException('Google returned an unexpected network or inventory root.');
        }
        $access = $this->access($connection);
        $progress('access', $access['administrator'] ? 'done' : 'warning', $access['administrator']
            ? 'Administrator'
            : 'Role '.($access['role'] ?: 'unknown').': not Administrator, so Google may refuse site and ad unit writes.');

        // Google approves the registrable domain; subdomains inherit its ad serving approval.
        // Google's site review never blocks the setup: Ad Manager inventory, ads and reports
        // do not depend on it, so a refusal or any review outcome (DISAPPROVED, often left over
        // from an earlier AdSense review of the domain) is shown and the setup continues.
        $progress('site', 'running', $base);
        $primary = $this->addSite($connection, $base, $dryRun, 'setup continued without Google\'s site review');
        $progress('site', $primary['state'], $base.' · '.$primary['detail']);
        $inventory = ['access' => $access, 'site_status' => $primary['status'], 'site_url' => $primary['url']];

        if ($host !== $base) {
            $progress('subsite', 'running', $host);
            $inventory['subsite'] = $this->addSite($connection, $host, $dryRun, 'served under the primary domain approval');
            $progress('subsite', $inventory['subsite']['state'], $host.' · '.$inventory['subsite']['detail']);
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
            $catalog[$env][$this->sizeKey($size)] = ['size' => $size, 'environmentType' => $env];
        }
        foreach (['BROWSER' => self::DISPLAY_SIZES, 'VIDEO_PLAYER' => self::VIDEO_SIZES] as $env => $standard) {
            foreach ($standard as [$width, $height]) {
                $size = ['width' => $width, 'height' => $height, 'isAspectRatio' => false];
                $catalog[$env][$this->sizeKey($size)] ??= ['size' => $size, 'environmentType' => $env];
            }
        }

        $progress('parent', 'running', $base);
        $parent = $this->unit($connection, (string) $network['effectiveRootAdUnitId'], $base, [], $dryRun);
        $progress('parent', 'done', $base);
        foreach (['display' => 'BROWSER', 'video' => 'VIDEO_PLAYER'] as $format => $env) {
            $step = $format.'_unit';
            $code = $host.'-'.$format;
            $progress($step, 'running', $code);
            $attributes = ['adUnitSizes' => array_values($catalog[$env])];
            if ($format === 'display') {
                // Fluid, out-of-page and native are GAM format flags rather than sizes.
                $attributes += ['isFluid' => true, 'isInterstitial' => true, 'isNative' => true];
            }
            $child = $this->unit($connection, $this->id($parent), $code, $attributes, $dryRun);
            $inventory[$format] = [
                'id' => $this->id($child),
                'path' => '/'.$connection->network_code.'/'.$parent['adUnitCode'].'/'.$child['adUnitCode'],
                'sizes' => count($catalog[$env]),
            ];
            $detail = $inventory[$format]['path'].' · '.count($catalog[$env]).' sizes'.($format === 'display' ? ' + fluid, out-of-page, native' : '');
            $progress($step, 'done', $detail);
        }

        return $inventory;
    }

    /** @return array{role:?string,administrator:bool} */
    public function access(GamConnection $connection): array
    {
        try {
            $user = $this->call($connection, 'UserService', 'getCurrentUser');
        } catch (Throwable) {
            // The role is advisory only; the real writes below report any permission error.
            return ['role' => null, 'administrator' => false];
        }
        $role = isset($user['roleName']) ? (string) $user['roleName'] : null;

        return ['role' => $role, 'administrator' => (string) ($user['roleId'] ?? '') === '-1' || strcasecmp((string) $role, 'Administrator') === 0];
    }

    private function createSite(GamConnection $connection, string $url, bool $dryRun): array
    {
        $site = $this->call($connection, 'SiteService', 'createSites', ['sites' => [['url' => $url]]], $dryRun);

        return $dryRun ? ['id' => '0', 'approvalStatus' => 'DRAFT', 'url' => $url] : $site;
    }

    private function submitIfNeeded(GamConnection $connection, array $site, bool $dryRun): string
    {
        $status = (string) ($site['approvalStatus'] ?? '');
        if (! in_array($status, self::SUBMITTABLE, true)) {
            return $status;
        }
        $result = $this->call($connection, 'SiteService', 'performSiteAction', [
            'siteAction' => ['__type' => 'SubmitSiteForApproval'],
            'filterStatement' => ['query' => 'WHERE id = '.$this->id($site)],
        ], $dryRun);
        if (! $dryRun && empty($result['numChanges'])) {
            throw new RuntimeException('Google did not accept the site submission for '.($site['url'] ?? 'the website').'.');
        }

        return 'SUBMITTED';
    }

    /**
     * Adds the host to GAM Sites and submits it for review. Google's site review never blocks
     * the website setup: a refused add, a refused submission or a review status that is not
     * ready is returned as a warning that says what happens instead ($otherwise).
     *
     * @return array{url:string,state:string,status:?string,detail:string}
     */
    private function addSite(GamConnection $connection, string $host, bool $dryRun, string $otherwise): array
    {
        try {
            $site = $this->site($connection, $host) ?? $this->createSite($connection, $host, $dryRun);
        } catch (Throwable $exception) {
            return ['url' => $host, 'state' => 'warning', 'status' => null,
                'detail' => 'Not added; '.$otherwise.'. Google said: '.mb_substr($exception->getMessage(), 0, 300)];
        }
        try {
            $status = $this->submitIfNeeded($connection, $site, $dryRun);
        } catch (Throwable $exception) {
            return ['url' => $host, 'state' => 'warning', 'status' => (string) ($site['approvalStatus'] ?? '') ?: null,
                'detail' => 'Added; submission refused, '.$otherwise.'. Google said: '.mb_substr($exception->getMessage(), 0, 300)];
        }
        if (in_array($status, [...self::READY, 'SUBMITTED'], true)) {
            return ['url' => $host, 'state' => 'done', 'status' => $status, 'detail' => $status];
        }

        return ['url' => $host, 'state' => 'warning', 'status' => $status ?: null,
            'detail' => 'Google site review: '.($status ?: 'unknown status').'; '.$otherwise];
    }

    private function sizeKey(array $size): string
    {
        return $size['width'].'x'.$size['height'].':'.(int) ($size['isAspectRatio'] ?? false);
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
                    && (int) $have['size']['width'] === (int) $wanted['size']['width'] && (int) $have['size']['height'] === (int) $wanted['size']['height']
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
