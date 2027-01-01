@extends('layouts.admin')
@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@php
    $currency = $home['currency'] ?? ($reporting['currency'] ?? 'USD');
    $money = fn (int $minor): string => \App\Support\Money::display($minor, $currency);
    $canFinance = auth()->user()->hasPermission('finance.operations.view');
@endphp
@section('heading-actions')
    @if(auth()->user()->hasPermission('reporting.admin.view'))<a class="hm-button-secondary" href="{{ route('admin.reporting.index', $home ? ['from' => $home['from'], 'to' => $home['to']] : []) }}"><x-ui-icon name="chart" />Reports</a>@endif
    @if($canFinance)<a class="hm-button-secondary" href="{{ route('admin.finance.monthly-payouts') }}"><x-ui-icon name="wallet" />Monthly payouts</a>@endif
@endsection
@section('content')
<div class="workspace-dashboard workspace-dashboard-admin">

<nav class="command-page-nav" aria-label="{{ __('On this dashboard') }}">
    @if($home)<a href="#dashboard-performance"><x-ui-icon name="chart" />{{ __('Performance') }}</a>@endif
    <a href="#dashboard-settlement"><x-ui-icon name="wallet" />{{ __('Payments') }}</a>
    @if($home && $home['publishers'] !== [])<a href="#dashboard-publishers"><x-ui-icon name="users" />Publishers</a>@endif
</nav>

<div class="dashboard-command-grid{{ $home ? '' : ' command-without-metrics' }}">
@if($home)
    <section class="dashboard-performance command-metrics" id="dashboard-performance" tabindex="-1" aria-labelledby="dashboard-performance-heading">
    <x-dashboard-report-scope :home="$home" heading="Network performance" description="Daily ledger before approved adjustments; not a payout balance." />
    <div class="stat-strip dashboard-kpis">
        <div class="stat dashboard-kpi-lead">
            <div class="dashboard-amount">
                <span class="stat-label">Gross revenue · 30 days</span>
                <strong class="stat-value is-money"><bdi>{{ $home['available'] ? $money($home['gross_minor']) : '—' }}</bdi></strong>
                <span class="stat-foot"><x-delta :change="$home['gross_change']" />@if($home['gross_change'] !== null) vs previous 30 days @elseif($home['has_estimates']) Includes estimates @endif</span>
            </div>
            <x-reporting-days :series="$home['series']" />
        </div>
        @if($showInternalMargin)
            <div class="stat">
                <span class="stat-label">Horus commission</span>
                <strong class="stat-value is-money"><bdi>{{ $home['available'] ? $money($home['horus_minor']) : '—' }}</bdi></strong>
                <span class="stat-foot"><x-delta :change="$home['horus_change']" />@if($home['gross_minor'] > 0) {{ number_format($home['horus_minor'] * 100 / $home['gross_minor'], 1) }}% of gross @endif</span>
            </div>
        @endif
        <div class="stat">
            <span class="stat-label">Publisher earnings</span>
            <strong class="stat-value"><bdi>{{ $home['available'] ? $money($home['publisher_minor']) : '—' }}</bdi></strong>
            <span class="stat-foot"><x-delta :change="$home['publisher_change']" /></span>
        </div>
        <div class="stat">
            <span class="stat-label">Impressions</span>
            <strong class="stat-value">{{ $home['impressions'] === null ? '—' : \App\Support\Money::compactCount($home['impressions']) }}</strong>
            <span class="stat-foot"><x-delta :change="$home['impressions_change']" />@if($home['ecpm_minor'] !== null) {{ $money($home['ecpm_minor']) }} eCPM @elseif($home['impressions'] === null) Not reported by every source @endif</span>
        </div>
    </div>
    </section>
@endif

<div class="command-operator-rail">
@if($actionItems !== [])
    <section class="overview-alerts dashboard-attention command-attention" aria-labelledby="dashboard-attention-heading">
        <h2 id="dashboard-attention-heading">Needs your attention</h2>
        @foreach($actionItems as $item)
            <a @class(['overview-alert', 'is-danger' => $item['severity'] === 'danger']) href="{{ route($item['route'], $item['parameters']) }}">
                <x-ui-icon name="info" />
                <span><strong>{{ $item['count'] }} · {{ $item['label'] }}</strong><small>{{ $item['description'] }}</small></span>
                <b>Review</b>
            </a>
        @endforeach
    </section>
