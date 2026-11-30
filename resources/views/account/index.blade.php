@extends(auth()->user()->isActive() ? 'layouts.admin' : 'layouts.applicant')
@section('title', 'Account')
@section('heading', 'Account & Security')
@section('content')
@include('account._tabs')

<section class="hero" aria-labelledby="account-overview-title">
    <div>
        <h2 id="account-overview-title">{{ __('Your Horus Media account') }}</h2>
        <p>{{ __('Your profile, password and signed-in sessions.') }}</p>
    </div>
</section>

<div class="cards account-summary-grid">
    <article>
        <p class="eyebrow">{{ __('Profile') }}</p>
        <h3>{{ $user->name }}</h3>
        <p>{{ $user->email }}</p>
        <a class="section-anchor" href="{{ route('account.profile.edit') }}">{{ __('Manage profile') }}</a>
    </article>
    <article>
        <p class="eyebrow">{{ __('Access role') }}</p>
        <h3>{{ $user->roles->pluck('name')->join(', ') ?: 'No role assigned' }}</h3>
        <p>{{ $user->hasRole(\App\Enums\RoleName::SuperAdmin->value) ? 'Horus Media super administrator role.' : 'Access is controlled by the roles assigned to this account.' }}</p>
    </article>
    <article>
        <p class="eyebrow">{{ __('Active sessions') }}</p>
        <h3>{{ $sessionCount }}</h3>
        <p>{{ __('Review this browser and other currently active sessions without exposing session tokens.') }}</p>
        <a class="section-anchor" href="{{ route('account.security') }}#sessions">{{ __('Review sessions') }}</a>
    </article>
</div>
@endsection
