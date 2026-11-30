@extends('layouts.admin')
@section('title', 'Monetization health')
@section('heading', 'Monetization health')
@section('content')
<section class="hero">
    <div>
        <h2>{{ __('Can my ads serve?') }}</h2>
        <p>{{ __('Each website shows one overall answer first, followed by the exact item to fix when action is needed.') }}</p>
        <p class="muted">{{ __('Open a website to see its setup details or ad codes.') }}</p>
    </div>
</section>

@forelse($sites as $site)
    @php($state = $health->get($site->id))
    <article class="workspace-section">
        <div class="workspace-heading">
            <div>
                <p class="eyebrow">{{ $site->primary_domain }}</p>
                <h2>{{ $site->display_name }}</h2>
                <p>{{ $state['overall']['reason'] }}</p>
            </div>
            <div>
                <x-status-badge :status="$state['overall']['status']" />
                <a class="hm-button-secondary button-link" href="{{ route('publisher.sites.show', $site) }}">{{ __('Open website') }}</a>
            </div>
        </div>
        <div class="health-grid">
            @foreach($state['modules'] as $module)
                <div>
                    <span class="muted">{{ $module['title'] }} · {{ $module['dependency'] }}</span>
                    <x-status-badge :status="$module['status']" />
                    <small>{{ $module['reason'] }}</small>
                    @if($module['action_required'])
                        <small><strong>{{ __('Next action:') }}</strong> {{ $module['action_required'] }}</small>
                    @endif
                </div>
            @endforeach
        </div>
    </article>
@empty
    <section><p>{{ __('No websites are available yet. Add a website to begin monetization readiness.') }}</p></section>
@endforelse

{{ $sites->links() }}
@endsection
