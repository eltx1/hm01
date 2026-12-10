<?php

namespace App\Services\Gam;

use App\Enums\GamCredentialType;
use App\Models\GamConnection;
use App\Services\Gam\Contracts\GamSoapTransportInterface;
use App\Services\Gam\Exceptions\GamTransportException;
use Google\AdsApi\AdManager\AdManagerSessionBuilder;
use Google\AdsApi\AdManager\AdManagerServices;
use Google\AdsApi\AdManager\AdManagerSoapLogMessageFormatterProvider;
use Google\AdsApi\Common\AdsSoapClientFactory;
use Google\AdsApi\Common\OAuth2TokenBuilder;
use Google\Auth\Credentials\ServiceAccountCredentials;
use ReflectionClass;
use SplObjectStorage;
use Throwable;

final class GamOfficialSoapTransport implements GamSoapTransportInterface
{
    private ?int $soapTimeoutSeconds = null;

    private bool $siteApproval = false;

    public function forSiteApproval(): self
    {
        $transport = $this->withTimeout(15);
        $transport->siteApproval = true;
        return $transport;
    }

    private ?array $credentialMaterial = null;

    public function withCredentialMaterial(array $material): self
    {
        $transport = clone $this;
        $transport->credentialMaterial = $material;

        return $transport;
    }

    public function withTimeout(int $seconds): self
    {
        $transport = clone $this;
        $transport->soapTimeoutSeconds = max(1, min(60, $seconds));

        return $transport;
    }

    public function __construct(
        private readonly GamSecretResolver $secrets,
        private readonly GamSoapVersionResolver $versions,
        private readonly GamSoapPayloadHydrator $hydrator,
    ) {}

    public function call(GamConnection $connection, string $service, string $method, array $payload = []): array
    {
        if ($connection->is_reporting_only && ! in_array($service.'.'.$method, [
            'NetworkService.getAllNetworks', 'NetworkService.getCurrentNetwork', 'InventoryService.getAdUnitsByStatement',
            'ReportService.runReportJob', 'ReportService.getReportJobStatus', 'ReportService.getReportDownloadUrlWithOptions',
        ], true) && !($this->siteApproval && in_array($service.'.'.$method, [...GamApprovalInventory::READS, ...GamApprovalInventory::WRITES], true))) {
            throw new GamTransportException('This account is connected for website reports only.', 'REPORTING_ONLY_ACCOUNT');
        }
        if (! extension_loaded('soap')) {
            throw new GamTransportException('The PHP SOAP extension is required for GAM fallback writes.', 'SOAP_EXTENSION_MISSING');
        }
        if (! class_exists(AdManagerSessionBuilder::class)) {
            throw new GamTransportException('The official Google Ads PHP library is not installed.', 'SOAP_LIBRARY_MISSING');
        }
        if (! $connection->is_enabled) {
            throw new GamTransportException('The selected GAM connection is disabled.', 'CONNECTION_DISABLED');
        }

        try {
            $version = $this->versions->resolve();
            $namespace = $this->versions->namespaceFor($version);
            $factoryClass = $namespace.'\\ServiceFactory';
            $factoryMethod = 'create'.$service;
            $factory = $this->soapTimeoutSeconds === null ? new $factoryClass : new $factoryClass(new AdManagerServices(
                new AdsSoapClientFactory((new AdManagerSoapLogMessageFormatterProvider)->getSoapLogMessageFormatter(), null, $this->soapTimeoutSeconds),
            ));
            if (! method_exists($factory, $factoryMethod)) {
                throw new GamTransportException("GAM SOAP {$version} does not expose {$service}.", 'SOAP_SERVICE_UNAVAILABLE');
            }

            $builder = (new AdManagerSessionBuilder)
                ->withNetworkCode((string) $connection->network_code)
                ->withApplicationName((string) ($connection->application_name ?: config('gam.application_name')))
                ->withOAuth2Credential($this->credential($connection));
            // The SDK warns about an omitted network even for getAllNetworks,
            // the documented discovery call which explicitly omits that header.
            $session = $method === 'getAllNetworks' && ! $connection->network_code ? @$builder->build() : $builder->build();
            $client = $factory->{$factoryMethod}($session);
            $arguments = $this->hydrator->arguments($client, $method, $payload, $namespace);
            $response = $client->{$method}(...$arguments);
            $normalized = $this->normalize($response, new SplObjectStorage);

            if (is_array($normalized) && array_is_list($normalized) && count($normalized) === 1 && is_array($normalized[0])) {
                $normalized = $normalized[0];
            }

            if ($method === 'createLineItemCreativeAssociations' && is_array($normalized)
                && isset($normalized['lineItemId'], $normalized['creativeId'])) {
                $normalized['id'] = $normalized['lineItemId'].':'.$normalized['creativeId'];
            }

            return is_array($normalized) ? $normalized : ['value' => $normalized];
        } catch (GamTransportException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $message = trim($exception->getMessage()) ?: 'Google Ad Manager SOAP fallback failed.';
            $retryable = preg_match('/timeout|temporar|rate|quota|server|unavailable/i', $message) === 1;
            $code = method_exists($exception, 'getErrors') ? 'GAM_API_ERROR' : class_basename($exception);

            throw new GamTransportException($message, $code, $retryable, false, previous: $exception);
        }
    }

    private function credential(GamConnection $connection): object
    {
        $credential = $connection->relationLoaded('credential') ? $connection->getRelation('credential') : $connection->credential()->firstOrFail();
        $material = $this->credentialMaterial;
        $builder = new OAuth2TokenBuilder;
        if ($credential->credential_type === GamCredentialType::ServiceAccount) {
            if ($material !== null || str_starts_with($credential->reference, 'managed:')) {
                return new ServiceAccountCredentials([config('gam.oauth.scope')], $material ?? $this->secrets->readJson($credential->reference));
            }
            return $builder
                ->withJsonKeyFilePath($this->secrets->resolveFile($credential->reference))
                ->withScopes(implode(' ', $credential->scopes ?: [config('gam.oauth.scope')]))
                ->build();
        }

        $material ??= $this->secrets->readJson($credential->reference);

        return $builder
            ->withClientId($material['client_id'] ?? null)
            ->withClientSecret($material['client_secret'] ?? null)
            ->withRefreshToken($material['refresh_token'] ?? null)
            ->build();
    }

    private function normalize(mixed $value, SplObjectStorage $seen, int $depth = 0): mixed
    {
        if ($depth > 20 || is_scalar($value) || $value === null) return $value;
        if (is_array($value)) {
            return array_map(fn (mixed $item) => $this->normalize($item, $seen, $depth + 1), $value);
        }
        if (! is_object($value)) return (string) $value;
        if ($seen->contains($value)) return null;
        $seen->attach($value);
        $result = [];
        for ($class = new ReflectionClass($value); $class; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || array_key_exists($property->getName(), $result)) continue;
                $result[$property->getName()] = $this->normalize($property->getValue($value), $seen, $depth + 1);
            }
        }

        return array_filter($result, fn (mixed $item) => $item !== null);
    }
}
