@props(['home', 'heading', 'description'])
@php
    $dateLabel = fn (string $date): string => \Carbon\CarbonImmutable::parse($date)->translatedFormat('j M Y');
    $dataState = ! $home['available'] ? 'awaiting' : ($home['has_estimates'] ? 'estimated' : 'finalized');
@endphp
<header class="dashboard-report-scope">
    <div class="dashboard-scope-copy">
        <x-ui-icon name="activity" />
        <h2 id="dashboard-performance-heading">{{ __($heading) }}</h2>
        <p>{{ __($description) }}</p>
    </div>
    <dl class="dashboard-scope-meta">
        <div><dt class="sr-only">{{ __('Last 30 days') }}</dt><dd><time datetime="{{ $home['from'] }}">{{ $dateLabel($home['from']) }}</time><span aria-hidden="true"> – </span><span class="sr-only">{{ __('To') }}</span><time datetime="{{ $home['to'] }}">{{ $dateLabel($home['to']) }}</time></dd></div>
        <div><dt class="sr-only">{{ __('Currency') }}</dt><dd><bdi dir="ltr">{{ $home['currency'] }}</bdi></dd></div>
        <div><dt class="sr-only">{{ __('Data status') }}</dt><dd><span class="dashboard-status" data-state="{{ $dataState }}"><x-report-data-state :available="$home['available']" :has-estimates="$home['has_estimates']" /></span></dd></div>
    </dl>
</header>
