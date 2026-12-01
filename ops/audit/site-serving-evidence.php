<?php
// Read-only, aggregate evidence for one site's ad serving. No writes, no
// secrets, no raw events: site state, authorized domains, published config
// hostnames, and daily/hourly request/impression totals from stored reports.
chdir($argv[1]);
$publicKey = (string) ($argv[2] ?? '');
if (! preg_match('/^[A-Za-z0-9_-]{3,64}$/', $publicKey)) { fwrite(STDERR, "invalid site key\n"); exit(2); }
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$site = App\Models\Site::withoutGlobalScopes()->where('public_key', $publicKey)->first();
if (! $site) { echo json_encode(['site' => null]).PHP_EOL; exit(0); }
$value = fn ($v) => $v instanceof BackedEnum ? $v->value : $v;
$out = ['site' => [
    'status' => $value($site->status), 'serving_mode' => $value($site->serving_mode), 'primary_domain' => $site->primary_domain,
    'created_at' => (string) $site->created_at, 'approved_at' => (string) ($site->approved_at ?? ''), 'gam_network' => $site->current_gam_network_code,
]];
$out['domains'] = DB::table('site_domains')->where('site_id', $site->id)->get(['domain', 'is_primary', 'verification_status'])->all();
$latest = $site->configVersions()->where('environment', 'production')->orderByDesc('version')->first();
$out['latest_config'] = $latest ? ['version' => $latest->version, 'created_at' => (string) $latest->created_at,
    'allowedHostnames' => data_get($latest->payload, 'allowedHostnames'), 'servingMode' => data_get($latest->payload, 'servingMode')] : null;
$since = now()->subDays(14)->toDateString();
$metrics = 'SUM(r.ad_requests) ad_requests, SUM(r.matched_requests) matched, SUM(r.unfilled_requests) unfilled, SUM(r.impressions) impressions, SUM(r.clicks) clicks';
$out['daily'] = DB::table('daily_reports as r')->join('report_dimensions as d', 'd.id', '=', 'r.report_dimension_id')
    ->where('d.site_id', $site->id)->where('r.report_date', '>=', $since)
    ->groupBy('r.report_date')->orderBy('r.report_date')->selectRaw("r.report_date, $metrics")->get()->all();
$out['hourly_last_48h'] = DB::table('hourly_reports as r')->join('report_dimensions as d', 'd.id', '=', 'r.report_dimension_id')
    ->where('d.site_id', $site->id)->where('r.report_date', '>=', now()->subDays(2)->toDateString())
    ->groupBy('r.report_date', 'r.report_hour')->orderBy('r.report_date')->orderBy('r.report_hour')
    ->selectRaw("r.report_date, r.report_hour, $metrics")->get()->all();
$out['gam_unfilled'] = DB::table('site_gam_unfilled_reports as u')->join('site_gam_report_bindings as b', 'b.id', '=', 'u.site_gam_report_binding_id')
    ->where('b.site_id', $site->id)->where('u.report_date', '>=', $since)
    ->groupBy('u.report_date')->orderBy('u.report_date')->selectRaw('u.report_date, SUM(u.unfilled_impressions) unfilled_impressions')->get()->all();
$out['report_bindings'] = DB::table('site_gam_report_bindings')->where('site_id', $site->id)->count();
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
