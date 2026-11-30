@extends('layouts.admin')
@section('title', 'Statements & invoices')
@section('heading', 'Statements & invoices')
@section('content')
@include('publisher.finance._tabs')
<section class="hero"><div><h2>{{ __('Statements & invoices') }}</h2><p>{{ __('Open a month to see its earnings, upload your invoice or follow its payment.') }}</p></div></section>
<div class="table-wrap">
    <table>
        <caption class="sr-only">{{ __('Monthly statements and invoice progress') }}</caption>
        <thead><tr><th scope="col">{{ __('Month / statement') }}</th><th scope="col">{{ __('Earnings') }}</th><th scope="col">{{ __('Paid') }}</th><th scope="col">{{ __('Balance due') }}</th><th scope="col">{{ __('Invoice') }}</th><th scope="col">{{ __('Details') }}</th></tr></thead>
        <tbody>
        @forelse($statements as $statement)
            <tr>
                <th scope="row"><strong>{{ $statement['period_key'] }} · {{ $statement['currency'] }}</strong><span class="table-note">{{ $statement['statement_number'] }}</span><x-status-badge :status="$statement['status']" /></th>
                <td class="money">{{ $statement['currency'] }} {{ \App\Support\Money::formatMinor((int) $statement['publisher_earnings_minor']) }}<span class="table-note">Referral: {{ \App\Support\Money::formatMinor((int) $statement['affiliate_earnings_minor']) }}</span></td>
                <td class="money">{{ $statement['currency'] }} {{ \App\Support\Money::formatMinor((int) $statement['paid_minor']) }}</td>
                <td class="money">{{ $statement['currency'] }} {{ \App\Support\Money::formatMinor((int) $statement['balance_due_minor']) }}<span class="table-note">Carry-forward: {{ \App\Support\Money::formatMinor((int) $statement['carry_forward_minor']) }}</span></td>
                <td><x-status-badge :status="$statement['publisher_invoice_status']" /></td>
                <td><a class="section-anchor" href="{{ route('publisher.finance.statements.show', $statement['id']) }}">{{ __('View statement →') }}</a></td>
            </tr>
        @empty
            <tr><td colspan="6">{{ __('Statements appear after a financial period is finalized.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
