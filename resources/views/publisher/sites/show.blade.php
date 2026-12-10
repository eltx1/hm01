@extends('layouts.admin')
@section('title', $site->display_name)
@section('heading', $internal ? 'Site 360' : $site->display_name)
@section('content')
@if($internal)
@php
    $tabs = [
        ['label' => 'Overview', 'href' => '#overview'],
        ['label' => 'Monetization health', 'href' => '#monetization-health'],
        ['label' => 'Inventory & serving', 'href' => auth()->user()->hasPermission('inventory.view') ? '#inventory' : '#serving'],
        ['label' => 'Reports', 'href' => '#reporting', 'visible' => auth()->user()->hasPermission('reporting.sources.manage')],
        ['label' => 'Demand', 'href' => '#prebid'],
        ['label' => 'Compliance & health', 'href' => '#compliance'],
        ['label' => 'History', 'href' => '#history'],
    ];
    $productionVersion = $site->siteConfig?->versions?->where('environment', \App\Enums\ConfigEnvironment::Production)->sortByDesc('version')->first();
    $latestProbe = $site->syntheticProbeResults->sortByDesc('observed_at')->first();
    $moduleHealth = collect($monetization['modules'])->keyBy('key');
@endphp
<x-control-plane.workspace-tabs :items="$tabs" label="Site 360 sections" />

<section id="overview" class="hero workspace-section">
    <div>
        <p class="eyebrow">{{ $site->publisher->display_name }} · Website</p><h2>{{ $site->display_name }}</h2>
        <p>{{ $site->primary_domain }} · {{ $site->language }}/{{ $site->country }} · {{ $site->content_category }}</p>
        <div class="status-row"><x-status-badge :status="$site->status" /><x-status-badge :status="$site->serving_mode" /><x-status-badge :status="$monetization['overall']['status']" /></div>
        <a class="hm-button-secondary button-link" href="{{ route('admin.publishers.show', $site->publisher) }}">{{ __('Open Publisher 360') }}</a>
        @if(auth()->user()->hasPermission('demand.manage'))<a class="hm-button-primary button-link" href="{{ route('admin.demand.quick.manage', ['site' => $site->id]) }}">{{ __('Manage website ads') }}</a>@endif
    </div>
</section>

<section class="metric-grid" aria-label="Site summary">
    <article><p class="eyebrow">{{ __('Ad units') }}</p><strong class="metric">{{ $site->adUnits->count() }}</strong></article>
    <article><p class="eyebrow">{{ __('Placements') }}</p><strong class="metric">{{ $site->placements->count() }}</strong></article>
    <article><p class="eyebrow">{{ __('Authorized domains') }}</p><strong class="metric">{{ $site->domains->count() }}</strong></article>
    <article><p class="eyebrow">{{ __('Prebid mappings') }}</p><strong class="metric">{{ $site->bidderSiteMappings->count() }}</strong></article>
    <article><p class="eyebrow">{{ __('Native mappings') }}</p><strong class="metric">{{ $site->demandSites->count() }}</strong></article>
</section>

@include('publisher.monetization.site-health')
@include('publisher.privacy-readiness')
@include('publisher.sites.installation-check')

@if(auth()->user()->hasPermission('inventory.view'))
<article id="inventory" class="workspace-section">
    <div class="workspace-heading"><div><h2>{{ __('Ad units and placements') }}</h2></div><a class="hm-button-primary button-link" href="{{ route('admin.sites.inventory.index', $site) }}">{{ __('Manage inventory') }}</a></div>
    <div class="health-grid"><div><span class="muted">{{ __('Ad units') }}</span><strong class="metric-small">{{ $site->adUnits->count() }}</strong></div><div><span class="muted">{{ __('Placements') }}</span><strong class="metric-small">{{ $site->placements->count() }}</strong></div><div><span class="muted">{{ __('Estimated pageviews') }}</span><strong class="metric-small">{{ number_format($site->estimated_monthly_pageviews) }}</strong></div></div>
</article>
@endif

@include('admin.sites.publication-summary')
@include('admin.sites.serving-control-center')
@if(auth()->user()->hasPermission('reporting.sources.manage'))
    @include('admin.sites.gam-reporting')
    @include('admin.sites.gam-video-reporting')
