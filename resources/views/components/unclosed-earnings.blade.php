@props(['periods'])
@if($periods->isNotEmpty())
<article class="workspace-section">
    <div class="workspace-heading"><div><h2>{{ __('Earnings awaiting monthly close') }}</h2></div></div>
    <p class="muted">{{ __('Publisher earnings after the platform share. Finance must complete reconciliation and monthly close before these amounts become statement balances.') }}</p>
    <div class="table-wrap"><table>
        <thead><tr><th>{{ __('Period') }}</th><th>{{ __('Currency') }}</th><th>{{ __('Finalized source earnings') }}</th><th>{{ __('Estimates awaiting finalization') }}</th><th>{{ __('Status') }}</th></tr></thead>
        <tbody>@foreach($periods as $period)
            <tr><td>{{ $period['period_key'] }}</td><td>{{ $period['currency'] }}</td>
                <td class="money">{{ \App\Support\Money::formatMinor($period['finalized_earnings_minor']) }}</td>
                <td class="money">{{ \App\Support\Money::formatMinor($period['estimated_earnings_minor']) }}</td>
                <td>{{ __('Awaiting monthly close') }}</td></tr>
        @endforeach</tbody>
    </table></div>
</article>
@endif
