@extends('layouts.admin')
@section('title', 'Support Tickets')
@section('heading', 'Support')
@section('content')
<section class="hero"><div><h2>{{ __('Your support workspace') }}</h2><p>{{ __('Ask for help and follow every reply in one place.') }}</p></div>@if(auth()->user()->hasPermission('support.tickets.create'))<a class="hm-button-primary button-link" href="{{ route('support.tickets.create') }}">{{ __('Create ticket') }}</a>@endif</section>

<article class="workspace-section">
    <form method="get" class="form-grid">
        <label>{{ __('Search') }}<input class="hm-input" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Ticket number or subject"></label>
        <label>{{ __('Status') }}<select class="hm-input" name="status"><option value="">{{ __('All statuses') }}</option>@foreach(\App\Enums\SupportTicketStatus::cases() as $status)<option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ str($status->value)->replace('_', ' ')->title() }}</option>@endforeach</select></label>
        <div class="full status-row"><button class="hm-button-secondary">{{ __('Filter') }}</button><a class="text-link" href="{{ route('support.tickets.index') }}">{{ __('Reset') }}</a></div>
    </form>
</article>

<div class="table-wrap">
    <table>
        <thead><tr><th>{{ __('Ticket') }}</th><th>{{ __('Category') }}</th><th>{{ __('Status') }}</th><th>{{ __('Priority') }}</th><th>{{ __('SLA') }}</th><th>{{ __('Last activity') }}</th><th></th></tr></thead>
        <tbody>
        @forelse($tickets as $ticket)
            <tr>
                <td><strong>{{ $ticket->ticket_number }}</strong><span class="table-note">{{ $ticket->subject }}</span></td>
                <td>{{ $ticket->category->label() }}</td>
                <td><x-status-badge :status="$ticket->status" /></td>
                <td><x-status-badge :status="$ticket->priority" /></td>
                <td><x-status-badge :status="$ticket->firstResponseSlaStatus()" /><span class="table-note">{{ __('First response') }}</span></td>
                <td>{{ $ticket->updated_at->diffForHumans() }}<span class="table-note">{{ $ticket->assignee?->name ?: 'Horus queue' }}</span></td>
                <td><a class="text-link" href="{{ route('support.tickets.show', $ticket) }}">{{ __('Open') }}</a></td>
            </tr>
        @empty<tr><td colspan="7" class="muted">{{ __('No support tickets match this view.') }}</td></tr>@endforelse
        </tbody>
    </table>
</div>
<div class="workspace-section">{{ $tickets->links() }}</div>
@endsection
