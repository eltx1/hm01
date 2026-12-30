@extends('layouts.admin')
@section('title', ucfirst($kind).'s')
@section('heading', ucfirst($kind).'s')
@section('content')
@if($kind === 'publisher')
    <form class="form-grid directory-search" method="POST" action="{{ route('admin.publishers.search') }}" role="search" aria-label="Search publishers">
        @csrf
        <label for="publisher-query">Find a publisher
            <input id="publisher-query" class="hm-input" type="search" name="q" value="{{ $term }}" maxlength="255" placeholder="Email, name, domain or ID" autocomplete="off" autocapitalize="none" spellcheck="false" enterkeyhint="search">
        </label>
        <label for="publisher-status">Status
            <select id="publisher-status" class="hm-input" name="status">
                <option value="">All statuses</option>
                @foreach(\App\Enums\AccountStatus::cases() as $status)
                    <option value="{{ $status->value }}" @selected($activeStatus === $status->value)>{{ $status->name }}</option>
                @endforeach
            </select>
        </label>
        <div class="directory-buttons">
            <button type="submit" class="hm-button-primary">Search</button>
            <a class="hm-button-secondary" href="{{ route('admin.publishers.index') }}">Clear filters</a>
        </div>
    </form>
@endif
<div class="section-heading {{ $kind === 'publisher' ? 'directory-heading' : '' }}">
    <div>@if($kind === 'publisher'){{ number_format($accounts->total()) }} {{ Str::plural('publisher', $accounts->total()) }}@endif</div>
    @if(auth()->user()->hasPermission($kind.'s.manage'))<a class="hm-button-primary button-link" href="{{ route('admin.'.$kind.'s.create') }}">New {{ $kind }}</a>@endif
</div>
@if($kind === 'publisher' && $accounts->isEmpty())
    <x-empty-state title="No publishers found" description="Try a shorter search or choose another status." />
@else
<div class="table-wrap {{ $kind === 'publisher' ? 'directory-rows' : '' }}">
    <table>
        <thead><tr><th scope="col">Name</th><th scope="col">Organization</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
        <tbody>
        @foreach($accounts as $account)
            <tr>
                <td>
                    @if($kind === 'publisher')
                        <a href="{{ route('admin.publishers.show', $account) }}">{{ $account->display_name }}</a>
                    @else
                        {{ $account->display_name }}
                    @endif
                </td>
                <td @class(['directory-repeat' => $kind === 'publisher' && $account->display_name === $account->organization->name])>{{ $account->organization->name }}</td>
                <td><x-status-badge :status="$account->status" /></td>
                <td>
                    @if($kind === 'publisher')<a href="{{ route('admin.publishers.show', $account) }}">Publisher 360</a>@endif
                    @if(auth()->user()->hasPermission($kind.'s.manage'))
                        @if($kind === 'publisher')·@endif <a href="{{ route('admin.'.$kind.'s.edit', $account) }}">Edit</a>
                    @endif
                    @if($kind === 'publisher' && auth()->user()->hasPermission('contracts.view'))
                        · <a href="{{ route('admin.publishers.contracts.index', $account) }}">Commercial terms</a>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@if($kind === 'publisher' && $term !== '')
    @if($accounts->hasPages())
        {{-- Keep the search term out of browser history, request URLs and access logs. --}}
        <form class="inline-form" method="POST" action="{{ route('admin.publishers.search') }}" aria-label="Publisher pages">
            @csrf
            <input type="hidden" name="q" value="{{ $term }}">
            <input type="hidden" name="status" value="{{ $activeStatus }}">
            <button class="hm-button-secondary" name="page" value="{{ $accounts->currentPage() - 1 }}" @disabled($accounts->onFirstPage())>Previous</button>
            <span>Page {{ $accounts->currentPage() }} of {{ $accounts->lastPage() }}</span>
            <button class="hm-button-secondary" name="page" value="{{ $accounts->currentPage() + 1 }}" @disabled(! $accounts->hasMorePages())>Next</button>
        </form>
    @endif
@else
    {{ $accounts->withPath(route('admin.'.$kind.'s.index'))->links() }}
@endif
@endif
@endsection
