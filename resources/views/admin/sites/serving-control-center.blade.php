<article id="serving-control-center" class="workspace-section">
    @if(auth()->user()->hasPermission('configs.view'))<a class="section-anchor" href="{{ route('admin.sites.config.history', $site) }}">Configuration history and selected-field differences</a>@endif
    <div class="workspace-heading">
        <div><p class="eyebrow">Multi-engine serving</p><h2>Serving Control Center</h2><p class="muted">Eligibility uses the confirmed site configuration and current platform controls. Saved settings can differ until delivery. Browser execution and revenue require separate evidence.</p></div>
        @if(auth()->user()->hasPermission('operations.view'))<div><a class="section-anchor" href="{{ route('admin.operations.index') }}">Open Operations</a> · <a class="section-anchor" href="{{ route('admin.sites.performance.show', $site) }}">Performance observations</a></div>@endif
    </div>

    @php
        $engineCards = [
            ['key' => 'AD_SERVING', 'settings' => $servingOverview['master'], 'title' => 'MASTER AD SERVING', 'detail' => 'Stops every serving engine for this website.'],
            ['key' => 'GAM', 'settings' => $servingOverview['gam'], 'title' => 'GAM', 'detail' => $servingOverview['gam']['connection'] ? $servingOverview['gam']['mode'].' · '.$servingOverview['gam']['connection'] : $servingOverview['gam']['mode'].' · optional/not configured'],
            ['key' => 'PREBID', 'settings' => $servingOverview['prebid'], 'title' => 'PREBID', 'detail' => 'The published Loader does not run Prebid auctions. Configured '.$servingOverview['prebid']['configured_mode'].' · resolved '.$servingOverview['prebid']['resolved_mode'].' · build '.($servingOverview['prebid']['build'] ?: '—')],
            ['key' => 'DIRECT_JS', 'settings' => $servingOverview['direct_js'], 'title' => 'DIRECT JS', 'detail' => 'Configured · '.count((array) $servingOverview['direct_js']['networks']).' network(s) · '.$servingOverview['direct_js']['placements'].' placement(s)'],
        ];
        $trafficGateSiteState = $site->servingSettings?->traffic_gate_state?->value ?? 'INHERIT';
        $trafficGateSitePolicy = $site->servingSettings?->traffic_gate_policy?->value ?? 'INHERIT';
        $trafficGateGlobalState = config('traffic_gate.enabled') ? 'ENABLED' : 'DISABLED';
        $trafficGateLastUpdate = $site->servingSettings?->updated_at ?? $site->siteConfig?->updated_at;
        $trafficGateStaticStatus = $productionVersion?->deliveryItem?->status?->value ?? 'NOT PUBLISHED';
    @endphp

    <div class="health-grid">
        @foreach($engineCards as $engine)
            <div>
                <span class="muted">{{ $engine['title'] }}</span>
                <strong class="metric-small">Eligibility · {{ $engine['settings']['status'] }}</strong>
                <small>Settings · {{ $engine['settings']['configured'] }}</small>
                <x-status-badge :status="$engine['settings']['health']" />
                <small>{{ $engine['detail'] }}</small>
                @if(auth()->user()->hasPermission('operations.manage') && $engine['key'] !== 'PREBID' && $engine['settings']['configured'] !== 'NOT_CONFIGURED')
                    <form method="POST" action="{{ route('admin.operations.controls') }}" class="form-stack" style="margin-top:.75rem">
                        @csrf
                        <input type="hidden" name="scope_type" value="SITE">
                        <input type="hidden" name="scope_id" value="{{ $site->id }}">
                        <input type="hidden" name="control_key" value="{{ $engine['key'] }}">
                        <input type="hidden" name="is_disabled" value="{{ $engine['settings']['site_disabled'] ? 0 : 1 }}">
                        <input class="hm-input" name="reason" minlength="8" maxlength="2000" placeholder="Required operational reason" required>
                        <input class="hm-input" type="password" name="current_password" autocomplete="current-password" placeholder="Current password" required>
                        <button class="{{ $engine['settings']['site_disabled'] ? 'hm-button-secondary' : 'hm-button-danger' }}">{{ $engine['settings']['site_disabled'] ? 'Clear site pause' : 'Pause for this site' }}</button>
                    </form>
                @endif
            </div>
        @endforeach
    </div>

    <div class="workspace-heading" style="margin-top:1.5rem">
        <div>
            <p class="eyebrow">Traffic verification</p>
            <h3>Traffic Gate</h3>
            <p class="muted">When the gate is enabled, advertising requires a server-verified PASS. A failed check leaves the page available without starting ads.</p>
        </div>
        <div class="status-row"><x-status-badge :status="$trafficGate->enabled ? 'ENABLED' : 'DISABLED'" /><x-status-badge :status="$trafficGate->readiness->value" /></div>
    </div>
    <div class="detail-grid">
        <div>
            <dl>
                <dt>Global state</dt><dd>{{ $trafficGateGlobalState }}</dd>
                <dt>Site override</dt><dd>{{ $trafficGateSiteState }}</dd>
                <dt>Effective state</dt><dd>{{ $trafficGate->enabled ? 'ENABLED' : 'DISABLED' }}</dd>
                <dt>Effective policy</dt><dd>{{ $trafficGate->policy->value }}</dd>
                <dt>Gate origin</dt><dd><code>{{ $trafficGate->gateOrigin ?: 'Not ready' }}</code></dd>
                <dt>Last configuration update</dt><dd>{{ $trafficGateLastUpdate ?: 'No Site override update recorded' }}</dd>
                <dt>Static publication status</dt><dd><x-status-badge :status="$trafficGateStaticStatus" /></dd>
                <dt>Global timings</dt><dd>{{ $trafficGate->initialWaitMs }} / {{ $trafficGate->maxWaitMs }} / {{ $trafficGate->retryIntervalMs }} milliseconds</dd>
            </dl>
            @if(auth()->user()->hasPermission('traffic_gate.manage'))<a class="hm-button-secondary button-link" href="{{ route('admin.operations.traffic-quality') }}">Open Traffic Quality Control Center</a>@endif
        </div>
        <div>
            @if(auth()->user()->hasPermission('traffic_gate.manage'))
                <form method="POST" action="{{ route('admin.sites.traffic-gate', $site) }}" class="form-stack">
                    @csrf
                    <label>Site gate state
                        <select class="hm-input" name="traffic_gate_state">
                            @foreach(\App\Enums\TrafficGateSiteState::cases() as $state)
                                <option value="{{ $state->value }}" @selected($trafficGateSiteState === $state->value)>{{ $state->value }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Site policy
                        <select class="hm-input" name="traffic_gate_policy">
                            @foreach(\App\Enums\TrafficGateSitePolicy::cases() as $policy)
                                <option value="{{ $policy->value }}" @selected($trafficGateSitePolicy === $policy->value)>{{ $policy->value }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Required reason<input class="hm-input" name="reason" minlength="8" maxlength="2000" required></label>
                    <button class="hm-button-secondary">Save Traffic Gate override</button>
                </form>
            @else
                <p class="muted">Traffic Gate is managed by Horus Media. Your role has read-only Site status access.</p>
            @endif
        </div>
    </div>

    @if(auth()->user()->hasPermission('traffic_gate.manage'))
        <div class="workspace-heading" style="margin-top:1.5rem">
            <div><p class="eyebrow">Optional · observation only</p><h3>Google reCAPTCHA v3</h3>
                <p class="muted">Runs once per eligible page after a verified Cloudflare PASS. Advertising and protection decisions never wait for Google.</p>
            </div>
            <x-status-badge :status="$site->servingSettings?->recaptcha_observation_enabled ? 'ENABLED' : 'DISABLED'" />
        </div>
        <div class="detail-grid" data-observation-state="{{ $observationSummary['state'] }}">
            <div data-observation-readiness="{{ $observationSummary['published_readiness'] }}">
                <strong>{{ $observationSummary['label'] }}</strong>
                <p class="muted">
                    @if($observationSummary['published_version']) Production v{{ $observationSummary['published_version'] }} · @endif
                    @switch($observationSummary['published_readiness'])
                        @case('OFF') Observation is off in production. @break
                        @case('INVALID_SITE_KEY') The published site key is missing or malformed. @break
                        @case('SITE_STOPPED') The published site configuration stops ad startup and observation. @break
                        @case('CLOUDFLARE_DISABLED') Cloudflare is disabled. No PASS is issued, so Google will receive no observations. @break
                        @case('CLOUDFLARE_NOT_READY') The published Cloudflare gate is not ready to issue a verified PASS. @break
                        @case('REQUIRES_PASS') Cloudflare is configured. Each eligible page still needs a verified PASS. @break
                        @default No confirmed configuration is available to check.
                    @endswitch
                </p>
                @if($observationSummary['pinned_build'])
                    <small>Pinned Loader build <code>{{ $observationSummary['pinned_build'] }}</code>. Check the active release when testing updates.</small>
                @endif
            </div>
            <div>
                <a class="section-anchor" href="https://www.google.com/recaptcha/admin/" target="_blank" rel="noopener noreferrer">Open Google reCAPTCHA Admin</a>
                <p class="muted">Select the score-based v3 key registered for <strong>{{ $site->primary_domain }}</strong>. Check Number of Requests for <code>horus_cf_pass</code>. Charts need live traffic. Horus discards the token and creates no Google Cloud assessments.</p>
            </div>
        </div>
        <details>
            <summary>Check a live page</summary>
            <p class="muted">Open the publisher page and run <code>HorusMediaLoader.getRecaptchaObservation()</code> in its browser console. These diagnostics stay in your browser.</p>
            <ul>
                <li><code>tokenReceived: true</code> confirms Google returned a token. It does not prove a chart updated.</li>
                <li><code>PUBLISHER_RECAPTCHA_PRESENT</code> means another widget owns the page. Horus skips it.</li>
                <li><code>GOOGLE_CSP_BLOCKED</code> or an SDK timeout means you should check the page’s <a class="section-anchor" href="https://developers.google.com/recaptcha/docs/faq" target="_blank" rel="noopener noreferrer">content security policy</a> and network requests.</li>
                <li>If execution fails, check the key type and the exact publisher domain allowed by Google.</li>
            </ul>
        </details>
        <form method="POST" action="{{ route('admin.sites.recaptcha-observation', $site) }}" class="form-stack">
            @csrf
            <label>Observation mode
                <select class="hm-input" name="enabled">
                    <option value="0" @selected(!$site->servingSettings?->recaptcha_observation_enabled)>Disabled (default)</option>
                    <option value="1" @selected($site->servingSettings?->recaptcha_observation_enabled)>Enabled after Cloudflare PASS</option>
                </select>
            </label>
            <label>reCAPTCHA v3 site key
                <input class="hm-input" name="site_key" maxlength="200" value="{{ $site->servingSettings?->recaptcha_observation_site_key }}" autocomplete="off">
            </label>
            <label>Secret key (optional; stored securely, unused in observation mode)
                <input class="hm-input" type="password" name="recaptcha_observation_secret" maxlength="2000" autocomplete="new-password" placeholder="Leave blank to keep the stored secret">
            </label>
            <label><input type="checkbox" name="clear_secret" value="1"> Remove stored secret</label>
            <p class="muted">The Horus badge is hidden. Google requires visible branding in the publisher’s user flow. Include “This site is protected by reCAPTCHA.” Horus leaves existing publisher widgets alone.</p>
            <button class="hm-button-secondary">Save reCAPTCHA observation</button>
        </form>
    @endif

    <div class="workspace-heading" style="margin-top:1.5rem"><div><p class="eyebrow">Renderer ownership</p><h3>Placement Matrix</h3></div><span class="muted">Confirmed production v{{ $servingOverview['production_config']['version'] ?: '—' }}</span></div>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Placement delivery details"><table class="hm-table"><thead><tr><th>Placement</th><th>GAM</th><th>Prebid</th><th>Direct JS</th><th>Configured renderer</th><th>Eligibility</th></tr></thead><tbody>
        @forelse($servingOverview['placement_matrix'] as $row)
            <tr><td><strong>{{ $row['name'] }}</strong><small>{{ $row['placement'] }}</small></td><td>{{ $row['gam'] }}</td><td>{{ $row['prebid'] }}</td><td>{{ $row['direct_js'] }}</td><td><code>{{ $row['renderer'] }}</code></td><td><x-status-badge :status="$row['status']" /></td></tr>
        @empty<tr><td colspan="6" class="muted">No confirmed production placements.</td></tr>@endforelse
    </tbody></table></div>

    <div class="workspace-heading" style="margin-top:1.5rem"><div><p class="eyebrow">Aggregated finance inputs</p><h3>Reporting Health</h3><p class="muted">Provider API/CSV/approved aggregated imports only. Browser impressions are not a finance source.</p></div><x-status-badge :status="$servingOverview['reporting']['status']" /></div>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Reporting health details"><table class="hm-table"><thead><tr><th>Engine</th><th>Demand source</th><th>Health</th><th>Report source</th><th>Last report</th><th>Last successful import</th></tr></thead><tbody>
        @forelse($servingOverview['reporting']['sources'] as $source)
            <tr><td>{{ $source['engine'] }}</td><td>{{ $source['label'] }}</td><td><x-status-badge :status="$source['status']" /></td><td>{{ $source['report_source'] ?: '—' }}</td><td>{{ $source['last_report_date'] ?: '—' }}</td><td>{{ $source['last_successful_import_at'] ?: '—' }}</td></tr>
        @empty<tr><td colspan="6" class="muted">No active monetization source currently requires financial reporting.</td></tr>@endforelse
    </tbody></table></div>
</article>

@if(auth()->user()->hasPermission('configs.view'))<a class="section-anchor" href="{{ route('admin.sites.loader-pilot.show', $site) }}">Loader pilot release</a>@endif
