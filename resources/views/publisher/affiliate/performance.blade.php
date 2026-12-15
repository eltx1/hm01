@use('App\Services\Reporting\PerformanceMetrics')
@use('App\Support\Money')
@php
    $metrics = ['impressions', 'ecpm_minor', 'clicks', 'ctr_bp'];
    $filters = ['month' => $month, 'referral' => $activity['selected']];
@endphp
<article class="workspace-section" id="referral-performance" aria-labelledby="referral-performance-title">
    <div class="workspace-heading">
        <div>
            <p class="eyebrow"><bdi dir="ltr">{{ $month }}</bdi></p>
            <h2 id="referral-performance-title">{{ __('Referral performance') }}</h2>
        </div>
        <nav class="referral-interval" aria-label="{{ __('Report interval') }}">
            @foreach(['daily' => 'Daily', 'weekly' => 'Weekly'] as $interval => $label)
                <a href="{{ route('publisher.affiliate.index', $filters + ['interval' => $interval]) }}#referral-performance"
                    @if($activity['weekly'] === ($interval === 'weekly')) aria-current="page" @endif>{{ __($label) }}</a>
            @endforeach
        </nav>
    </div>
    @if($activity['options']->count() > 1)
        <form method="GET" action="{{ route('publisher.affiliate.index') }}#referral-performance" class="referral-filter">
            <input type="hidden" name="month" value="{{ $month }}">
            <input type="hidden" name="interval" value="{{ $activity['weekly'] ? 'weekly' : 'daily' }}">
            <select name="referral" aria-label="{{ __('Referred Publisher') }}" class="hm-input">
                <option value="">{{ __('All referred publishers') }}</option>
                @foreach($activity['options'] as $id => $name)
                    <option value="{{ $id }}" @selected($activity['selected'] === $id)>{{ $name }}</option>
                @endforeach
            </select>
            <button type="submit" class="hm-button-secondary">{{ __('Filter') }}</button>
        </form>
    @endif
    @if($missingDetails)
        <p class="notice">{{ __('Some finalized earnings have no matching daily breakdown. See finalized affiliate earnings for the recorded amounts.') }}</p>
    @endif
    @if($activity['rows']->isEmpty())
        <p class="muted">{{ __('No daily reports for your referral dates this month.') }}</p>
    @else
        @if($activity['weekly'])
            <p class="table-note">{{ __('Weeks run Monday to Sunday. Dates show the first and last reported days within this month and your referral period.') }}</p>
        @endif
        <div class="table-wrap referral-table referral-detail">
            <table aria-labelledby="referral-performance-title">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Publisher') }} · {{ __('Period') }}</th>
                        @foreach($metrics as $metric)
                            <th scope="col">{{ __(PerformanceMetrics::label($metric)) }}</th>
                        @endforeach
                        <th scope="col">{{ __('Net revenue') }}</th>
                        <th scope="col">{{ __('Your commission') }}</th>
                    </tr>
                </thead>
                @foreach(['tbody' => $activity['rows'], 'tfoot' => $activity['totals']] as $section => $items)
                    <{{ $section }}>
                    @foreach($items as $row)
                        <tr>
                            <th scope="row">
                                @if($section === 'tbody')
                                    <strong dir="auto">{{ $row['name'] }}</strong>
                                    <span class="table-note" dir="ltr">{{ $row['from'] }}@if($row['to'] !== $row['from']) – {{ $row['to'] }}@endif</span>
                                @else
                                    {{ __('Period total') }}
                                @endif
                                <span class="table-note">{{ $row['currency'] }} · {{ __($row['final'] ? 'Finalized' : 'Estimated') }}</span>
                            </th>
                            @foreach($metrics as $metric)
                                <td data-label="{{ __(PerformanceMetrics::label($metric)) }}" dir="ltr">{{ PerformanceMetrics::display($metric, $row[$metric]) }}</td>
                            @endforeach
                            <td data-label="{{ __('Net revenue') }}" dir="ltr">{{ Money::formatMinor($row['basis']) }}</td>
                            <td data-label="{{ __('Your commission') }}" dir="ltr">
                                <strong>{{ Money::formatMinor($row['commission']) }}</strong>
                                @if($section === 'tbody')
                                    <span class="table-note">{{ implode(' · ', array_map(fn ($rate) => number_format($rate / 100, 2).'%', $row['rates'])) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </{{ $section }}>
                @endforeach
            </table>
        </div>
        {{ $activity['rows']->links() }}
        <p class="table-note">{{ __('CPM uses publisher net revenue per 1,000 impressions. A dash means a metric is unavailable. Daily commissions include rounding to match the monthly total.') }}</p>
    @endif
</article>
