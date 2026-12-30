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
                <p class="muted">Runs once in the background after a verified Cloudflare PASS. Never blocks advertising or changes protection decisions. Statistics cover only visitors who passed Cloudflare, not all website traffic.</p>
            </div>
            <x-status-badge :status="$site->servingSettings?->recaptcha_observation_enabled ? 'ENABLED' : 'DISABLED'" />
        </div>
        <div data-observation-state="{{ $observationSummary['state'] }}">
            <strong>{{ $observationSummary['label'] }}</strong>
            <p class="muted">Publication confirms configuration delivery only. Browser execution and Google dashboard scores are separate evidence. No score is received or verified by Horus.</p>
        </div>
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
            <p class="muted">No token verification or score storage in Horus. View the action “horus_cf_pass” in Google reCAPTCHA Admin. Register the publisher's domain with this key. The Horus reCAPTCHA badge is hidden. Google requires a visible disclosure in the publisher's user flow: “This site is protected by reCAPTCHA.” The publisher can place it in the footer; Horus does not inject a popup or notice. Existing publisher reCAPTCHA is left alone; observation is skipped on those pages to avoid conflicts.</p>
            <p class="muted">To check a page: open it, wait for the ads, then run <code>HorusMediaLoader.getRecaptchaObservation()</code> in the browser console. It shows whether Cloudflare passed, whether Google returned a token, and the reason if it did not. Nothing is sent to Horus.</p>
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
