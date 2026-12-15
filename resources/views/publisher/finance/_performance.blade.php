<section class="reports-page publisher-reports" aria-labelledby="performance-heading">
    <header class="publisher-report-heading report-page-heading">
        <h2 id="performance-heading">{{ __('Your earnings at a glance') }}</h2>
        @if(auth()->user()->hasPermission('reporting.publisher.view'))
            <a class="hm-button-secondary ad-format-breakdown-button" href="{{ route('publisher.reporting.ad-formats', ['from' => $performance['from'], 'to' => $performance['to']]) }}">{{ __('Breakdown by Ad Format') }}</a>
        @endif
    </header>
    <x-publisher-report-period :from="$performance['from']" :to="$performance['to']" :metrics="$reportMetrics" />
    @php($hasVideo = $performance['video']['available'] || ($performance['video']['has_configuration'] ?? $performance['video']['configured'] ?? false))
    <x-report-coverage :coverage="$performance['coverage']['main'] ?? []" />
    @if($hasVideo)
    <nav class="report-channel-nav" aria-label="Report sections"><a href="#main-performance">{{ __('Main performance') }}</a><a href="#video-performance">{{ __('Video performance') }}</a></nav>
    @if($performance['available'] || $performance['video']['available'])
    <aside class="report-reconciliation" aria-label="Combined reported earnings"><h3>{{ __('Reported earnings for this period') }}</h3><dl>
        <div><dt>{{ __('Main earnings') }}</dt><dd>{{ $performance['available'] ? \App\Support\Money::formatMinor($performance['earnings_minor']) : 'Unavailable' }} @if($performance['available']){{ $performance['currency'] }}@endif</dd></div>
        <div><dt>{{ __('Video earnings') }}</dt><dd>{{ $performance['video']['available'] ? \App\Support\Money::formatMinor($performance['video']['revenue_minor']) : 'Unavailable' }} @if($performance['video']['available']){{ $performance['currency'] }}@endif</dd></div>
        <div><dt>{{ __('Total reported earnings') }}</dt><dd>{{ \App\Support\Money::formatMinor($performance['earnings_minor'] + $performance['video']['revenue_minor']) }} {{ $performance['currency'] }}</dd></div>
    </dl><p>Imported data only, not your payout balance.@if($performance['has_estimates'] || $performance['video']['has_estimates']) Includes estimates.@endif Missing data does not mean zero earnings.</p></aside>
    @endif
    <header id="main-performance" class="report-main-heading"><h2>{{ __('Main performance') }}</h2></header>
    @endif
    @if($performance['available'])
    <div class="publisher-report-overview">
    <article class="publisher-earnings" aria-labelledby="publisher-earnings-heading">
        <div class="publisher-earnings-topline"><h3 id="publisher-earnings-heading">{{ __($hasVideo ? 'Main earnings' : 'Your earnings') }}</h3><span class="report-state report-finality-state"><x-report-data-state :available="$performance['available']" :has-estimates="$performance['has_estimates']" :coverage="$performance['coverage']['main'] ?? []" /></span></div>
        <p class="publisher-earnings-value"><span>{{ $performance['currency'] }}</span> {{ \App\Support\Money::formatMinor($performance['earnings_minor']) }}</p>
        @if($previous ?? null)<p class="report-delta-caption"><x-report-delta metric="earnings_minor" :current="$performance['earnings_minor']" :previous="$previous['earnings_minor']" :period="$previousPeriod" /> {{ __($previousPeriod['from'] === $previousPeriod['to'] ? 'vs previous day' : 'vs previous period') }}</p>@endif
        <details class="publisher-earnings-breakdown">
            <summary>{{ __('Earnings breakdown') }}</summary>
            <dl>
                <div><dt>{{ __('Finalized earnings') }}</dt><dd>{{ $performance['currency'] }} {{ \App\Support\Money::formatMinor($performance['finalized_minor']) }}</dd></div>
                <div><dt>{{ __('Estimated earnings') }}</dt><dd>{{ $performance['currency'] }} {{ \App\Support\Money::formatMinor($performance['estimated_minor']) }}</dd></div>
            </dl>
        </details>
    </article>
    <x-publisher-report-metrics :totals="$performance" :currency="$performance['currency']" :previous="$previous ?? null" :period="$previousPeriod ?? null" />
    </div>
    @if($performance['has_site_ad_exchange'] ?? false)<details class="report-data-details"><summary>{{ __('About unfilled impressions') }}</summary><x-report-unmatched-help :totals="$performance" /></details>@endif
    <article class="report-chart-card">
        <div class="report-card-heading"><h3>{{ $hasVideo ? 'Main earnings over time' : 'Earnings over time' }}</h3><span class="report-state">{{ $performance['currency'] }} · Your earnings</span></div>
        <x-report-chart :rows="$performance['days']" date-key="label" value-key="earnings_minor" :currency="$performance['currency']" :from="$performance['from']" :to="$performance['to']" label="Daily publisher earnings" :responsive="true" />
        <div class="report-chart-foot"><span><i aria-hidden="true"></i> {{ __('Your earnings') }}</span></div>
    </article>
    <section class="publisher-report-details" aria-labelledby="daily-report-heading">
        <div class="report-card-heading"><h3 id="daily-report-heading">{{ __('Daily breakdown') }}</h3></div>
        <x-publisher-report-columns :daily="true" :metrics="$reportMetrics" />
        <x-report-performance-table :rows="$performance['daily_details']->sortByDesc('label')->values()" :metrics="$reportMetrics" :currency="$performance['currency']" :mobile-cards="true" caption="Daily publisher performance" />
    </section>
    <section class="publisher-report-details" aria-labelledby="website-report-heading">
        <div class="report-card-heading"><h3 id="website-report-heading">{{ __('Website breakdown') }}</h3><span class="report-state">{{ $performance['websites']->count() }} {{ $performance['websites']->count() === 1 ? 'website' : 'websites' }}</span></div>
        <x-report-performance-table :rows="$performance['websites']" :metrics="$reportMetrics" :currency="$performance['currency']" label="Website" :mobile-cards="true" caption="Publisher website performance" />
    </section>
    @if(($performance['apps'] ?? collect())->isNotEmpty())
    <section class="publisher-report-details" aria-labelledby="app-report-heading"><div class="report-card-heading"><h3 id="app-report-heading">{{ __('Mobile app breakdown') }}</h3></div><x-report-performance-table :rows="$performance['apps']" :metrics="$reportMetrics" :currency="$performance['currency']" label="Mobile app" :mobile-cards="true" caption="Publisher mobile app performance" /></section>
    @endif
    @else
        <x-empty-state :title="$hasVideo ? 'No main reports for these dates' : 'No reports for these dates yet'" :description="$hasVideo ? 'Independent Video results appear below.' : 'Try another period.'" />
        <x-publisher-report-columns :daily="true" :metrics="$reportMetrics" />
    @endif
    <x-video-performance :coverage="$performance['coverage']['video'] ?? []" :video="$performance['video']" :publisher="true" :from="$performance['from']" :to="$performance['to']" />
    @if($performance['updated_at'])
        <p class="publisher-report-updated">{{ $hasVideo ? 'Main last updated:' : 'Last updated:' }} {{ $performance['updated_at']->format('j M Y, H:i') }} ({{ config('app.timezone') }}).</p>
    @endif
    @if(auth()->user()->hasPermission('finance.publisher.view_own'))
        <aside class="report-finance-strip"><h3>{{ __('Monthly statements') }}</h3><a class="hm-button-secondary" href="{{ route('publisher.finance.statements.index') }}">{{ __('View statements →') }}</a></aside>
    @endif
</section>
