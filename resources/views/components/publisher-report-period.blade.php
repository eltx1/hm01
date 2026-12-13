@props(['from', 'to', 'metrics', 'context' => [], 'anchor' => null, 'formId' => 'publisher-report-filter'])
<div class="publisher-report-period workspace-report-controls">
    <h3 class="report-control-heading">{{ __('Date range') }}</h3>
    <nav class="report-shortcuts" aria-label="{{ __('Quick reporting periods') }}">
        @foreach([
            ['Today', now()->toDateString(), now()->toDateString()],
            ['Yesterday', now()->subDay()->toDateString(), now()->subDay()->toDateString()],
            ['Last 7 days', now()->subDays(6)->toDateString(), now()->toDateString()],
            ['This month', now()->startOfMonth()->toDateString(), now()->toDateString()],
            ['Last month', now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
        ] as [$label, $start, $end])
            <a class="pill" href="{{ request()->url() }}?{{ http_build_query(['from' => $start, 'to' => $end] + $context + ['metrics' => $metrics]) }}{{ $anchor ? '#'.$anchor : '' }}" @if($from === $start && $to === $end)aria-current="true"@endif>{{ __($label) }}</a>
        @endforeach
    </nav>
    <form method="get" id="{{ $formId }}" @if($anchor) action="{{ request()->url() }}#{{ $anchor }}" @endif aria-label="{{ __('Reporting period') }}">
        <input type="hidden" name="customize" value="1">
        @foreach($context as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
        <details class="publisher-date-picker">
            <summary><span>{{ \Carbon\CarbonImmutable::parse($from)->translatedFormat('j M Y') }} – {{ \Carbon\CarbonImmutable::parse($to)->translatedFormat('j M Y') }}</span><span class="text-link">{{ __('Change dates') }}</span></summary>
            <div class="report-filter">
                <label>{{ __('From') }}<input class="hm-input" type="date" name="from" value="{{ $from }}" required></label>
                <label>{{ __('To') }}<input class="hm-input" type="date" name="to" value="{{ $to }}" required></label>
                <button class="hm-button-primary" type="submit">{{ __('Update report') }}</button>
            </div>
        </details>
    </form>
<p class="report-footnote muted">{{ __('Today and Yesterday use :timezone. Dates follow each source’s reporting day; estimates stay visible until finalized.', ['timezone' => config('app.timezone')]) }}</p>
</div>
