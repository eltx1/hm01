@extends('layouts.admin')
@section('title', 'Affiliate referrals')
@section('heading', 'Affiliate referrals')
@section('content')
<section class="hero">
    <div>
        <h2>{{ __('Refer Publishers and earn from their finalized net Publisher earnings') }}</h2>
        <p>{{ __('You earn commission on the finalized earnings of publishers you refer. It never reduces what they are paid.') }}</p>
    </div>
    <span class="pill">{{ number_format($effectiveRateBp / 100, 2) }}%</span>
</section>

<section class="metric-grid">
    <article><p class="eyebrow">{{ __('Referred Publishers') }}</p><strong class="metric-small">{{ number_format($referralsCount) }}</strong></article>
    <article>
        <p class="eyebrow">{{ __('Affiliate earnings') }}</p>
        @forelse($earnedByCurrency as $total)
            <strong class="metric-small money">{{ $total->currency }} {{ \App\Support\Money::formatMinor((int) $total->total_minor) }}</strong>
        @empty
            <strong class="metric-small money">—</strong>
        @endforelse
        <span class="table-note">{{ __('Finalized totals are kept separate by currency') }}</span>
    </article>
    <article><p class="eyebrow">{{ __('Current commission') }}</p><strong class="metric-small">{{ number_format($effectiveRateBp / 100, 2) }}%</strong><span class="table-note">@if($nextRateBp !== $effectiveRateBp){{ __(':rate% from :date UTC', ['rate' => number_format($nextRateBp / 100, 2), 'date' => today()->addDay()->toDateString()]) }}@else{{ __('Applied to publisher net revenue') }}@endif</span></article>
</section>

<article>
    <h2>{{ __('Share this link with Publishers you invite') }}</h2>
    <div class="form-stack">
        <input class="hm-input" value="{{ $referralUrl }}" readonly onclick="this.select()" aria-label="Publisher referral link">
        <p class="table-note">{{ __('Referral code:') }} <strong>{{ $publisher->referral_code }}</strong></p>
    </div>
</article>

<article class="workspace-section" id="referral-summary">
    <div class="workspace-heading">
        <div>
            <h2>{{ __('Estimated referral earnings') }}</h2>
            @if($activity['rows']->isNotEmpty())
                <a class="text-link" href="#referral-performance">{{ __('Referral performance') }} ↓</a>
            @endif
        </div>
        <form method="GET" action="{{ route('publisher.affiliate.index') }}#referral-summary" class="inline-form">
            @if($activity['weekly'])<input type="hidden" name="interval" value="weekly">@endif
            @if($activity['selected'])<input type="hidden" name="referral" value="{{ $activity['selected'] }}">@endif
            <select name="month" aria-label="{{ __('Report month') }}" class="hm-input">
                @foreach($months as $key)
                    <option value="{{ $key }}" @selected($month === $key)>{{ $key }}</option>
                @endforeach
            </select>
            <button class="hm-button-secondary" type="submit">{{ __('Show month') }}</button>
        </form>
    </div>
    <p class="muted">{{ __('Only earnings during your referral dates count. Estimates may change. Your balance is credited when the month closes.') }}</p>
    @if($preview)
        @if(collect($preview)->contains('currency', null))
            <p class="table-note">{{ __('Net revenue and commission appear after the first report dated on or after the referral start date.') }}</p>
        @endif
        <div class="table-wrap referral-table referral-summary">
            <table>
                <thead><tr><th>{{ __('Publisher') }}</th><th>{{ __('Net revenue') }}</th><th>{{ __('Rate') }}</th><th>{{ __('Your commission') }}</th></tr></thead>
                <tbody>
                @foreach($preview as $row)
                    <tr>
                        <td>
                            <strong>{{ $row['name'] }}</strong>
                            <span class="table-note">
                                @if($row['state'] === 'scheduled')
                                    {{ __('Starts :date UTC', ['date' => $row['date']]) }}
                                @elseif($row['state'] === 'waiting')
                                    {{ __('Awaiting first report') }}
                                @else
                                    {{ __('Latest report :date', ['date' => $row['date']]) }}
                                @endif
                            </span>
                        </td>
                        <td class="money" data-label="{{ __('Net revenue') }}" dir="ltr">{{ $row['basis'] === null ? '—' : $row['currency'].' '.\App\Support\Money::formatMinor($row['basis']) }}</td>
                        <td data-label="{{ __('Rate') }}" dir="ltr">{{ number_format($row['rate'] / 100, 2) }}%</td>
                        <td class="money" data-label="{{ __('Your commission') }}" dir="ltr">{{ $row['commission'] === null ? '—' : $row['currency'].' '.\App\Support\Money::formatMinor($row['commission']) }}</td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot>
                @foreach(collect($preview)->whereNotNull('currency')->groupBy('currency') as $currency => $group)
                    <tr><th>{{ __('Total') }}</th><td data-label="{{ __('Net revenue') }}" dir="ltr">{{ $currency }} {{ \App\Support\Money::formatMinor($group->sum('basis')) }}</td><td></td><th data-label="{{ __('Your commission') }}" dir="ltr">{{ $currency }} {{ \App\Support\Money::formatMinor($group->sum('commission')) }}</th></tr>
                @endforeach
                </tfoot>
            </table>
        </div>
    @else
        <p class="table-note">{{ __('No pending earnings for :month. Closed months appear under finalized affiliate earnings.', ['month' => $month]) }}</p>
    @endif
