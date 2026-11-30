@extends('layouts.admin')
@section('title', 'Websites')
@section('heading', 'Websites')
@section('content')
<section class="hero">
    <div>
        <h2>{{ __('Your websites') }}</h2>
        <p>{{ __('Open a website to see its setup, ads.txt, health and ad codes.') }}</p>
    </div>
    @if(auth()->user()->hasPermission('sites.manage'))
        <a class="hm-button-primary button-link" href="{{ route('publisher.sites.create') }}">{{ __('Add website') }}</a>
    @endif
</section>

@if($sites->count() === 0)
    <x-empty-state title="No websites yet" description="Add your first website to begin verification and monetization setup.">
        @if(auth()->user()->hasPermission('sites.manage'))<a class="hm-button-primary button-link" href="{{ route('publisher.sites.create') }}">{{ __('Add your first website') }}</a>@endif
    </x-empty-state>
@else
    <div class="publisher-site-grid">
        @foreach($sites as $site)
            @php
                $nextStep = match ($site->status) {
                    \App\Enums\SiteStatus::Draft, \App\Enums\SiteStatus::PendingVerification => 'Finish setup and verification',
                    \App\Enums\SiteStatus::PendingReview => 'Horus review is in progress',
                    \App\Enums\SiteStatus::Approved, \App\Enums\SiteStatus::Active => 'View monetization, reports and ad codes',
                    \App\Enums\SiteStatus::Suspended => 'Review the website status and required action',
                    default => 'Open website details',
                };
            @endphp
            <article class="publisher-site-card">
                <div class="workspace-heading">
                    <div><p class="eyebrow">{{ $site->primary_domain }}</p><h2>{{ $site->display_name }}</h2></div>
                    <x-status-badge :status="$site->status" />
                </div>
                <p>{{ $nextStep }}</p>
                <div class="site-card-meta">
                    <span>Serving: {{ str($site->serving_mode->value)->replace('_', ' ')->label() }}</span>
                </div>
                <a class="hm-button-secondary button-link" href="{{ route('publisher.sites.show', $site) }}">{{ __('Open website →') }}</a>
            </article>
        @endforeach
    </div>
    {{ $sites->links() }}
@endif
@endsection