@else
    <section class="command-attention command-attention-clear overview-card" aria-labelledby="dashboard-attention-heading">
        <div class="overview-card-header"><h2 id="dashboard-attention-heading">Action Center</h2></div>
        <p class="overview-clear dashboard-all-clear"><x-ui-icon name="check-circle" /> Nothing needs your attention.</p>
    </section>
@endif

<article class="overview-card command-settlement" id="dashboard-settlement" tabindex="-1" aria-label="Platform summary">
        <div class="overview-card-header"><h2>This month</h2><p>Finalized only</p></div>
        @if($reporting)<p class="dashboard-detail-scope"><time datetime="{{ $reporting['from']->toDateString() }}">{{ $reporting['from']->format('j M Y') }}</time><span aria-hidden="true"> – </span><span class="sr-only">to</span><time datetime="{{ $reporting['to']->toDateString() }}">{{ $reporting['to']->format('j M Y') }}</time></p>@endif
        <dl class="kv-list">
            @if($reporting)
                <div><dt>Gross revenue · {{ $reporting['currency'] }}</dt><dd class="kv-value">{{ \App\Support\Money::display((int) $reporting['gross_revenue_minor'], $reporting['currency']) }}</dd></div>
                @if($showInternalMargin)<div><dt>Horus margin · {{ $reporting['currency'] }}</dt><dd class="kv-value is-money">{{ \App\Support\Money::display((int) $reporting['horus_margin_minor'], $reporting['currency']) }}</dd></div>@endif
                <div><dt>Managed impressions</dt><dd class="kv-value">{{ \App\Services\Reporting\PerformanceMetrics::display('impressions', $reporting['managed_impressions']) }}</dd></div>
            @endif
        </dl>
        @if($reporting)
            <div class="dashboard-settlement">
                <span>Publisher payable · {{ $reporting['currency'] }}<small>Outstanding on latest statements, not limited to this month</small></span>
                <strong class="is-money"><bdi>{{ \App\Support\Money::display((int) $reporting['outstanding_publisher_payments_minor'], $reporting['currency']) }}</bdi></strong>
            </div>
        @endif
        <h3 class="dashboard-ops-heading">Network totals</h3>
        <dl class="kv-list">
            @if($totalPublishers !== null)<div><dt>Total publishers</dt><dd class="kv-value"><a href="{{ route('admin.publishers.index') }}">{{ number_format($totalPublishers) }}</a></dd></div>@endif
            @if($totalWebsites !== null)<div><dt>Total websites</dt><dd class="kv-value"><a href="{{ route('admin.sites.index') }}">{{ number_format($totalWebsites) }}</a></dd></div>@endif
            @if($totalAdvertisers !== null)<div><dt>Total advertisers</dt><dd class="kv-value">{{ number_format($totalAdvertisers) }}</dd></div>@endif
            @if($activeCampaigns !== null)<div><dt>Scheduled, active or paused campaigns</dt><dd class="kv-value">{{ number_format($activeCampaigns) }}</dd></div>@endif
        </dl>
        @if($aiSettings)
            @php($aiConnection = $aiConnections->get($aiSettings->active_provider))
            <a class="kv-row-link" href="{{ route('admin.thoth.settings') }}"><span>THOTH AI Control Center</span><x-status-badge :status="$aiSettings->enabled && $aiConnection?->isReady() ? 'READY' : 'SETUP REQUIRED'" /></a>
        @endif
    </article>
</div>

@if($home)
        <article class="overview-card command-trend" id="dashboard-trend" tabindex="-1" aria-labelledby="revenue-chart-heading">
            <div class="overview-card-header">
                <h2 id="revenue-chart-heading">Daily revenue</h2>
                <p>Gross · {{ $currency }} · same 30-day period</p>
            </div>
            @if($home['available'])
                <x-earnings-chart :series="$home['series']" :currency="$currency" label="Daily gross revenue" />
                <p class="chart-note">From the daily ledger. Approved adjustments are applied in Reports and statements.</p>
            @else
                <x-empty-state title="No revenue yet" description="Daily revenue appears here once report imports complete." />
            @endif
        </article>
    @endif


