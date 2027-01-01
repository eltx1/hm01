@props(['series', 'currency' => 'USD', 'label' => 'Daily earnings'])
@php
    // Area chart of daily amounts in minor units. Days without data are gaps, not zeros.
    $points = collect($series)->values();
    $count = max(2, $points->count());
    $amounts = $points->pluck('earnings_minor')->filter(fn ($value) => $value !== null);
    $low = min(0, (int) $amounts->min());
    $high = max(0, (int) $amounts->max());
    $peak = max(1, abs($low), $high);
    $magnitude = 10 ** max(0, (int) floor(log10($peak)));
    $bound = (int) (collect([1, 2, 2.5, 5, 10])->map(fn ($step) => $step * $magnitude)->first(fn ($value) => $value >= $peak) ?? $peak);
    // Keep the zero baseline visible even when a day has a negative balance.
    $top = $high > 0 || $low === 0 ? $bound : 0;
    $bottom = $low < 0 ? -$bound : 0;
    $ticks = array_unique([$top, intdiv($top + $bottom, 2), $bottom]);
    $x = fn (int $index): float => round($index / ($count - 1) * 100, 3);
    $y = fn (int $value): float => round(100 - ($value - $bottom) / ($top - $bottom) * 96, 3);
    $zero = $y(0);
    $segments = [];
    $current = [];
    foreach ($points as $index => $point) {
        if ($point['earnings_minor'] === null) {
            if ($current) { $segments[] = $current; $current = []; }
            continue;
        }
        $current[] = [$x($index), $y((int) $point['earnings_minor'])];
    }
    if ($current) { $segments[] = $current; }
    $line = collect($segments)->map(fn ($segment) => 'M'.collect($segment)->map(fn ($p) => $p[0].' '.$p[1])->implode(' L'))->implode(' ');
    $area = collect($segments)->map(fn ($segment) => 'M'.$segment[0][0].' '.$zero.' L'.collect($segment)->map(fn ($p) => $p[0].' '.$p[1])->implode(' L').' L'.end($segment)[0].' '.$zero.' Z')->implode(' ');
    // An SVG move command does not draw a one-point segment. Render only
    // the actual imported point, not a bridge across dates without data.
    $singletons = collect($segments)->filter(fn ($segment) => count($segment) === 1)->map(fn ($segment) => $segment[0]);
    $total = (int) $points->sum('earnings_minor');
    $first = $points->first();
    $last = $points->last();
    $payload = $points->map(fn ($point) => [
        'd' => $point['date'],
        'y' => $point['earnings_minor'] === null ? null : $y((int) $point['earnings_minor']),
        'value' => $point['earnings_minor'] === null ? '—' : \App\Support\Money::display((int) $point['earnings_minor'], $currency),
        'status' => __($point['earnings_minor'] === null ? 'No data' : (($point['estimated'] ?? false) ? 'Estimated' : 'Finalized')),
    ])->all();
@endphp
<figure {{ $attributes->merge(['class' => 'earnings-chart']) }} dir="ltr" data-chart data-locale="{{ app()->getLocale() }}" data-earnings-chart data-currency="{{ $currency }}" data-points='@json($payload)'>
    <div class="chart-inspector" data-chart-inspector hidden>
        <button type="button" class="chart-step" data-chart-previous aria-label="{{ __('Previous day') }}"><x-ui-icon name="chevron-right" /></button>
        <output class="chart-reading" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" data-chart-reading aria-atomic="true">
            <time></time>
            <strong dir="ltr"></strong>
            <small></small>
        </output>
        <button type="button" class="chart-step" data-chart-next aria-label="{{ __('Next day') }}"><x-ui-icon name="chevron-right" /></button>
    </div>
    <div class="earnings-chart-plot">
        <div class="earnings-chart-ticks" aria-hidden="true">
            @foreach($ticks as $tick)
                <span style="top: {{ $y($tick) }}%">{{ \App\Support\Money::display($tick, $currency) }}</span>
            @endforeach
        </div>
        <div class="earnings-chart-canvas" data-chart-canvas tabindex="0" role="img" aria-label="{{ __($label) }} {{ $first['date'] ?? '' }} – {{ $last['date'] ?? '' }}: {{ \App\Support\Money::display($total, $currency) }}. {{ __('Days without data are left as gaps.') }}">
            <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                @foreach($ticks as $tick)
                    <line @class(['earnings-chart-grid', 'earnings-chart-base' => $tick === 0]) x1="0" x2="100" y1="{{ $y($tick) }}" y2="{{ $y($tick) }}" />
                @endforeach
                @if($area !== '')
                    <path class="earnings-chart-area" d="{{ $area }}" />
                    <path class="earnings-chart-line" d="{{ $line }}" />
                @endif
            </svg>
            @foreach($singletons as [$pointX, $pointY])
                <span class="earnings-chart-point" aria-hidden="true" style="left: {{ $pointX }}%; top: {{ $pointY }}%"></span>
            @endforeach
            <span class="earnings-chart-guide" data-chart-guide hidden></span>
            <span class="earnings-chart-dot" data-chart-dot hidden></span>
        </div>
    </div>
    <div class="earnings-chart-axis" aria-hidden="true">
        <span>{{ $first ? \Carbon\CarbonImmutable::parse($first['date'])->translatedFormat('j M') : '' }}</span>
        <span>{{ $points->count() > 2 ? \Carbon\CarbonImmutable::parse($points[intdiv($points->count(), 2)]['date'])->translatedFormat('j M') : '' }}</span>
        <span>{{ $last ? (\Carbon\CarbonImmutable::parse($last['date'])->isToday() ? __('Today') : \Carbon\CarbonImmutable::parse($last['date'])->translatedFormat('j M')) : '' }}</span>
    </div>
    <button type="button" class="chart-latest" data-chart-latest hidden><x-ui-icon name="history" />{{ __('Last day with data') }}</button>
</figure>
<details class="dashboard-chart-data">
    <summary>{{ __('View daily values') }}</summary>
    <div class="table-wrap" role="region" aria-label="{{ __('Daily values') }}" tabindex="0">
        <table class="overview-table dashboard-chart-table">
            <caption class="sr-only">{{ __($label) }} · {{ $currency }}</caption>
            <thead><tr><th scope="col">{{ __('Date') }}</th><th scope="col" class="numeric">{{ __('Amount') }}</th><th scope="col">{{ __('Data status') }}</th></tr></thead>
            <tbody>
                @foreach($points as $point)
                <tr>
                    <th scope="row"><time datetime="{{ $point['date'] }}">{{ \Carbon\CarbonImmutable::parse($point['date'])->translatedFormat('j M Y') }}</time></th>
                    <td class="money">{{ $payload[$loop->index]['value'] }}</td>
                    <td>{{ $payload[$loop->index]['status'] }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</details>
