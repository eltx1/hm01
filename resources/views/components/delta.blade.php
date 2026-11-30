@props(['change', 'label' => null])
{{-- Percentage change badge. Null means there is nothing to compare with yet. --}}
@if($change !== null)
    @php($direction = $change > 0.05 ? 'up' : ($change < -0.05 ? 'down' : 'flat'))
    <span {{ $attributes->merge(['class' => 'delta delta-'.$direction]) }}><span aria-hidden="true">{{ ['up' => '▲', 'down' => '▼', 'flat' => '■'][$direction] }}</span> {{ number_format(abs($change), abs($change) >= 100 ? 0 : 1) }}%<span class="sr-only"> {{ __($direction === 'down' ? 'lower' : ($direction === 'up' ? 'higher' : 'unchanged')) }} {{ $label ?? __('vs previous 30 days') }}</span></span>
@endif
