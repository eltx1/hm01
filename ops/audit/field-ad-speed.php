<?php
// Read-only, aggregate real-visitor ad startup timing for chosen publisher sites.
// Uses the same opt-in Analytics Engine dataset as the admin Performance page
// (no raw events, no visitor data). Prints, per site: whether observation is
// enabled, its sample rate, and p50/p75 of each metric per 6-hour window and
// device, so speed before and after a release can be compared.
// Usage: php field-ad-speed.php <app-path> <domain-or-site-key> [...]
chdir($argv[1]);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Site;
use App\Services\StaticDelivery\SecretReferenceResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$account = (string) (config('diagnostics.account_id') ?: config('static-delivery.cloudflare.account_id'));
$reference = config('diagnostics.api_token_reference') ?: config('static-delivery.cloudflare.api_token_reference');
$ready = preg_match('/^[a-f0-9]{32}$/iD', $account) === 1 && is_string($reference) && $reference !== '';
$token = null;
if ($ready) { try { $token = app(SecretReferenceResolver::class)->resolve($reference); } catch (Throwable) { $ready = false; } }
$out = ['analytics_ready' => $ready, 'sites' => []];

foreach (array_slice($argv, 2) as $input) {
    $input = strtolower(trim($input));
    if (! preg_match('/^[a-z0-9._-]{3,80}$/', $input)) continue;
    $site = Site::withoutGlobalScopes()->where('public_key', $input)->first()
        ?? Site::withoutGlobalScopes()->whereIn('primary_domain', [$input, 'www.'.$input, preg_replace('/^www\./', '', $input)])->first();
    if (! $site) {
        $id = DB::table('site_domains')->whereIn('domain', [$input, 'www.'.$input, preg_replace('/^www\./', '', $input)])->value('site_id');
        $site = $id ? Site::withoutGlobalScopes()->find($id) : null;
    }
    if (! $site) { $out['sites'][$input] = null; continue; }
    $key = (string) $site->public_key;
    $perf = $site->siteConfig?->observability_settings['performance'] ?? [];
    $row = ['site_key' => $key, 'domain' => $site->primary_domain, 'status' => $site->status instanceof BackedEnum ? $site->status->value : $site->status,
        'serving_mode' => $site->serving_mode instanceof BackedEnum ? $site->serving_mode->value : $site->serving_mode,
        'observation_enabled' => ($perf['enabled'] ?? false) === true, 'sample_bp' => $perf['sampleBp'] ?? null,
        'production_version' => $site->siteConfig?->production_version, 'windows' => null];
    if ($ready && preg_match('/^[A-Za-z0-9_-]{3,64}$/D', $key)) {
        $query = "SELECT toStartOfInterval(timestamp, INTERVAL '6' HOUR) AS window, if(blob2 = 'desktop', 'desktop', 'mobile') AS device, blob4 AS metric, "
            ."SUM(_sample_interval) AS samples, quantileExactWeighted(0.5)(double1, _sample_interval) AS p50_ms, quantileExactWeighted(0.75)(double1, _sample_interval) AS p75_ms "
            ."FROM horus_platform_diagnostics_v1 WHERE index1 = '".$key."' AND timestamp >= NOW() - INTERVAL '3' DAY "
            ."AND blob4 IN ('config', 'cloudflare_total', 'after_pass', 'first_ad', 'outcome:rendered', 'outcome:empty', 'outcome:incomplete', 'outcome:error') "
            ."GROUP BY window, device, metric ORDER BY window, device, metric LIMIT 1000";
        try {
            $response = Http::connectTimeout(2)->timeout(8)->withToken($token)->withBody($query, 'text/plain')
                ->post('https://api.cloudflare.com/client/v4/accounts/'.$account.'/analytics_engine/sql');
            $data = $response->successful() ? $response->json('data') : null;
            $row['windows'] = is_array($data) ? array_map(fn ($r) => [
                'window' => $r['window'] ?? null, 'device' => $r['device'] ?? null, 'metric' => $r['metric'] ?? null,
                'samples' => (int) round((float) ($r['samples'] ?? 0)),
                'p50' => is_numeric($r['p50_ms'] ?? null) ? (int) round((float) $r['p50_ms']) : null,
                'p75' => is_numeric($r['p75_ms'] ?? null) ? (int) round((float) $r['p75_ms']) : null,
            ], $data) : 'HTTP '.$response->status();
        } catch (Throwable $e) { $row['windows'] = 'ERROR '.class_basename($e); }
    }
    $out['sites'][$input] = $row;
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