@endif

<section id="serving" class="detail-grid workspace-section">
    <article>
        <h2>{{ __('One permanent loader') }}</h2>
        <p class="muted">{{ __('Install this once in your site-wide template so it loads on every page. It never needs to change when serving or demand settings change.') }}</p>
        <code class="installation-code">{{ $site->installationCode() }}</code>
        <x-site-tags-copy :site="$site" />
        <dl><dt>{{ __('Serving mode') }}</dt><dd>{{ $site->serving_mode->value }}</dd><dt>{{ __('Revenue share') }}</dt><dd>{{ $site->default_revenue_share_percent }}%</dd><dt>{{ __('Immediate pause') }}</dt><dd>{{ $site->siteConfig?->immediate_pause ? 'Enabled' : 'Disabled' }}</dd></dl>
    </article>
    <article>
        <h2>{{ __('Serving') }}</h2>
        @if(auth()->user()->hasPermission('sites.serving.manage'))
            <form method="POST" action="{{ route('admin.sites.serving-mode', $site) }}" class="form-stack">@csrf<label>{{ __('Serving mode') }}<select class="hm-input" name="serving_mode">@foreach(\App\Enums\ServingMode::cases() as $mode)<option value="{{ $mode->value }}" @selected($site->serving_mode === $mode)>{{ $mode->value }}</option>@endforeach</select></label><label>{{ __('Required reason') }}<input class="hm-input" name="reason" required></label><button class="hm-button-secondary">{{ __('Change serving mode') }}</button></form>
            <form method="POST" action="{{ route('admin.sites.revenue-share', $site) }}" class="form-stack">@csrf<label>{{ __('Revenue share percent') }}<input class="hm-input" type="number" min="0" max="100" step=".01" name="revenue_share_percent" value="{{ $site->default_revenue_share_percent }}" required></label><label>{{ __('Required reason') }}<input class="hm-input" name="reason" required></label><button class="hm-button-secondary">{{ __('Change revenue share') }}</button></form>
            <form method="POST" action="{{ route('admin.sites.emergency-pause', $site) }}" class="form-stack danger-zone">@csrf<label>{{ __('Emergency reason') }}<input class="hm-input" name="reason" required></label><button class="hm-button-danger">{{ __('Emergency pause') }}</button></form>
        @else<p class="muted">{{ __('Your role has read-only serving access.') }}</p>@endif
    </article>
</section>

<article id="gam" class="workspace-section">
    <div class="workspace-heading"><div><h2>{{ __('GAM routing') }}</h2></div>@if($site->gamConnection && auth()->user()->hasPermission('gam.connections.view'))<a class="section-anchor" href="{{ route('admin.gam.connections.show', $site->gamConnection) }}">{{ __('Connection details') }}</a>@endif</div>
    @if($site->gamConnection)
        <div class="compact-row"><div><strong>{{ $site->gamConnection->name }}</strong><p>Network {{ $site->gamConnection->network_code }} · {{ $site->gamConnection->driver }}</p></div><x-status-badge :status="$site->gamConnection->health_status" /></div>
    @else
        <p class="muted">{{ __('When the site is activated it uses the primary Horus GAM connection. Monetization diagnostics above show the connection in use.') }}</p>
    @endif
</article>

<article id="prebid" class="workspace-section">
    <div class="workspace-heading"><div><h2>{{ __('Prebid') }}</h2></div>@if(auth()->user()->hasPermission('inventory.view'))<a class="section-anchor" href="{{ route('admin.sites.prebid.index', $site) }}">{{ __('Manage Prebid') }}</a>@endif</div>
    <div class="compact-row"><div><strong>{{ $site->prebid_enabled ? 'Enabled for this website' : 'Disabled for this website' }}</strong><p>{{ $site->bidderSiteMappings->where('enabled', true)->count() }} enabled bidder mappings; line-item setup remains centrally managed.</p></div><x-status-badge :status="$moduleHealth['prebid']['status']" /></div>
    @foreach($site->bidderSiteMappings as $mapping)<div class="compact-row"><div><strong>{{ $mapping->account->bidder->display_name ?? $mapping->account->name }}</strong><p>{{ $mapping->account->name }} · sequence {{ $mapping->sequence }}</p></div><x-status-badge :status="$mapping->enabled ? 'ACTIVE' : 'DISABLED'" /></div>@endforeach