</article>

@include('publisher.affiliate.performance')

<section class="workspace-section">
    <div class="workspace-heading">
        <div><h2>{{ __('Publishers registered under your account') }}</h2></div>
    </div>
    @if($referrals->count())
        <div class="table-wrap">
            <table>
                <thead><tr><th>{{ __('Publisher') }}</th><th>{{ __('Joined referral program') }}</th><th>{{ __('Account status') }}</th><th>{{ __('Website setup progress') }}</th></tr></thead>
                <tbody>
                @foreach($referrals as $referral)
                    <tr>
                        <td><strong>{{ $referral->display_name }}</strong></td>
                        <td>{{ $referral->referred_at?->toDateString() ?? '—' }} @if($referral->referred_at?->isFuture())<span class="pill">{{ __('Scheduled') }}</span>@endif</td>
                        <td><x-status-badge :status="$referral->status" /></td>
                        <td>{{ $referral->active_sites_count }} active website(s) · {{ $referral->setup_sites_count }} awaiting setup or review</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $referrals->links() }}
    @else
        <x-empty-state title="No referred Publishers yet" description="Publishers who create an account from your referral link will appear here." />
    @endif
</section>

<section class="workspace-section">
    <div class="workspace-heading">
        <div><h2>{{ __('Finalized affiliate earnings') }}</h2></div>
    </div>
    @if($commissions->count())
        <div class="table-wrap">
            <table>
                <thead><tr><th>{{ __('Period') }}</th><th>{{ __('Referred Publisher') }}</th><th>{{ __('Net revenue') }}</th><th>{{ __('Rate') }}</th><th>{{ __('Commission') }}</th><th>{{ __('Status') }}</th></tr></thead>
                <tbody>
                @foreach($commissions as $commission)
                    <tr>
                        <td>{{ $commission->period?->period_key ?? '—' }}</td>
                        <td>{{ $commission->referredPublisher?->display_name ?? 'Publisher' }}</td>
                        <td class="money">{{ $commission->currency }} {{ \App\Support\Money::formatMinor((int) $commission->basis_minor) }}</td>
                        <td>{{ number_format($commission->commission_rate_bp / 100, 2) }}%</td>
                        <td class="money">{{ $commission->currency }} {{ \App\Support\Money::formatMinor((int) $commission->commission_minor) }}</td>
                        <td><x-status-badge :status="$commission->status" /></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $commissions->links() }}
    @else
        <x-empty-state title="No affiliate earnings yet" description="When a referred Publisher has finalized Publisher earnings, the commission will be recorded here and included in your statement balance." />
    @endif
</section>
@endsection