</div>

@if($home && $home['publishers'] !== [])
    <article class="overview-card workspace-section" id="dashboard-publishers" tabindex="-1" aria-labelledby="top-publishers-heading">
        <div class="overview-card-header">
            <h2 id="top-publishers-heading">Top publishers</h2>
            <p>Last 30 days · {{ $currency }} @if(auth()->user()->hasPermission('publishers.view')) · <a class="section-anchor" href="{{ route('admin.publishers.index') }}">All publishers</a>@endif</p>
        </div>
        <p class="dashboard-table-hint muted" id="dashboard-table-hint">{{ __('Scroll the table sideways to see all columns.') }}</p>
        <div class="table-wrap" role="region" aria-describedby="dashboard-table-hint" aria-label="Top publishers" tabindex="0">
            <table class="overview-table dashboard-data-table">
                <thead><tr>
                    <th scope="col">Publisher</th>
                    <th scope="col" class="numeric">Gross</th>
                    @if($showInternalMargin)<th scope="col" class="numeric">Commission</th>@endif
                    <th scope="col" class="numeric">Publisher earnings</th>
                    <th scope="col" class="numeric">Change</th>
                </tr></thead>
                <tbody>
                @foreach($home['publishers'] as $row)
                    <tr>
                        <th scope="row">@if(auth()->user()->hasPermission('publishers.view'))<a href="{{ route('admin.publishers.show', $row['publisher_id']) }}">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endif</th>
                        <td class="money">{{ $money($row['gross_minor']) }}</td>
                        @if($showInternalMargin)<td class="money">{{ $money($row['horus_minor']) }}</td>@endif
                        <td class="money">{{ $money($row['publisher_minor']) }}</td>
                        <td class="money">@if($row['change'] !== null)<x-delta :change="$row['change']" />@else<span class="muted">New</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </article>
@endif

@if(auth()->user()->hasPermission('audit.view') || $failedJobs->isNotEmpty())
    <div class="overview-grid overview-grid-even">
        @if(auth()->user()->hasPermission('audit.view'))
            <article class="overview-card" aria-labelledby="recent-activity-heading">
                <div class="overview-card-header"><h2 id="recent-activity-heading">Recent audit events</h2>@if(\Illuminate\Support\Facades\Route::has('admin.audit.index'))<a class="section-anchor" href="{{ route('admin.audit.index') }}">Audit log</a>@endif</div>
                <ul class="overview-list">
                    @forelse($auditEvents as $event)
                        <li><div class="overview-list-row"><span><strong>{{ str($event->event)->replace('.', ' ')->label() }}</strong></span><small>{{ $event->created_at?->diffForHumans() }}</small></div></li>
                    @empty
                        <li><p class="muted">No audit events yet.</p></li>
                    @endforelse
                </ul>
            </article>
        @endif
        @if($failedJobs->isNotEmpty())
            <article class="overview-card" aria-labelledby="failed-jobs-heading">
                <div class="overview-card-header"><h2 id="failed-jobs-heading">Failed background jobs</h2><a class="section-anchor" href="{{ route('admin.operations.index') }}">Operations</a></div>
                <ul class="overview-list">
                    @foreach($failedJobs as $job)
                        <li><div class="overview-list-row"><span><strong>{{ \Illuminate\Support\Str::afterLast((string) (json_decode($job->payload, true)['displayName'] ?? 'Job'), '\\') }}</strong><small>{{ \Illuminate\Support\Str::limit((string) strtok((string) $job->exception, "\n"), 110) }}</small></span><small>{{ \Carbon\CarbonImmutable::parse($job->failed_at)->diffForHumans() }}</small></div></li>
                    @endforeach
                </ul>
            </article>
        @endif
    </div>
@endif
</div>
@endsection