</article>

<article id="native-demand" class="workspace-section">
    <div class="workspace-heading"><div><h2>{{ __('Direct Monetization') }}</h2></div></div>
    <div class="compact-row"><div><strong>{{ $site->native_demand_enabled ? 'Enabled for this website' : 'Disabled for this website' }}</strong><p>{{ $site->demandSites->where('is_enabled', true)->count() }} active mappings.</p></div><x-status-badge :status="$moduleHealth['native']['status']" /></div>
    @foreach($site->demandSites as $mapping)<div class="compact-row"><div><strong>{{ $mapping->account->network->name ?? $mapping->account->name }}</strong><p>{{ $mapping->account->name }} · {{ $mapping->integration_mode->value }} · sync {{ $mapping->sync_status->value }}</p></div><x-status-badge :status="$mapping->approval_status" /></div>@endforeach
</article>

<article id="configuration" class="workspace-section">
    <div class="workspace-heading"><div><h2>{{ __('Configuration') }}</h2></div>@if(auth()->user()->hasPermission('inventory.view'))<a class="section-anchor" href="{{ route('admin.sites.inventory.index', $site) }}#configuration">{{ __('Manage configuration') }}</a>@endif</div>
    <div class="health-grid"><div><span class="muted">{{ __('Configuration state') }}</span><strong>{{ $site->siteConfig?->status ?: 'Not created' }}</strong></div><div><span class="muted">{{ __('Production version') }}</span><strong>{{ $productionVersion?->version ?: 'Not published' }}</strong></div><div><span class="muted">{{ __('Delivery') }}</span><x-status-badge :status="$productionVersion?->deliveryItem?->status?->value ?: 'PENDING'" /></div></div>
</article>

<article id="compliance" class="workspace-section">
    <div class="workspace-heading"><div><h2>{{ __('Compliance') }}</h2></div></div>
    <p class="muted">Domain ownership and supply-chain evidence are managed together. @if(auth()->user()->hasPermission('supply_chain.ads_txt.view'))<a class="section-anchor" href="{{ route('admin.compliance.ads-txt.show', $site) }}">{{ __('Open the Ads.txt Compliance Center') }}</a>@endif</p>
    @foreach($site->domains as $domain)
        <div class="domain-card"><div class="compact-row"><div><strong>{{ $domain->domain }}</strong><p>{{ $domain->is_primary ? 'Primary authorized domain' : 'Authorized domain' }}</p></div><x-status-badge :status="$domain->verification_status" /></div>
        @if(auth()->user()->hasPermission('sites.review'))<form method="POST" action="{{ route('admin.sites.domains.manual-verify', [$site, $domain]) }}" class="inline-form">@csrf<input class="hm-input" name="reason" aria-label="Manual verification evidence" placeholder="{{ __('Manual verification evidence/reason') }}" required><button class="hm-button-secondary">{{ __('Verify manually') }}</button></form>@endif</div>
    @endforeach
</article>

<article id="health" class="workspace-section">
    <div class="workspace-heading"><div><h2>{{ __('Health') }}</h2></div>@if(auth()->user()->hasPermission('operations.view'))<a class="section-anchor" href="{{ route('admin.operations.index') }}">{{ __('Operations') }}</a>@endif</div>
    <div class="health-grid"><div><span class="muted">{{ __('Latest synthetic probe') }}</span><x-status-badge :status="$latestProbe?->status ?: 'UNKNOWN'" /><small>{{ $latestProbe?->observed_at ?: 'No probe recorded' }}</small></div><div><span class="muted">{{ __('GAM connection') }}</span><x-status-badge :status="$monetization['diagnostics']['gam_health'] ?: 'UNKNOWN'" /><small>{{ __('Persisted health only') }}</small></div><div><span class="muted">{{ __('Static delivery') }}</span><x-status-badge :status="$monetization['diagnostics']['static_delivery_status'] ?: 'PENDING'" /><small>Production v{{ $monetization['diagnostics']['production_config_version'] ?: '—' }}</small></div></div>
