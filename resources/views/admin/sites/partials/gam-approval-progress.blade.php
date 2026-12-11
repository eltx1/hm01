@php($steps = \App\Services\Sites\SiteGamApprovalService::steps($gamApproval))
@php($stateLabels = ['done' => __('Done'), 'running' => __('Running'), 'pending' => __('Waiting'), 'failed' => __('Failed'), 'warning' => __('Needs attention')])
@php($stateClasses = ['done' => 'status-badge-success', 'running' => 'status-badge-warning', 'pending' => 'status-badge-neutral', 'failed' => 'status-badge-danger', 'warning' => 'status-badge-warning'])
@php($jobLabels = ['QUEUED' => __('Queued'), 'RUNNING' => __('Running'), 'COMPLETE' => __('Complete'), 'FAILED' => __('Failed')])
<section class="gam-approval-progress" data-gam-approval-progress data-url="{{ route('admin.sites.gam-approval.show', $site) }}" data-status="{{ $gamApproval->status }}" aria-live="polite">
    <h3>{{ __('Google Ad Manager setup') }} · {{ $gamApproval->network_code }}</h3>
    <p class="status-row">
        <span @class(['status-badge', 'status-badge-success' => $gamApproval->status === 'COMPLETE', 'status-badge-danger' => $gamApproval->status === 'FAILED', 'status-badge-warning' => $gamApproval->isWorking()])>{{ $jobLabels[$gamApproval->status] ?? $gamApproval->status }}</span>
        <span class="muted">{{ $gamApproval->domain }}</span>
        @if($gamApproval->status === 'QUEUED' && $gamApproval->attempts > 0 && $gamApproval->next_attempt_at)
            <span class="muted">{{ __('Retry :attempt of 3 at :time', ['attempt' => $gamApproval->attempts + 1, 'time' => $gamApproval->next_attempt_at->format('H:i')]) }}</span>
        @elseif($gamApproval->isWorking())
            <span class="muted">{{ __('This panel updates by itself.') }}</span>
        @endif
    </p>
    @if($gamApproval->status === 'FAILED')
        @if($gamApproval->error)
            <p class="form-error" role="alert">{{ $gamApproval->error }}</p>
        @endif
        @if($site->status === \App\Enums\SiteStatus::PendingReview && auth()->user() && \App\Services\Sites\SiteGamApprovalService::authorized(auth()->user()))
            <form method="POST" action="{{ route('admin.sites.gam-approval.retry', $site) }}" class="inline-form" data-gam-approval-retry>
                @csrf
                <button class="hm-button-primary">{{ __('Retry setup') }}</button>
                <span class="muted">{{ __('Runs every step again on network :network. Steps that already finished are reused, not duplicated.', ['network' => $gamApproval->network_code]) }}</span>
            </form>
        @endif
    @endif
    <ol class="gam-approval-steps">
        @foreach($steps as $key => $step)
            <li data-step="{{ $key }}" data-state="{{ $step['state'] }}">
                <span @class(['status-badge', $stateClasses[$step['state']] ?? 'status-badge-neutral'])>{{ $stateLabels[$step['state']] ?? $step['state'] }}</span>
                <strong>{{ __($step['label']) }}</strong>
                @if($step['detail'])<span class="muted">{{ $step['detail'] }}</span>@endif
            </li>
        @endforeach
        <li data-step="urls" data-state="{{ $gamApproval->urls_confirmed_at ? 'done' : 'manual' }}">
            <span @class(['status-badge', $gamApproval->urls_confirmed_at ? 'status-badge-success' : 'status-badge-warning'])>{{ $gamApproval->urls_confirmed_at ? __('Done') : __('Manual step') }}</span>
            <strong>{{ __('Add the website twice in GAM URLs: Display · Branded and Video in-stream · Branded') }}</strong>
            <span class="muted">{{ __('Google offers no API for URLs. In network :network open Inventory → URLs → New URL, paste the domain, choose the inventory type and the Branded brand type, then save. Repeat for the second inventory type.', ['network' => $gamApproval->network_code]) }}</span>
            <span class="button-row">
                <code id="gam-url-domain-{{ $site->id }}">{{ $gamApproval->domain }}</code>
                <button class="hm-button-secondary" type="button" data-gam-copy="gam-url-domain-{{ $site->id }}" data-copied-label="{{ __('Copied') }}">{{ __('Copy domain') }}</button>
                <a class="hm-button-secondary button-link" href="https://admanager.google.com/{{ rawurlencode($gamApproval->network_code) }}" target="_blank" rel="noopener noreferrer">{{ __('Open Google Ad Manager') }}</a>
                <form method="POST" action="{{ route('admin.sites.gam-approval.urls', $site) }}" class="inline-form">
                    @csrf
                    <input type="hidden" name="done" value="{{ $gamApproval->urls_confirmed_at ? 0 : 1 }}">
                    <button class="{{ $gamApproval->urls_confirmed_at ? 'hm-button-secondary' : 'hm-button-primary' }}">{{ $gamApproval->urls_confirmed_at ? __('Reopen') : __('Mark as done') }}</button>
                </form>
            </span>
            @if($gamApproval->urls_confirmed_at)
                <span class="muted">{{ __('Marked done by :name at :time', ['name' => $gamApproval->urlsConfirmer?->name ?? __('an administrator'), 'time' => $gamApproval->urls_confirmed_at->format('Y-m-d H:i')]) }}</span>
            @endif
        </li>
    </ol>
</section>
