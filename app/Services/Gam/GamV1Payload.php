<?php

namespace App\Services\Gam;

use InvalidArgumentException;

/** Only translate complete shapes emitted by Horus. Never drop unknown targeting or pricing. */
final class GamV1Payload
{
    public function __construct(private readonly string $network) {}

    public function resource(string $kind, string $id): string
    {
        $prefix = $kind === 'networks' ? 'networks/' : "networks/{$this->network}/{$kind}/";
        $id = trim($id, '/');
        if (str_starts_with($id, $prefix)) {
            $id = substr($id, strlen($prefix));
        }
        // Includes Horus' dry-run references, but never paths, query strings or foreign networks.
        if (! preg_match('/^[A-Za-z0-9_:@-]+$/D', $id) || ($kind !== 'networks' && ! ctype_digit($this->network))) {
            throw new InvalidArgumentException("Invalid or cross-network {$kind} resource.");
        }

        return $prefix.$id;
    }

    public static function singleId(array $statement): ?string
    {
        $binding = $statement['values'][0] ?? null;
        if (($statement['query'] ?? '') !== 'WHERE id = :id' || ! is_array($binding)
            || array_diff(array_keys($statement), ['query', 'values']) || count($statement['values']) !== 1
            || ($binding['key'] ?? null) !== 'id' || ($binding['value']['__type'] ?? '') !== 'NumberValue') {
            return null;
        }
        $id = (string) ($binding['value']['value'] ?? '');

        return ctype_digit($id) ? $id : null;
    }

    public static function supports(string $operation, array $p): bool
    {
        return match ($operation) {
            'createCompany', 'updateCompany' => ! array_diff(array_keys($p), ['id', 'name', 'displayName', 'externalId', 'type', 'comment', 'email', 'address', 'phone', 'fax']),
            'createCreative' => ($p['__type'] ?? '') === 'ThirdPartyCreative'
                && isset($p['advertiserId'], $p['name'], $p['snippet'], $p['size']['width'], $p['size']['height'])
                && ! array_diff(array_keys($p), ['__type', 'name', 'advertiserId', 'size', 'snippet', 'isSafeFrameCompatible', 'destinationUrl']),
            'associateCreative' => isset($p['lineItemId'], $p['creativeId']) && count($p) === 2,
            'pauseLineItem', 'activateLineItem', 'resumeLineItem' => self::singleId($p) !== null,
            'createLineItem', 'updateLineItem' => self::supportsScheduledLine($p),
            default => false,
        };
    }

    private static function supportsScheduledLine(array $p): bool
    {
        // v1 requires a future timestamp. Never replace IMMEDIATELY with an invented future time.
        if (! isset($p['name'], $p['orderId'], $p['costPerUnit']['microAmount'], $p['costPerUnit']['currencyCode'],
            $p['costType'], $p['lineItemType'], $p['primaryGoal'], $p['creativePlaceholders'][0], $p['startDateTime'],
            $p['endDateTime'], $p['targeting']['inventoryTargeting']['targetedAdUnits'][0])) {
            return false;
        }
        if (array_diff(array_keys($p), ['id', 'name', 'orderId', 'lineItemType', 'priority', 'costType', 'costPerUnit',
            'primaryGoal', 'creativePlaceholders', 'targeting', 'startDateTime', 'endDateTime', 'unlimitedEndDateTime',
            'frequencyCaps', 'creativeRotationType']) || ($p['unlimitedEndDateTime'] ?? false)
            || ! is_int($p['costPerUnit']['microAmount']) || ($p['primaryGoal']['unitType'] ?? null) === 'VIEWED_IMPRESSIONS') {
            return false;
        }
        $start = is_string($p['startDateTime']) ? strtotime($p['startDateTime']) : false;
        $end = is_string($p['endDateTime']) ? strtotime($p['endDateTime']) : false;
        if (! $start || $start <= now()->getTimestamp() || ! $end || $end <= $start) {
            return false;
        }
        $t = $p['targeting'];
        if (array_diff(array_keys($t), ['inventoryTargeting', 'geoTargeting', 'technologyTargeting'])
            || count($t['inventoryTargeting']) !== 1) {
            return false;
        }
        foreach ($t['inventoryTargeting']['targetedAdUnits'] as $unit) {
            if (! isset($unit['adUnitId']) || array_diff(array_keys($unit), ['adUnitId', 'includeDescendants'])) {
                return false;
            }
        }
        if (isset($t['geoTargeting']) && (! isset($t['geoTargeting']['targetedLocations'][0]) || count($t['geoTargeting']) !== 1)) {
            return false;
        }
        if (isset($t['technologyTargeting']) && (! isset($t['technologyTargeting']['deviceCategoryTargeting']['targetedDeviceCategories'][0])
            || count($t['technologyTargeting']) !== 1 || count($t['technologyTargeting']['deviceCategoryTargeting']) !== 1)) {
            return false;
        }
        foreach ($p['creativePlaceholders'] as $slot) {
            if (! isset($slot['size']['width'], $slot['size']['height']) || count($slot) !== 1) {
                return false;
            }
        }
        foreach ($p['frequencyCaps'] ?? [] as $cap) {
            if (! isset($cap['maxImpressions'], $cap['numTimeUnits'], $cap['timeUnit']) || count($cap) !== 3) {
                return false;
            }
        }

        return true;
    }