</article>

<section id="history" class="detail-grid workspace-section">
    <article>
        <h2>{{ __('Status and serving history') }}</h2>
        @foreach($site->statusHistory->sortByDesc('created_at') as $item)<div class="event"><strong>{{ $item->previous_status?->value ?? 'CREATED' }} → {{ $item->new_status->value }}</strong><span>{{ $item->created_at }} · {{ $item->reason }}</span></div>@endforeach
        @foreach($site->servingModeChanges->sortByDesc('created_at') as $item)<div class="event"><strong>{{ $item->previous_mode?->value ?? 'NONE' }} → {{ $item->new_mode->value }}</strong><span>{{ $item->created_at }} · {{ $item->reason }}</span></div>@endforeach
    </article>
    <article>
        <h2>{{ __('Decision and lifecycle actions') }}</h2>
        @if(($gamApproval->status ?? '') === 'COMPLETE')
            <p>Google Ad Manager {{ $gamApproval->network_code }} · {{ $gamApproval->inventory['site_url'] }} · {{ $gamApproval->inventory['site_status'] }} {{ __('at setup') }}</p>
        @endif
        @if(auth()->user()->hasPermission('sites.review'))
            @if($site->status === \App\Enums\SiteStatus::Draft && auth()->user()->hasRole(\App\Enums\RoleName::SuperAdmin->value))
                <form method="POST" action="{{ route('admin.sites.force-activate', $site) }}" class="form-stack danger-zone">
                    @csrf
                    <p class="muted"><strong>{{ __('Super Admin override.') }}</strong> {{ __('This bypasses the activation ads.txt gate while preserving the full DRAFT → PENDING_REVIEW → APPROVED → ACTIVE audit trail.') }}</p>
                    <label>{{ __('Required override reason') }}<textarea class="hm-input" name="reason" required maxlength="2000" placeholder="{{ __('Why is immediate activation authorized?') }}"></textarea></label>
                    <label><input type="checkbox" name="confirmation" value="1" required> {{ __('I confirm that I am intentionally bypassing the normal ads.txt activation verification for this website.') }}</label>
                    <button class="hm-button-danger">{{ __('Force Approve & Activate') }}</button>
                </form>
            @elseif($site->status === \App\Enums\SiteStatus::PendingReview)
                @if($gamApproval ?? null)
                    <p role="status">GAM {{ $gamApproval->network_code }} · {{ $gamApproval->status }} @if($gamApproval->error) — {{ $gamApproval->error }} @endif</p>
                @endif
                <form method="POST" action="{{ route('admin.sites.approve', $site) }}" class="form-stack">
                    @csrf
                    @if(\App\Services\Sites\SiteGamApprovalService::authorized(auth()->user()) && $reportingGamConnections->isNotEmpty())
                        <label>{{ __('Google Ad Manager network') }}
                            <select class="hm-input" name="gam_connection_id" required>
                                <option value="" disabled @selected(empty($gamApproval) && !old('gam_connection_id'))>{{ __('Choose a network or manual approval') }}</option>
                                <option value="manual">{{ __('Manual approval') }}</option>
                                @foreach($reportingGamConnections as $network)
                                    <option value="{{ $network->id }}" @selected(old('gam_connection_id', $gamApproval->gam_connection_id ?? null) === $network->id)>{{ $network->name }} · {{ $network->network_code }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    <label>{{ __('Publisher message') }}<textarea class="hm-input" name="publisher_message"></textarea></label>
                    <label>{{ __('Internal reason') }}<textarea class="hm-input" name="internal_reason"></textarea></label>
                    <button class="hm-button-primary">{{ __('Approve & activate website') }}</button>
                </form>
                <form method="POST" action="{{ route('admin.sites.reject', $site) }}" class="form-stack danger-zone">@csrf<label>{{ __('Publisher explanation') }}<textarea class="hm-input" name="publisher_message" required></textarea></label><label>{{ __('Internal reason') }}<textarea class="hm-input" name="internal_reason" required></textarea></label><button class="hm-button-danger">{{ __('Reject website') }}</button></form>
            @elseif($site->status === \App\Enums\SiteStatus::Approved)
                <form method="POST" action="{{ route('admin.sites.activate', $site) }}" class="inline-form">@csrf<input class="hm-input" name="reason" aria-label="{{ __('Activation note') }}" placeholder="{{ __('Activation note') }}"><button class="hm-button-primary">{{ __('Activate legacy approved website') }}</button></form>
                <form method="POST" action="{{ route('admin.sites.suspend', $site) }}" class="inline-form danger-zone">@csrf<input class="hm-input" name="reason" aria-label="Suspension reason" placeholder="{{ __('Required reason') }}" required><button class="hm-button-danger">{{ __('Suspend') }}</button></form>
            @elseif($site->status === \App\Enums\SiteStatus::Active)
                <form method="POST" action="{{ route('admin.sites.suspend', $site) }}" class="inline-form danger-zone">@csrf<input class="hm-input" name="reason" aria-label="Suspension reason" placeholder="{{ __('Required reason') }}" required><button class="hm-button-danger">{{ __('Suspend') }}</button></form>
            @elseif($site->status === \App\Enums\SiteStatus::Suspended)
                <form method="POST" action="{{ route('admin.sites.reactivate', $site) }}" class="inline-form">@csrf<input class="hm-input" name="reason" aria-label="Reactivation reason" placeholder="{{ __('Required reason') }}" required><button class="hm-button-primary">{{ __('Reactivate') }}</button></form>
            @endif
            @if(in_array($site->status, [\App\Enums\SiteStatus::Approved, \App\Enums\SiteStatus::Active, \App\Enums\SiteStatus::Suspended, \App\Enums\SiteStatus::Rejected], true))<form method="POST" action="{{ route('admin.sites.archive', $site) }}" class="inline-form danger-zone">@csrf<input class="hm-input" name="reason" aria-label="{{ __('Archive reason') }}" placeholder="{{ __('Archive reason') }}" required><button class="hm-button-danger">{{ __('Archive website') }}</button></form>@endif
        @endif
    </article>
</section>

@if(auth()->user()->hasPermission('sites.review'))
<article class="workspace-section"><h2>{{ __('Internal notes') }}</h2><form method="POST" action="{{ route('admin.sites.notes.store', $site) }}" class="inline-form">@csrf<textarea class="hm-input" name="note" aria-label="Internal note" placeholder="{{ __('Horus Media only') }}" required></textarea><button class="hm-button-secondary">{{ __('Add note') }}</button></form>@foreach($site->notes->sortByDesc('created_at') as $note)<div class="event"><p>{{ $note->note }}</p><span>{{ $note->created_at }}</span></div>@endforeach</article>
@endif

@if(auth()->user()->hasPermission('audit.view'))
<article class="workspace-section"><h2>{{ __('Site audit events') }}</h2>@forelse($auditEvents as $event)<div class="event"><strong>{{ str($event->event)->replace('.', ' ')->label() }}</strong><span>{{ $event->created_at }}</span></div>@empty<p class="muted">{{ __('No site-specific audit events.') }}</p>@endforelse</article>
@endif

@else
<x-control-plane.workspace-tabs :items="[
    ['label' => 'Overview', 'href' => '#website-overview'],
    ['label' => 'Reports', 'href' => '#website-reports', 'visible' => $adFormats !== null],
    ['label' => 'Monetization', 'href' => '#monetization-health'],
    ['label' => 'Ads.txt', 'href' => '#ads-txt-setup', 'visible' => auth()->user()->hasPermission('publisher.ads_txt.view')],
    ['label' => 'Installation', 'href' => '#site-installation'],
    ['label' => 'Privacy', 'href' => '#privacy-readiness'],
    ['label' => 'Ad codes', 'href' => '#responsive-display-codes'],
]" label="Website sections" />

