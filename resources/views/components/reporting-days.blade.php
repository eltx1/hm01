@props(['series', 'target' => '#dashboard-trend'])
@php
    // A tile represents a day with at least one imported row, not a complete set of sources.
    $reported = collect($series)->whereNotNull('earnings_minor');
@endphp
<a class="reporting-days" href="{{ $target }}">
    <span class="reporting-days-model" aria-hidden="true" dir="ltr">
        <span class="reporting-days-plane">
            @foreach($series as $day)
                <span class="reporting-day" data-day-state="{{ $day['earnings_minor'] === null ? 'missing' : (($day['estimated'] ?? false) ? 'estimated' : 'finalized') }}" style="--day: {{ $loop->index }}"></span>
            @endforeach
        </span>
    </span>
    <span class="reporting-days-copy">
        <span>{{ __('Days with data') }}</span>
        <strong dir="ltr">{{ $reported->count() }} <span>/ {{ count($series) }}</span></strong>
        <span class="reporting-days-action">{{ __('Daily breakdown') }} <x-ui-icon name="chevron-right" /></span>
    </span>
</a>
