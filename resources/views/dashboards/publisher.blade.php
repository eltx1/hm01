@extends('layouts.admin')
@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@php
    $canMoney = auth()->user()->hasPermission('finance.publisher.view_own');
    $canSites = auth()->user()->hasPermission('sites.view');
    $reportsRoute = auth()->user()->hasPermission('reporting.publisher.view') ? 'publisher.reporting.index' : 'publisher.finance.overview';
    $currency = $reporting['canonical_currency'];
    $primary = $reporting['primary'];
    $money = fn (int $minor): string => \App\Support\Money::display($minor, $currency);
    $activeContract = $publisher->contracts->first(fn ($contract) => $contract->status === \App\Enums\ContractStatus::Active);
    $activeSites = $publisher->sites->where('status', \App\Enums\SiteStatus::Active)->count();
    $pendingSites = $publisher->sites->whereIn('status', [\App\Enums\SiteStatus::PendingVerification, \App\Enums\SiteStatus::PendingReview])->count();
    // Websites with earnings first (best first), then the rest, newest first.
    $earningsBySite = collect($home['sites'] ?? [])->keyBy('site_id');
    $siteRows = $publisher->sites
        ->sortByDesc(fn ($site) => [$earningsBySite->get($site->id)['earnings_minor'] ?? -1, $site->created_at?->timestamp ?? 0])
        ->values()->take(6);
@endphp
@section('heading-actions')
    @if($canMoney || auth()->user()->hasPermission('reporting.publisher.view'))<a class="hm-button-secondary" href="{{ route($reportsRoute, $home ? ['from' => $home['from'], 'to' => $home['to']] : []) }}"><x-ui-icon name="chart" />{{ __('Reports & earnings') }}</a>@endif
@endsection
@section('content')
<div class="workspace-dashboard workspace-dashboard-publisher">

<nav class="command-page-nav" aria-label="{{ __('On this dashboard') }}">
    @if($home)<a href="#dashboard-performance"><x-ui-icon name="chart" />{{ __('Performance') }}</a>@endif
    <a href="#dashboard-settlement"><x-ui-icon name="wallet" />{{ __('Payments') }}</a>
    <a href="#dashboard-websites"><x-ui-icon name="globe" />{{ __('Websites') }}</a>
</nav>

<div class="dashboard-command-grid{{ $home ? '' : ' command-without-metrics' }}">
@if($home)
    <section class="dashboard-performance command-metrics" id="dashboard-performance" tabindex="-1" aria-labelledby="dashboard-performance-heading">
    <x-dashboard-report-scope :home="$home" heading="Your earnings" description="Performance is separate from the balance on your finalized statement." />
    <div class="stat-strip dashboard-kpis">
        <div class="stat dashboard-kpi-lead">
            <div class="dashboard-amount">
                <span class="stat-label">{{ __('Earnings · last 30 days') }}</span>
                <strong class="stat-value is-money"><bdi>{{ $home['available'] ? $money($home['earnings_minor']) : '—' }}</bdi></strong>
                <span class="stat-foot"><x-delta :change="$home['earnings_change']" />@if($home['earnings_change'] !== null) {{ __('vs previous 30 days') }} @elseif($home['has_estimates']) {{ __('Includes estimates') }} @endif</span>
            </div>
            <x-reporting-days :series="$home['series']" />
        </div>
        <div class="stat">
            <span class="stat-label">{{ __('Today so far') }}</span>
            <strong class="stat-value"><bdi>{{ $primary['today_available'] ? $money((int) $primary['today_estimated_earnings_minor']) : '—' }}</bdi></strong>
            <span class="stat-foot">@if($primary['today_available']){{ $primary['today_impressions'] === null ? __('Impressions unavailable') : \App\Services\Reporting\PerformanceMetrics::display('impressions', $primary['today_impressions']).' '.__('impressions so far') }} · {{ __('estimated') }} @else {{ __('Waiting for today’s report') }} @endif</span>
        </div>
        <div class="stat">
            <span class="stat-label">{{ __('eCPM') }}</span>
            <strong class="stat-value">{{ $home['ecpm_minor'] === null ? '—' : $money($home['ecpm_minor']) }}</strong>
            <span class="stat-foot"><x-delta :change="$home['ecpm_change']" />@if($home['ecpm_minor'] !== null) {{ __('Earnings per 1,000 impressions') }} @endif</span>
        </div>
        <div class="stat">
            <span class="stat-label">{{ __('Impressions') }}</span>
            <strong class="stat-value">{{ $home['impressions'] === null ? '—' : \App\Support\Money::compactCount($home['impressions']) }}</strong>
            <span class="stat-foot"><x-delta :change="$home['impressions_change']" />@if($home['impressions'] === null) {{ __('Not reported by every source') }} @endif</span>
        </div>
    </div>
    </section>
@endif

