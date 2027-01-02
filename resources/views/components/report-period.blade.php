@props(['daily' => false, 'from', 'to', 'metrics' => null, 'columns' => null, 'exportable' => true, 'context' => []])
@php
    $fromValue = is_string($from) ? $from : $from->toDateString();
    $toValue = is_string($to) ? $to : $to->toDateString();
@endphp
<div class="report-period workspace-section workspace-report-controls">
    <h3 class="report-control-heading">{{ __('Date range and columns') }}</h3>
    <form method="get" class="report-filter" aria-label="{{ __('Reporting period') }}">
        @foreach($context as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
        <label>{{ __('From') }}<input class="hm-input" type="date" name="from" value="{{ $fromValue }}" required></label>
        <label>{{ __('To') }}<input class="hm-input" type="date" name="to" value="{{ $toValue }}" required></label>
        <button class="hm-button-primary" type="submit">{{ __('Update report') }}</button>
        @if($metrics !== null && $exportable)<button class="hm-button-secondary" type="submit" name="export" value="csv">{{ __('Download CSV') }}</button>@endif
        @if($metrics !== null)
        <input type="hidden" name="customize" value="1">
        <details class="report-column-picker"><summary>{{ __('Customize columns') }} <span>{{ __(':count selected', ['count' => count($metrics)]) }}</span></summary>
            <fieldset><legend>{{ __('Performance columns') }}</legend>
                @foreach(($columns ?? \App\Services\Reporting\PerformanceMetrics::COLUMNS) as $key => $label)
                <label><input type="checkbox" name="metrics[]" value="{{ $key }}" @checked(in_array($key, $metrics, true))> {{ __($label) }}</label>
                @endforeach
            </fieldset>
            @if($daily)
                <fieldset><legend>{{ __('Daily breakdown only') }}</legend>
                    @foreach(\App\Services\Reporting\PerformanceMetrics::DAILY_DIMENSIONS + \App\Services\Reporting\PerformanceMetrics::DAILY_COLUMNS as $key => $label)
                        <label><input type="checkbox" name="metrics[]" value="{{ $key }}" @checked(in_array($key, $metrics, true))> {{ __($label) }}</label>
                    @endforeach
                </fieldset>
                <p class="muted">{{ __('Select Website to show a separate row for each website per day.') }}</p>
            @endif
            <p class="muted">{{ __('Choose columns, then update your report. Earnings always stay visible.') }}</p>
        </details>
        @endif
    </form>
    <nav class="report-shortcuts" aria-label="{{ __('Quick reporting periods') }}">
        @foreach([
            ['Today', now()->toDateString(), now()->toDateString()],
            ['Yesterday', now()->subDay()->toDateString(), now()->subDay()->toDateString()],
            ['Last 7 days', now()->subDays(6)->toDateString(), now()->toDateString()],
            ['This month', now()->startOfMonth()->toDateString(), now()->toDateString()],
            ['Last month', now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
        ] as [$label, $start, $end])
            <a class="pill" href="{{ request()->url() }}?{{ http_build_query(['from' => $start, 'to' => $end] + $context + ($metrics === null ? [] : ['metrics' => $metrics])) }}" @if($fromValue === $start && $toValue === $end)aria-current="true"@endif>{{ __($label) }}</a>
        @endforeach
    </nav>
<p class="report-footnote muted">{{ __('Today and Yesterday use :timezone. Dates follow each source’s reporting day; estimates stay visible until finalized.', ['timezone' => config('app.timezone')]) }}</p>
</div>
