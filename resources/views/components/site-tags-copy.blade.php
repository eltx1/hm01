@props(['site'])
@php($message = app(\App\Services\Sites\SiteInstallationMessage::class)->forSite($site))
<div class="site-tags-copy">
    <button class="hm-button-primary" type="button" data-copy-target="site-tags-message-{{ $site->id }}" data-copy-done="{{ __('Copied — ready to paste') }}">{{ __('Copy tags') }}</button>
    <span class="muted">{{ trans_choice('{0} Loader only, no active ad codes yet|{1} Loader + 1 active ad code|[2,*] Loader + :count active ad codes', $message['codes'], ['count' => $message['codes']]) }}@if($message['automatic']) · {{ trans_choice('{1} 1 automatic ad|[2,*] :count automatic ads', $message['automatic'], ['count' => $message['automatic']]) }}@endif · {{ __('one message for the publisher') }}</span>
    <textarea id="site-tags-message-{{ $site->id }}" hidden readonly aria-hidden="true">{{ $message['text'] }}</textarea>
</div>