<article class="overview-card command-settlement" id="dashboard-settlement" tabindex="-1" aria-labelledby="payments-heading">
        <div class="overview-card-header">
            <h2 id="payments-heading">{{ __('Payments') }}</h2>
            @if($canMoney)<a class="section-anchor" href="{{ route('publisher.finance.statements.index') }}">{{ __('Statements') }}</a>@endif
        </div>
        @if($canMoney)
            <div class="stat payments-balance">
                <span class="stat-label">{{ __('Balance due') }}</span>
                <strong class="stat-value is-money"><bdi>{{ ($primary['latest_statement_id'] ?? null) ? $money((int) $primary['statement_balance_due_minor']) : '—' }}</bdi></strong>
                <span class="stat-foot">{{ ($primary['latest_statement_id'] ?? null) ? __('From your latest finalized statement') : __('No finalized statement yet') }}</span>
            </div>
        @endif
        <ul class="overview-list">
            @if($canMoney)
                <li><a href="{{ route('publisher.finance.payment-method.edit') }}"><span><strong>{{ __('Payment method') }}</strong><small>{{ $publisher->paymentProfile ? __(\App\Support\DisplayLabel::from((string) $publisher->paymentProfile->payment_method)).' · '.$publisher->paymentProfile->currency : __('Add your payout details') }}</small></span><x-status-badge :status="$publisher->paymentProfile?->verification_status?->value ?? 'INCOMPLETE'" /></a></li>
                @foreach($reporting['statements']->take(2) as $statement)
                    <li><a href="{{ route('publisher.finance.statements.show', $statement['id']) }}"><span><strong>{{ preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $statement['period_key']) ? \Carbon\CarbonImmutable::createFromFormat('!Y-m', $statement['period_key'])->translatedFormat('F Y') : $statement['period_key'] }}</strong><small>{{ $statement['statement_number'] }} · {{ $money((int) $statement['balance_due_minor']) }} {{ __('due') }}</small></span><x-status-badge :status="$statement['status']" /></a></li>
                @endforeach
            @endif
            @if(auth()->user()->hasPermission('contracts.view'))
                <li><a href="{{ route('publisher.contracts.index') }}"><span><strong>{{ __('Commercial terms') }}</strong><small>{{ $activeContract?->contract_reference ?: __('No active terms yet') }}</small></span><x-status-badge :status="$activeContract?->status?->value ?: 'PENDING'" /></a></li>
            @endif
        </ul>
        @if(($reporting['legacy_currency_count'] ?? 0) > 0)
            <p class="muted table-note">{{ __('Figures are in') }} {{ $currency }}. {{ __('Older records in other currencies stay in Statements.') }}</p>
        @endif
    </article>

@if($home)
        <article class="overview-card command-trend" id="dashboard-trend" tabindex="-1" aria-labelledby="earnings-chart-heading">
            <div class="overview-card-header">
                <h2 id="earnings-chart-heading">{{ __('Daily earnings') }}</h2>
                <p>{{ __('Same 30-day period') }} · {{ $currency }}</p>
            </div>
            @if($home['available'])
                <x-earnings-chart :series="$home['series']" :currency="$currency" />
            @else
                <x-empty-state title="No earnings yet" description="Your daily earnings appear here once your websites start showing ads." />
            @endif
        </article>
    @else
        <article class="overview-card command-trend" id="dashboard-trend" tabindex="-1">
            <div class="overview-card-header"><h2>{{ __('Websites') }}</h2><p>{{ $activeSites }} active · {{ $pendingSites }} pending</p></div>
            <p class="muted">{{ __('Earnings are not available to your role. Ask your account owner for access.') }}</p>
        </article>
    @endif

@if($actionItems !== [])
    <section class="overview-alerts dashboard-attention command-attention" aria-labelledby="dashboard-attention-heading">
        <h2 id="dashboard-attention-heading">{{ __('Needs your attention') }}</h2>
        @foreach($actionItems as $item)
            <a @class(['overview-alert', 'is-danger' => $item['severity'] === 'danger']) href="{{ route($item['route'], $item['parameters']) }}">
                <x-ui-icon name="info" />
                <span><strong>{{ __($item['label']) }}</strong><small>{{ __($item['description']) }}</small></span>
                <b>{{ __('Fix this') }}</b>
            </a>
        @endforeach
    </section>
@endif
</div>

<article class="overview-card workspace-section" id="dashboard-websites" tabindex="-1" aria-labelledby="websites-heading">
    <div class="overview-card-header">
        <h2 id="websites-heading">{{ __('Websites') }}</h2>
        <p>{{ $activeSites }} {{ __('active') }} · {{ $pendingSites }} {{ __('pending') }} @if($canSites)· <a class="section-anchor" href="{{ route('publisher.sites.index') }}">{{ __('All websites') }}</a>@endif</p>
    </div>
    @if($siteRows->isEmpty())
        <x-empty-state title="No websites yet" description="Add your first website to start earning.">
            @if(auth()->user()->hasPermission('sites.manage'))<a class="hm-button-primary button-link" href="{{ route('publisher.sites.create') }}">{{ __('Add website') }}</a>@endif
        </x-empty-state>
    @else
        <p class="dashboard-table-hint muted" id="dashboard-table-hint">{{ __('Scroll the table sideways to see all columns.') }}</p>
        <div class="table-wrap" role="region" aria-describedby="dashboard-table-hint" aria-label="{{ __('Your websites') }}" tabindex="0">
            <table class="overview-table dashboard-data-table">
                <thead><tr>
                    <th scope="col">{{ __('Website') }}</th>
                    @if($home)<th scope="col" class="numeric">{{ __('Earnings · 30 days') }}</th><th scope="col" class="numeric">{{ __('Change') }}</th>@endif
                    <th scope="col">{{ __('Status') }}</th>
                </tr></thead>
                <tbody>
                @foreach($siteRows as $site)
                    @php($figures = $earningsBySite->get($site->id))
                    <tr>
                        <th scope="row">@if($canSites)<a href="{{ route('publisher.sites.show', $site) }}">{{ $site->primary_domain }}</a>@else{{ $site->primary_domain }}@endif<span class="table-note">{{ $site->display_name }}</span></th>
                        @if($home)
                            <td class="money">{{ $figures ? $money($figures['earnings_minor']) : '—' }}</td>
                            <td class="money">@if($figures && $figures['change'] !== null)<x-delta :change="$figures['change']" />@else<span class="muted">—</span>@endif</td>
                        @endif
                        <td><x-status-badge :status="$site->status" /></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</article>
</div>
@endsection