    public function company(array $p, bool $update): array
    {
        $name = $p['name'] ?? null;
        unset($p['name']);
        if ($name !== null && ! str_starts_with($name, 'networks/')) {
            $p['displayName'] ??= $name;
        }
        if (isset($p['externalId'])) {
            $p['externalId'] = (string) $p['externalId'];
        }
        if ($update) {
            $p['name'] = $this->resource('companies', (string) ($p['id'] ?? (str_starts_with((string) $name, 'networks/') ? $name : '')));
        }
        unset($p['id']);

        return $p;
    }

    private function size(array $size): array
    {
        return ['width' => (int) $size['width'], 'height' => (int) $size['height'],
            'sizeType' => $size['sizeType'] ?? (($size['isAspectRatio'] ?? false) ? 'ASPECT_RATIO' : 'PIXEL')];
    }

    public function creative(array $p): array
    {
        $details = ['snippet' => $p['snippet']];
        if (isset($p['isSafeFrameCompatible'])) {
            $details['safeFrameCompatible'] = $p['isSafeFrameCompatible'];
        }
        if (isset($p['destinationUrl'])) {
            $details['destinationUrl'] = $p['destinationUrl'];
        }

        return ['displayName' => $p['name'], 'advertiser' => $this->resource('companies', (string) $p['advertiserId']),
            'size' => $this->size($p['size']), 'thirdPartyCreative' => $details];
    }

    public function line(array $p, bool $update): array
    {
        $t = $p['targeting'];
        $targeting = ['inventoryTargeting' => ['targetedAdUnits' => array_map(fn ($u) => [
            'adUnit' => $this->resource('adUnits', (string) $u['adUnitId']),
            'includeDescendants' => (bool) ($u['includeDescendants'] ?? false),
        ], $t['inventoryTargeting']['targetedAdUnits'])]];
        if (isset($t['geoTargeting'])) {
            $targeting['geoTargeting']['targetedGeos'] = array_map(fn ($g) => $this->resource('geoTargets', (string) $g['id']), $t['geoTargeting']['targetedLocations']);
        }
        if (isset($t['technologyTargeting'])) {
            $targeting['technologyTargeting']['deviceCategoryTargeting']['targetedCategories'] = array_map(
                fn ($d) => $this->resource('deviceCategories', (string) $d['id']),
                $t['technologyTargeting']['deviceCategoryTargeting']['targetedDeviceCategories']
            );
        }
        $micros = $p['costPerUnit']['microAmount'];
        $goal = $p['primaryGoal'];
        if (isset($goal['units'])) {
            $goal['units'] = (string) $goal['units'];
        }
        $body = [
            'displayName' => $p['name'], 'lineItemType' => $p['lineItemType'], 'costType' => $p['costType'],
            'rate' => ['currencyCode' => $p['costPerUnit']['currencyCode'], 'units' => (string) intdiv($micros, 1000000), 'nanos' => ($micros % 1000000) * 1000],
            'goal' => $goal, 'targeting' => $targeting, 'startTime' => $p['startDateTime'], 'targetEndTime' => $p['endDateTime'],
            'endTimeUnlimited' => false, 'creativePlaceholders' => array_map(fn ($slot) => ['size' => $this->size($slot['size'])], $p['creativePlaceholders']),
        ];
        if ($update) {
            $body['name'] = $this->resource('lineItems', (string) ($p['id'] ?? ''));
            // An existing line's order is immutable and rotation must not be reset implicitly.
            if (isset($p['creativeRotationType'])) {
                $body['creativeRotationType'] = $p['creativeRotationType'];
            }
        } else {
            $body['order'] = $this->resource('orders', (string) $p['orderId']);
            $body['creativeRotationType'] = $p['creativeRotationType'] ?? 'EVENLY';
        }
        if (isset($p['priority'])) {
            $body['priority'] = $p['priority'];
        }
        if (isset($p['frequencyCaps'])) {
            $body['frequencyCaps'] = array_map(fn ($cap) => ['maxImpressions' => (string) $cap['maxImpressions'],
                'timeAmount' => (string) $cap['numTimeUnits'], 'timeUnit' => $cap['timeUnit']], $p['frequencyCaps']);
        }

        return $body;
    }
}