<section id="website-overview" class="hero workspace-section">
    <div><p class="eyebrow">{{ __('Publisher website') }}</p><h2>{{ $site->display_name }}</h2><p>{{ $site->primary_domain }}</p><div class="status-row"><x-status-badge :status="$site->status" /><x-status-badge :status="$monetization['overall']['status']" /></div>@if(auth()->user()->hasPermission('sites.manage'))<a class="hm-button-secondary button-link" href="{{ route('publisher.sites.edit', $site) }}">{{ __('Edit website') }}</a>@endif</div>
</section>

<article class="workspace-section" aria-labelledby="setup-next-action-title">
    <p class="eyebrow">{{ __('Current website step') }}</p><h2 id="setup-next-action-title">{{ __($setupGuidance['title']) }}</h2>
    <p>{{ __($setupGuidance['detail']) }}</p><p class="muted">{{ __('Responsible team:') }} {{ __($setupGuidance['owner']) }}</p>
    @if($setupGuidance['target'] && ($setupGuidance['target'] !== '#ads-txt-setup' || auth()->user()->hasPermission('publisher.ads_txt.view')))
        <a class="section-anchor" href="{{ $setupGuidance['target'] }}">{{ __('Open the relevant website section') }}</a>
    @endif
</article>
@if($adFormats !== null)
<section id="website-reports" class="workspace-section reports-page publisher-reports" aria-labelledby="website-reports-heading">
    <div class="workspace-heading"><div><p class="eyebrow">{{ $site->primary_domain }} · Reports</p><h2 id="website-reports-heading">{{ __('Earnings by ad format') }}</h2></div>
        <a class="hm-button-secondary" href="{{ route('publisher.reporting.index', ['from' => $adFormats['from'], 'to' => $adFormats['to']]) }}">{{ __('All reports') }}</a></div>
    <x-publisher-report-period :from="$adFormats['from']" :to="$adFormats['to']" :metrics="$adFormatMetrics" anchor="website-reports" form-id="website-report-filter" />
    @if($adFormats['available'])
        <p class="publisher-earnings-value ad-format-site-total"><span>{{ $adFormats['currency'] }}</span> {{ \App\Support\Money::formatMinor((int) $adFormats['totals']['earnings_minor']) }} <small class="muted">this website, selected period @if($previousAdFormats && $previousAdFormats['available'])· <x-report-delta metric="earnings_minor" :current="$adFormats['totals']['earnings_minor']" :previous="$previousAdFormats['totals']['earnings_minor']" :period="$previousPeriod" /> vs previous period @endif</small></p>
    @endif
    <x-report-ad-format-breakdown :breakdown="$adFormats" :metrics="$adFormatMetrics" :publisher="true" :compact="true" :previous="$previousAdFormats" :period="$previousPeriod"
        :full-url="route('publisher.reporting.ad-formats', ['site' => $site->id, 'from' => $adFormats['from'], 'to' => $adFormats['to']])" />
    <x-report-ad-format-opportunities :opportunities="$opportunities" :currency="$adFormats['currency']" :publisher="true" />
