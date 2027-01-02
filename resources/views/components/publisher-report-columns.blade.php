@props(['daily' => false, 'metrics', 'columns' => null])
<div class="publisher-report-tools">
    <details class="report-column-picker">
        <summary>{{ __('Customize columns') }} <span>{{ count($metrics) }} selected</span></summary>
        <fieldset><legend>{{ __('Daily and website details') }}</legend>
            @foreach(($columns ?? \App\Services\Reporting\PerformanceMetrics::COLUMNS) as $key => $label)
                <label><input form="publisher-report-filter" type="checkbox" name="metrics[]" value="{{ $key }}" @checked(in_array($key, $metrics, true))> {{ __($label) }}</label>
            @endforeach
        </fieldset>
        @if($daily)
            <fieldset><legend>{{ __('Daily breakdown only') }}</legend>
                @foreach(\App\Services\Reporting\PerformanceMetrics::DAILY_DIMENSIONS + \App\Services\Reporting\PerformanceMetrics::DAILY_COLUMNS as $key => $label)
                    <label><input form="publisher-report-filter" type="checkbox" name="metrics[]" value="{{ $key }}" @checked(in_array($key, $metrics, true))> {{ __($label) }}</label>
                @endforeach
            </fieldset>
            <p class="muted">{{ __('Select Website to show a separate row for each website per day.') }}</p>
        @endif
        <button class="hm-button-secondary" form="publisher-report-filter" type="submit">{{ __('Apply columns') }}</button>
    </details>
    <button class="hm-button-secondary" form="publisher-report-filter" type="submit" name="export" value="csv">{{ __('Download CSV') }}</button>
</div>
