<?php

namespace App\Services\Gam;

use InvalidArgumentException;

final class GamCapabilityRegistry
{
    public const REST = 'REST';

    public const SOAP = 'SOAP_FALLBACK';

    /**
     * REST v1 operations that Horus has implemented and verified.
     * Promotion of a write from SOAP requires an implemented REST method,
     * integration coverage, and an explicit change to this registry. It never
     * requires a connection migration or a publisher-side release.
     *
     * @var list<string>
     */
    private const REST_OPERATIONS = [
        'testConnection', 'getCurrentNetwork', 'listAccessibleNetworks', 'getNetworkByCode',
        'createAdUnit', 'updateAdUnit', 'createPlacement', 'createCustomTargetingKey',
        'createCustomTargetingValue', 'createOrder', 'updateOrder',
    ];

    /** @var list<string> */
    private const SHAPE_DEPENDENT_OPERATIONS = [
        'createCompany', 'updateCompany', 'createLineItem', 'updateLineItem',
        'createCreative', 'associateCreative', 'pauseLineItem', 'activateLineItem', 'resumeLineItem',
    ];

    public function transportFor(string $operation, array $context = []): string
    {
        if ($operation === 'archiveObject') {
            return isset($context['service']) ? self::SOAP : self::REST;
        }

        if ($operation === 'getObjectByRemoteId') {
            return $this->restReadableService((string) ($context['service'] ?? '')) ? self::REST : self::SOAP;
        }

        if ($operation === 'runReport') {
            // REST ReportDefinition uses metrics/dateRange/currencyCode.
            // Legacy SOAP ReportQuery uses columns/dateRangeType/reportCurrency.
            // Prefer SOAP for ambiguous payloads so a legacy query is never
            // posted to the REST resource with the wrong schema.
            return isset($context['name']) || isset($context['reportDefinition']) || array_key_exists('metrics', $context) || array_key_exists('dateRange', $context)
                ? self::REST
                : self::SOAP;
        }

        if (in_array($operation, self::REST_OPERATIONS, true)) {
            return self::REST;
        }

        if (in_array($operation, self::SHAPE_DEPENDENT_OPERATIONS, true)) {
            return GamV1Payload::supports($operation, $context) ? self::REST : self::SOAP;
        }

        throw new InvalidArgumentException("No GAM capability route is registered for {$operation}.");
    }

    /** @return array<string, string> */
    public function matrix(): array
    {
        $matrix = [];
        foreach (self::REST_OPERATIONS as $operation) $matrix[$operation] = self::REST;
        foreach (self::SHAPE_DEPENDENT_OPERATIONS as $operation) $matrix[$operation] = 'CONTEXTUAL';
        $matrix['archiveObject'] = 'CONTEXTUAL';
        $matrix['getObjectByRemoteId'] = 'CONTEXTUAL';
        $matrix['runReport'] = 'CONTEXTUAL';
        ksort($matrix);

        return $matrix;
    }

    private function restReadableService(string $service): bool
    {
        return in_array($service, [
            'NetworkService', 'CompanyService', 'InventoryService', 'PlacementService', 'CustomTargetingService',
            'OrderService', 'LineItemService', 'ReportService', 'networks', 'adUnits',
            'companies', 'placements', 'customTargetingKeys', 'customTargetingValues', 'orders',
            'lineItems', 'reports', 'CreativeService', 'creatives', 'applications',
        ], true);
    }
}