</section>
@endif
@include('publisher.monetization.site-health')
@include('publisher.privacy-readiness')
@include('publisher.sites.installation-check')

@if(auth()->user()->hasPermission('publisher.ads_txt.view'))
<article id="ads-txt-setup" class="workspace-section publisher-ads-installation">
    <div class="workspace-heading">
        <div><h2>{{ __('Copy the complete ads.txt block') }}</h2></div>
        <div class="status-row"><span class="status">{{ count($adsTxtInstallation['records']) }} records</span><button class="hm-button-primary" type="button" data-copy-target="site-ads-txt-installation">{{ __('Copy all') }}</button></div>
    </div>
    <p>{{ __('Add every line below to') }} <code>{{ $adsTxtInstallation['ads_txt_url'] }}</code> {{ __('in one update. Only the two Horus DIRECT lines (HMP and HMS) are needed to verify ownership.') }}</p>
    @if($adsTxtInstallation['available'])
        <pre id="site-ads-txt-installation" class="compliance-code">{{ $adsTxtInstallation['content'] }}</pre>
        <div class="core-verification-note"><strong>{{ __('Verification checks these two core records only') }}</strong>@foreach($adsTxtInstallation['core_records'] as $record)<code>{{ $record }}</code>@endforeach</div>
        @php($primaryDomain = $site->domains->firstWhere('is_primary', true))
        @if($primaryDomain && auth()->user()->hasPermission('sites.manage'))
            <form method="POST" action="{{ route('publisher.sites.domains.verify', [$site, $primaryDomain]) }}" class="wizard-actions">@csrf<input type="hidden" name="method" value="ADS_TXT"><span class="muted">A successful check submits the website for review automatically. Status: {{ $primaryDomain->verification_status }}</span><button class="hm-button-secondary">{{ __('Verify ads.txt & submit') }}</button></form>
        @endif
    @else
        <div class="notice">{{ __('Horus seller IDs are being prepared. Refresh this page shortly or contact your account team.') }}</div>
    @endif
    <a class="text-link" href="{{ route('publisher.ads-txt.index') }}">{{ __('Open detailed compliance') }}</a>
