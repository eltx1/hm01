<?php
// Read-only evidence for the Google Ad Manager API version production uses.
// No writes and no secrets: the repository is public, so network codes are
// masked and provider errors are reduced to fixed classes. The live check is
// NetworkService.getCurrentNetwork, a read that every connection type allows.
chdir($argv[1]);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\GamConnection;
use App\Services\Gam\GamOfficialSoapTransport;
use App\Services\Gam\GamSoapVersionResolver;

$mask = static fn ($code): string => $code ? '…'.substr((string) $code, -4) : 'none';
$errorClass = static function (Throwable $e): string {
    $message = $e->getMessage();
    foreach ([
        'AUTHORIZATION' => ['invalid_grant', 'AuthenticationError', 'PERMISSION_DENIED', 'PermissionError', 'UNAUTHORIZED', 'unauthorized_client'],
        'VERSION' => ['ApiVersionError', 'UPDATE_TO_NEWER_VERSION', 'not installed', 'does not expose'],
        'QUOTA' => ['QuotaError', 'RATE_EXCEEDED', 'RESOURCE_EXHAUSTED'],
        'NETWORK' => ['NETWORK_NOT_FOUND', 'NetworkError', 'network code'],
        'TIMEOUT' => ['timed out', 'timeout'],
        'SECRET' => ['secret', 'credential', 'key file'],
    ] as $class => $patterns) {
        foreach ($patterns as $pattern) if (stripos($message, $pattern) !== false) return $class;
    }

    return 'OTHER:'.class_basename($e);
};

$resolver = app(GamSoapVersionResolver::class);
$installed = json_decode((string) @file_get_contents('vendor/composer/installed.json'), true);
$library = collect($installed['packages'] ?? $installed ?? [])->firstWhere('name', 'googleads/googleads-php-lib');
$envOverride = null;
foreach (preg_split('/\R/', (string) @file_get_contents('.env')) as $line) {
    if (preg_match('/^\s*GAM_SOAP_VERSION_OVERRIDE\s*=\s*"?([^"#\s]*)/', $line, $m)) {
        $envOverride = $m[1] === '' ? '(empty)' : (preg_match('/^v\d{6}$/', $m[1]) ? $m[1] : '(non-version value)');
    }
}
// Read from config directly: on push this runs before the deploy finishes,
// against the previous release, whose resolver has no override() method.
$override = trim((string) config('gam.soap.version_override', ''));
$override = $override === '' ? null : $override;
$out = [
    'release' => trim((string) preg_replace('/^release_id=/m', '', (string) @file_get_contents('.horus-release'))),
    'php' => PHP_VERSION,
    'soap_extension' => extension_loaded('soap'),
    'library_version' => $library['version'] ?? null,
    'installed_soap_versions' => $resolver->installedVersions(),
    'config_cached' => $app->configurationIsCached(),
    'env_file_override' => $envOverride,
    'config_override' => $override === null ? null : (preg_match('/^v\d{6}$/', $override) ? $override : '(non-version value)'),
    'override_state' => method_exists($resolver, 'overrideState') ? $resolver->overrideState() : 'n/a (older release)',
    'resolved_version' => null,
    'rest_base_url' => config('gam.rest.base_url'),
];
try { $out['resolved_version'] = $resolver->resolve(); } catch (Throwable $e) { $out['resolved_version'] = 'ERROR:'.$errorClass($e); }

$transport = app(GamOfficialSoapTransport::class)->withTimeout(20);
$out['connections'] = [];
foreach (GamConnection::withoutGlobalScopes()->with('credential')->orderBy('id')->get() as $connection) {
    $row = [
        'id' => $connection->id, 'network' => $mask($connection->network_code), 'enabled' => $connection->is_enabled,
        'reporting_only' => $connection->is_reporting_only, 'driver' => $connection->driver, 'type' => $connection->type?->value,
        'health' => $connection->health_status?->value, 'last_sync' => (string) ($connection->last_successful_sync_at ?? ''),
        'last_health_check' => (string) ($connection->last_health_check_at ?? ''),
    ];
    if ($connection->is_enabled && $connection->network_code && $connection->credential) {
        // On push the previous release may still be installed. No app names, tokens or raw provider responses.
        if (class_exists(\App\Services\Gam\GamApiReadiness::class)) {
            $row['v1_probe'] = app(\App\Services\Gam\GamApiReadiness::class)->inspect($connection);
        }
        $started = microtime(true);
        try {
            $network = $transport->call($connection, 'NetworkService', 'getCurrentNetwork');
            $row['live_check'] = ['ok' => true, 'version' => $out['resolved_version'], 'ms' => (int) round((microtime(true) - $started) * 1000),
                'network_matches' => (string) ($network['networkCode'] ?? '') === (string) $connection->network_code];
        } catch (Throwable $e) {
            $row['live_check'] = ['ok' => false, 'error' => $errorClass($e), 'ms' => (int) round((microtime(true) - $started) * 1000)];
        }
    }
    $out['connections'][] = $row;
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
