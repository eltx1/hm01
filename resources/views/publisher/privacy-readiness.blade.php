<article id="privacy-readiness" class="workspace-section">
    <div class="workspace-heading">
        <div>
            <p class="eyebrow">{{ $internal ? 'Privacy, CMP & consent evidence' : 'Privacy & consent' }}</p>
            <h2>{{ $internal ? 'Privacy Readiness' : 'Privacy readiness' }}</h2>
            <p>{{ $internal ? 'The current Loader does not run privacy diagnostics. Stored browser evidence is shown separately from settings and manual CMP checks.' : 'Review your consent settings and any previous browser evidence.' }}</p>
        </div>
        <x-status-badge :status="$privacyReadiness['overall']['status']" />
    </div>
    <div class="status-row">
        <span class="pill">{{ $privacyReadiness['overall']['configuration_state'] }}</span>
        <span class="pill">{{ $privacyReadiness['overall']['live_state'] }}</span>
        <span class="pill">Last observation {{ $privacyReadiness['last_verified'] ?: 'never' }}</span>
    </div>

    @php($privacySections = $internal
        ? ['configuration' => 'Configuration', 'live' => 'Browser evidence', 'tcf' => 'TCF', 'gpp' => 'GPP', 'gpc' => 'GPC', 'prebid' => 'Prebid', 'google' => 'Google CMP Evidence', 'providers' => 'Provider Privacy Findings']
        : ['configuration' => 'Configuration', 'live' => 'Browser evidence', 'google' => 'Google consent readiness'])
    <div class="health-grid" style="margin-top:1rem">
        @foreach($privacySections as $key => $label)
        <div>
            <span class="muted">{{ $label }}</span>
            <x-status-badge :status="data_get($privacyReadiness, 'sections.'.$key.'.status', 'UNKNOWN')" />
            @if($internal)
            <details><summary>{{ __('Evidence details') }}</summary><dl>
                @foreach(data_get($privacyReadiness, 'sections.'.$key.'.details', []) as $detailKey => $detailValue)
                    <dt>{{ str($detailKey)->replace('_', ' ')->label() }}</dt>
                    <dd>{{ is_array($detailValue) ? json_encode($detailValue, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ($detailValue === null ? '—' : (is_bool($detailValue) ? ($detailValue ? 'Yes' : 'No') : $detailValue)) }}</dd>
                @endforeach
            </dl></details>
            @endif
        </div>
        @endforeach
    </div>

    @if($internal)
        @foreach($privacyReadiness['findings'] as $finding)
            <p class="{{ $finding['status'] === 'BLOCKED' ? 'error' : 'muted' }}"><strong>{{ $finding['code'] }}</strong>: {{ $finding['message'] }}</p>
        @endforeach
        @if(auth()->user()->hasPermission('configs.manage'))
        <section class="detail-grid">
            <div>
                <h3>{{ __('Review consent on the website') }}</h3>
                <p class="muted">Check the consent flow on the published site and verify the provider settings. Record Google CMP evidence here when relevant. This does not verify browser behavior automatically.</p>
            </div>
            <form class="form-stack" method="POST" action="{{ route('admin.sites.google-cmp-evidence.update', $site) }}">@csrf @method('PUT')
                <h3>{{ __('Google CMP operator evidence') }}</h3>
                <input type="hidden" name="environment" value="PRODUCTION">
                <label>{{ __('CMP name') }}<input class="hm-input" name="cmp_name" value="{{ data_get($privacyReadiness, 'sections.google.details.cmp_name') }}" required></label>
                <label>{{ __('TCF CMP ID') }}<input class="hm-input" type="number" min="0" name="tcf_cmp_id" value="{{ data_get($privacyReadiness, 'sections.google.details.tcf_cmp_id') }}" required></label>
                <label>{{ __('Platform') }}<select class="hm-input" name="platform">@foreach(['WEB','APP','CTV','WEB_AND_APP','WEB_APP_CTV'] as $platform)<option @selected(data_get($privacyReadiness, 'sections.google.details.platform') === $platform)>{{ $platform }}</option>@endforeach</select></label>
                <label>{{ __('Last verification date') }}<input class="hm-input" type="date" name="last_verification_date" value="{{ data_get($privacyReadiness, 'sections.google.details.last_verification_date') }}" required></label>
                <label>{{ __('Operator status') }}<select class="hm-input" name="operator_verification_status"><option>{{ __('NOT_VERIFIED') }}</option><option @selected(data_get($privacyReadiness, 'sections.google.details.evidence_status') === 'VERIFIED')>{{ __('VERIFIED') }}</option></select></label>
                <button class="hm-button-secondary">{{ __('Record evidence') }}</button>
            </form>
        </section>
        @endif
    @else
        <p class="muted">{{ __('Horus Media manages provider-internal privacy configuration and verification details.') }}</p>
    @endif
</article>