</article>
@endif
<section id="site-installation" class="detail-grid workspace-section">
    <article><h2>{{ __('Account details') }}</h2><dl><dt>{{ __('Language / country') }}</dt><dd>{{ $site->language }} / {{ $site->country }}</dd><dt>{{ __('Category') }}</dt><dd>{{ $site->content_category }}</dd><dt>{{ __('Monthly pageviews / users') }}</dt><dd>{{ number_format($site->estimated_monthly_pageviews) }} / {{ number_format($site->estimated_monthly_users) }}</dd></dl></article>
    <article><h2>{{ __('One loader') }}</h2><p class="muted">{{ __('Install this once in your site-wide template so it loads on every page. It never needs to change when serving or demand settings change.') }}</p><code class="installation-code">{{ $site->installationCode() }}</code><p>{{ __('Installation status:') }} <strong>{{ $site->status === \App\Enums\SiteStatus::Active ? 'Active' : 'Configuration pending' }}</strong></p></article>
</section>
<article id="domain-verification" class="workspace-section"><div class="section-heading"><div><h2>{{ __('Ownership verification') }}</h2></div></div>
    @foreach($site->domains as $domain)<div class="domain-card"><div class="compact-row"><div><strong>{{ $domain->domain }}</strong><p>{{ $domain->is_primary ? 'Primary authorized domain' : 'Authorized domain' }}</p></div><x-status-badge :status="$domain->verification_status" /></div><p class="muted">{{ __('Ownership is verified from the two Horus DIRECT records in this domain\'s live ads.txt file.') }}</p>@if(auth()->user()->hasPermission('sites.manage'))<form method="POST" action="{{ route('publisher.sites.domains.verify', [$site, $domain]) }}" class="inline-form">@csrf<input type="hidden" name="method" value="ADS_TXT"><button class="hm-button-secondary">{{ __('Verify ads.txt') }}</button></form>@endif</div>@endforeach
    @if(auth()->user()->hasPermission('sites.manage'))<form method="POST" action="{{ route('publisher.sites.domains.store', $site) }}" class="inline-form">@csrf<input class="hm-input" name="domain" aria-label="Additional authorized domain" placeholder="{{ __('additional.example.com') }}" required><button class="hm-button-secondary">{{ __('Add authorized domain') }}</button></form>@endif
</article>
<article id="review-status" class="workspace-section"><h2>{{ __('Submission status') }}</h2>@forelse($site->reviews->sortByDesc('created_at') as $review)<div class="event"><div><strong>{{ $review->decision }}</strong><p>{{ $review->publisher_message }}</p></div><span>{{ $review->created_at }}</span></div>@empty<p class="muted">{{ __('Waiting for successful ads.txt verification; submission is automatic.') }}</p>@endforelse</article>
@endif
@if(! $site->placements->contains(fn ($placement) => data_get($placement->metadata, 'responsive_bundle') === 'v1'))
    <section id="responsive-display-codes" class="workspace-section" aria-label="Responsive display installation codes">
        <div class="workspace-heading"><div><h2>{{ __('Responsive Display codes') }}</h2></div></div>
        <x-empty-state title="{{ __('No Responsive Display codes yet') }}" description="When Horus enables Responsive Display for this website, the publisher-ready placement codes will appear here. Your permanent Horus Loader does not need to change." />
    </section>
@endif
<x-responsive-bundle-codes :site="$site" />
<x-video-placement-codes :site="$site" />
@endsection
