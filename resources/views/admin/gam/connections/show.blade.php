@extends('layouts.admin')
@section('title', $connection->name)
@section('heading', $connection->name)
@section('content')
<section class="hero">
    <div><p class="eyebrow">{{ $connection->type->value }}</p><h2>{{ $connection->network_code ?: 'Network code pending' }}</h2><p>{{ $connection->application_name }} · {{ $connection->driver }} · credential reference encrypted</p></div>
    <div class="status-row"><span class="pill">{{ $connection->health_status->value }}</span>@if($connection->is_primary)<span class="pill">Primary HORUS_GAM</span>@endif</div>
</section>

@if(! $connection->is_reporting_only)
<div class="status-row" style="margin:1rem 0">
    <a class="hm-button-secondary button-link" href="{{ route('admin.gam.connections.edit', $connection) }}">Edit</a>
    <form method="POST" action="{{ route('admin.gam.connections.test', $connection) }}">@csrf<button class="hm-button-primary">Test and synchronize</button></form>
    @if($connection->type === \App\Enums\GamConnectionType::HorusGam && ! $connection->is_primary)
    <form method="POST" action="{{ route('admin.gam.connections.primary', $connection) }}">@csrf<button class="hm-button-secondary">Make primary HORUS_GAM</button></form>
    @endif
</div>

@else
<p>This account is connected for website reports. To refresh access or add another account, open the website → Reports → Connect another Ad Manager account.</p>
@endif

<div class="metric-grid">
    <article><span class="muted">Assigned sites</span><strong class="metric">{{ $connection->sites_count }}</strong></article>
    <article><span class="muted">Accessible networks</span><strong class="metric">{{ $connection->networks->count() }}</strong></article>
    <article><span class="muted">Recent operations</span><strong class="metric">{{ $connection->operations->count() }}</strong></article>
    <article><span class="muted">Recent open errors</span><strong class="metric">{{ $connection->errors->count() }}</strong></article>
    <article><span class="muted">Last successful sync</span><strong class="metric-small">{{ $connection->last_successful_sync_at?->diffForHumans() ?? 'Never' }}</strong></article>
</div>

<article style="margin-top:1rem">
    @php
        $check = session('gam_readiness_'.$connection->id);
        $sunset = $soapFallbackVersion ? config('gam.soap.sunsets.'.$soapFallbackVersion) : null;
    @endphp
    <div class="section-heading"><h3>Google Ad Manager API readiness</h3>
        @if(auth()->user()->hasPermission('gam.connections.test') && $connection->is_enabled)
            <form method="POST" action="{{ route('admin.gam.connections.readiness', $connection) }}">@csrf<button class="hm-button-secondary">Check REST v1 access</button></form>
        @endif
    </div>
    <p class="muted">New SOAP clients close on {{ config('gam.soap.new_clients_cutoff') }}. @if($sunset)The selected SOAP version shuts down on {{ $sunset }}.@endif Legacy reporting and some inventory operations still use SOAP. This check only reads Google data.</p>
    @if($connection->is_enabled && auth()->user()->isHorusAdministrator() && auth()->user()->hasPermission('reporting.sources.manage') && auth()->user()->hasPermission('gam.connections.manage') && auth()->user()->hasPermission('gam.connections.test'))
        <form method="POST" action="{{ route('admin.gam.connections.parity', $connection) }}">
            @csrf
            <p>Compare yesterday’s site and video metrics in USD. The first run creates a hidden Google report. No balance or import changes.</p>
            <button type="submit" class="hm-button-secondary" name="mode" value="compare">Compare REST and SOAP</button>
        </form>
    @endif
    @if($check)
        <div role="status" class="event" style="display:block;overflow-wrap:anywhere">
            <strong>REST v1 · {{ $check['rest'] }}</strong>
            @if(isset($check['reports']) && auth()->user()->isHorusAdministrator() && auth()->user()->hasPermission('reporting.sources.manage'))
                @php($reports = $check['reports'])
                <p><strong>Interactive report list · {{ $reports['status'] }}</strong>
                    @if(isset($reports['count']))
                        · Available reports · {{ number_format($reports['count']) }}
                    @endif
                </p>
                @if($reports['status'] === 'EMPTY')
                    <p>Google returned an empty list. The connected account may need a shared Interactive report.</p>
                @elseif(in_array($reports['status'], ['PERMISSION_DENIED', 'SCOPE_REQUIRED', 'AUTHENTICATION'], true))
                    <p>Check the connected account’s report permissions in Ad Manager and its Google authorization.</p>
                @elseif($reports['status'] === 'NETWORK_MISMATCH')
                    <p>Google returned a report from another network. Verify the selected account before continuing.</p>
                @elseif($reports['status'] !== 'ACCESSIBLE')
                    <p>Report access could not be confirmed. Check again later.</p>
                @endif
                <p class="muted">This check lists reports only. It does not run reports or verify imported earnings.</p>
            @endif
            @if($check['rest'] === 'SERVICE_DISABLED')
                <p>Enable the Ad Manager API in the existing Google Cloud project behind these credentials.</p>
                @if(isset($check['project']) && auth()->user()->isHorusAdministrator() && auth()->user()->hasPermission('settings.manage') && auth()->user()->hasPermission('gam.connections.manage') && auth()->user()->hasPermission('reporting.sources.manage'))
                    <p><a href="https://console.cloud.google.com/apis/library/admanager.googleapis.com?project={{ $check['project'] }}" target="_blank" rel="noopener noreferrer">Open Ad Manager API for project {{ $check['project'] }}</a></p>
                    <p>Check <a href="https://console.cloud.google.com/home/dashboard?project={{ $check['project'] }}" target="_blank" rel="noopener noreferrer">Project info</a> first. The project number must be <strong>{{ $check['project'] }}</strong>. If Google selects another project, switch to an account with access to this number. Enable the API there and recheck access here.</p>
                @endif
            @elseif($check['rest'] !== 'READY')
                <p>Verify the network, API access and credential scope before migrating writes.</p>
            @elseif(is_array($check['apps'] ?? null))
                <p>Active apps · {{ $check['apps']['active'] }} &nbsp; Missing store link · {{ $check['apps']['unlinked'] }} &nbsp; Not yet approved · {{ $check['apps']['pending'] }}</p>
                @if($check['apps']['unlinked'] || $check['apps']['pending'])
                    <p>Open Inventory → Apps in Ad Manager. Match each listing by package or App Store ID before submitting for review.</p>
                @endif
            @elseif(isset($check['apps']))
                <p>App review status unavailable. Check Inventory → Apps in Ad Manager.</p>
            @endif
        </div>
    @endif
    <div class="section-heading"><div><h3>REST-first execution matrix</h3></div><span class="pill">SOAP {{ $soapFallbackVersion ?: 'not installed' }}@if (($soapOverrideState ?? 'NONE') === 'APPLIED') · rollback override @elseif (($soapOverrideState ?? 'NONE') === 'IGNORED') · stale override ignored @endif</span></div>
    <p class="muted">The transport is selected before each request. A failed REST write is never replayed through SOAP.</p>
    <div class="table-wrap"><table><thead><tr><th>Operation</th><th>Transport</th></tr></thead><tbody>
        @foreach($capabilityMatrix as $operation => $transport)<tr><td>{{ $operation }}</td><td><span class="pill">{{ $transport }}</span></td></tr>@endforeach
    </tbody></table></div>
