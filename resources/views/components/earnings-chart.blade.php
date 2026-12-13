@props(['series', 'currency' => 'USD', 'label' => 'Daily earnings'])
@php
    // Area chart of daily amounts in minor units. Days without data are gaps, not zeros.
    $points = collect($series)->values();
    $count = max(2, $points->count());
    $peak = max(1, (int) $points->pluck('earnings_minor')->filter(fn ($value) => $value !== null)->max());
    $magnitude = 10 ** max(0, (int) floor(log10($peak)));
    $top = (int) (collect([1, 2, 2.5, 5, 10])->map(fn ($step) => $step * $magnitude)->first(fn ($value) => $value >= $peak) ?? $peak);
    $x = fn (int $index): float => round($index / ($count - 1) * 100, 3);
    $y = fn (int $value): float => round(100 - min($value, $top) / $top * 96, 3);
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
    $area = collect($segments)->map(fn ($segment) => 'M'.$segment[0][0].' 100 L'.collect($segment)->map(fn ($p) => $p[0].' '.$p[1])->implode(' L').' L'.end($segment)[0].' 100 Z')->implode(' ');
    // An SVG move command does not draw a one-point segment. Render only
    // the actual imported point, not a bridge across dates without data.
    $singletons = collect($segments)->filter(fn ($segment) => count($segment) === 1)->map(fn ($segment) => $segment[0]);
    $total = (int) $points->sum('earnings_minor');
    $first = $points->first();
    $last = $points->last();
    $payload = $points->map(fn ($point) => [
        'd' => $point['date'],
        'v' => $point['earnings_minor'],
        'e' => (bool) ($point['estimated'] ?? false),
    ])->all();
@endphp
<figure {{ $attributes->merge(['class' => 'earnings-chart']) }} dir="ltr" data-label-none="{{ __('No data') }}" data-label-estimated="{{ __('Estimated') }}" data-locale="{{ app()->getLocale() }}" data-earnings-chart data-currency="{{ $currency }}" data-top="{{ $top }}" data-points='@json($payload)'>
    <div class="earnings-chart-plot">
        <div class="earnings-chart-ticks" aria-hidden="true">
            <span style="top: 4%">{{ \App\Support\Money::display($top, $currency) }}</span>
            <span style="top: 52%">{{ \App\Support\Money::display(intdiv($top, 2), $currency) }}</span>
            <span style="top: 100%">{{ \App\Support\Money::display(0, $currency) }}</span>
        </div>
        <div class="earnings-chart-canvas" data-chart-canvas tabindex="0" role="img" aria-label="{{ __($label) }} {{ $first['date'] ?? '' }} – {{ $last['date'] ?? '' }}: {{ \App\Support\Money::display($total, $currency) }}. {{ __('Days without data are left as gaps.') }}">
            <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                <line class="earnings-chart-grid" x1="0" x2="100" y1="4" y2="4" />
                <line class="earnings-chart-grid" x1="0" x2="100" y1="52" y2="52" />
                <line class="earnings-chart-grid earnings-chart-base" x1="0" x2="100" y1="100" y2="100" />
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
            <div class="earnings-chart-tip" data-chart-tip hidden></div>
        </div>
    </div>
    <div class="earnings-chart-axis" aria-hidden="true">
        <span>{{ $first ? \Carbon\CarbonImmutable::parse($first['date'])->translatedFormat('j M') : '' }}</span>
        <span>{{ $points->count() > 2 ? \Carbon\CarbonImmutable::parse($points[intdiv($points->count(), 2)]['date'])->translatedFormat('j M') : '' }}</span>
        <span>{{ $last ? (\Carbon\CarbonImmutable::parse($last['date'])->isToday() ? __('Today') : \Carbon\CarbonImmutable::parse($last['date'])->translatedFormat('j M')) : '' }}</span>
    </div>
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
                    <td class="money">{{ $point['earnings_minor'] === null ? '—' : \App\Support\Money::display((int) $point['earnings_minor'], $currency) }}</td>
                    <td>{{ __($point['earnings_minor'] === null ? 'No data' : (($point['estimated'] ?? false) ? 'Estimated' : 'Finalized')) }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</details>