</article>

<div class="split-grid">
@if(! $connection->is_reporting_only)
<article>
    <div class="section-heading"><div><h3>Assign this connection</h3></div></div>
    <form class="form-stack" method="POST" action="{{ route('admin.gam.connections.assign-site', $connection) }}">@csrf
        <label>Website<select class="hm-input" name="site_id" required>@foreach($sites as $site)<option value="{{ $site->id }}">{{ $site->display_name }} · {{ $site->primary_domain }} · {{ $site->serving_mode->value }}</option>@endforeach</select></label>
        <label>Reason<textarea class="hm-input" name="reason" rows="3" required>Assign selected GAM connection from Horus Media control plane.</textarea></label>
        <button class="hm-button-primary">Assign connection</button>
    </form>
    <div class="domain-card"><strong>Currently assigned</strong>@forelse($connection->sites as $site)<p><a class="text-link" href="{{ route('admin.sites.show', $site) }}">{{ $site->display_name }}</a> <span class="muted">{{ $site->primary_domain }}</span></p>@empty<p class="muted">No website is explicitly assigned.</p>@endforelse</div>
</article>

@endif
<article>
    <h3>Protected reference</h3>
    <dl><dt>Type</dt><dd>{{ $connection->credential?->credential_type?->value }}</dd><dt>Reference</dt><dd>[ENCRYPTED]</dd><dt>Client hint</dt><dd>{{ $connection->credential?->client_email_hint ?: $connection->credential?->oauth_client_id_hint ?: 'Not supplied' }}</dd><dt>Rotated</dt><dd>{{ $connection->credential?->rotated_at?->toDayDateTimeString() ?? 'Unknown' }}</dd><dt>Dry-run default</dt><dd>{{ $connection->dry_run_default ? 'Enabled' : 'Disabled' }}</dd></dl>
</article>
</div>

<div class="split-grid">
<article><h3>Network metadata</h3>@forelse($connection->networks as $network)<div class="event"><div><strong>{{ $network->display_name ?: $network->network_code }}</strong><br><span>{{ $network->currency_code }} · {{ $network->time_zone }}</span></div><span>{{ $network->is_current ? 'Current' : 'Accessible' }}</span></div>@empty<p class="muted">Run a connection test to synchronize networks.</p>@endforelse</article>
<article><h3>Verified capabilities</h3>@forelse($connection->permissions as $permission)<div class="event"><strong>{{ $permission->permission_name }}</strong><span>{{ $permission->status }}</span></div>@empty<p class="muted">No permission checks have been recorded.</p>@endforelse</article>
</div>

<article style="margin-top:1rem"><h3>Recent operations</h3><div class="table-wrap"><table><thead><tr><th>Operation</th><th>Service</th><th>Status</th><th>Dry-run</th><th>Attempts</th><th>Time</th></tr></thead><tbody>@forelse($connection->operations as $operation)<tr><td>{{ $operation->operation }}</td><td>{{ $operation->service }}.{{ $operation->method }}</td><td>{{ $operation->status->value }}</td><td>{{ $operation->dry_run ? 'Yes' : 'No' }}</td><td>{{ $operation->attempts }}</td><td>{{ $operation->created_at->diffForHumans() }}</td></tr>@empty<tr><td colspan="6" class="muted">No API operations recorded.</td></tr>@endforelse</tbody></table></div></article>

@if($connection->errors->isNotEmpty())<article class="danger-zone"><h3>Attention required</h3>@foreach($connection->errors as $error)<div class="event"><div><strong>{{ $error->category->value }} · {{ $error->code }}</strong><br><span>{{ $error->message }}</span></div><span>{{ $error->occurred_at->diffForHumans() }}</span></div>@endforeach</article>@endif
@endsection
