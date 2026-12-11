<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RoleName;
use App\Enums\ServingMode;
use App\Enums\SiteStatus;
use App\Enums\VerificationMethod;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ServingModeChange;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\SiteNote;
use App\Models\SiteGamApproval;
use App\Services\Sites\SiteGamApprovalService;
use App\Services\Audit\AuditRecorder;
use App\Services\Gam\GamReportingGoogleApp;
use App\Services\Inventory\SiteConfigPublisher;
use App\Services\Reporting\SiteGamReportingService;
use App\Services\Reporting\SiteGamTodayReport;
use App\Services\Reporting\SiteGamVideoTodayReport;
use App\Services\Sites\DomainVerificationService;
use App\Services\Sites\SiteAdsTxtInstallationService;
use App\Services\Sites\SiteLifecycleService;
use App\Services\TrafficGate\TrafficGateConfigurationResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SiteController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->string('status')->upper()->value();
        $healthFilter = $request->string('health')->value();
        if (! in_array($healthFilter, ['findings', 'stale', 'missing'], true)) $healthFilter = '';
        $sites = Site::withoutGlobalScopes()->with([
            'publisher',
            'monetizationHealthStates:id,site_id,status,observed_at',
        ])
            ->when(in_array($status, array_column(SiteStatus::cases(), 'value'), true), fn ($query) => $query->where('status', $status))
            ->when($healthFilter === 'findings', fn ($query) => $query->whereHas('monetizationHealthStates', fn ($states) => $states->where('status', 'BROKEN')))
            ->when($healthFilter === 'stale', fn ($query) => $query->whereHas('monetizationHealthStates', fn ($states) => $states
                ->where(fn ($times) => $times->whereNull('observed_at')->orWhere('observed_at', '<', now()->subHour())->orWhere('observed_at', '>', now()))))
            ->when($healthFilter === 'missing', fn ($query) => $query->whereDoesntHave('monetizationHealthStates'))
            ->latest()->paginate(25)->withQueryString();

        return view('admin.sites.index', [
            'sites' => $sites, 'activeStatus' => $status, 'healthFilter' => $healthFilter,
            'healthEvidence' => $sites->getCollection()->mapWithKeys(fn (Site $site) => [
                $site->id => app(\App\Services\Sites\SiteHealthEvidence::class)->forSite($site),
            ])->all(),
        ]);
    }

    public function show(Request $request, Site $site, TrafficGateConfigurationResolver $trafficGateResolver, SiteGamReportingService $gamReporting): View
    {
        $site->load([
            'publisher.organization',
            'domains.verifications',
            'reviews',
            'notes',
            'statusHistory',
            'servingSettings',
            'servingModeChanges',
            'gamConnection',
            'currentGamReportBinding.connection.source',
            'currentGamReportBinding.gamConnection',
            'currentGamVideoReportBinding.connection.source',
            'currentGamVideoReportBinding.gamConnection',
            'adUnits',
            'placements',
            'siteConfig.versions.deliveryItem.batch',
            'demandSites.account.network',
            'bidderSiteMappings.account.bidder',
            'syntheticProbeResults' => fn ($query) => $query->latest('observed_at')->limit(10),
        ]);

        return view('publisher.sites.show', [
            'site' => $site,
            'internal' => true,
            'gamApproval' => SiteGamApproval::with('urlsConfirmer')->find($site->id),
            'publicationSummary' => app(\App\Services\Sites\SitePublicationSummary::class)->forSite($site),
            'observationSummary' => app(\App\Services\Sites\RecaptchaObservationSummary::class)->forSite($site),
            'todayReport' => $request->user()->hasPermission('reporting.admin.view')
                && $request->user()->hasPermission('reporting.sources.manage')
                ? app(SiteGamTodayReport::class)->forSite($site) : null,
            'videoTodayReport' => $request->user()->hasPermission('reporting.admin.view')
                && $request->user()->hasPermission('reporting.sources.manage')
                ? app(SiteGamVideoTodayReport::class)->forSite($site) : null,
            'reportingGoogleReady' => $request->user()->hasPermission('gam.connections.manage')
                && app(GamReportingGoogleApp::class)->ready(),
            'reportingGamConnections' => $request->user()->hasPermission('reporting.sources.manage')
                ? $gamReporting->availableConnections($site)->orderBy('name')->get() : collect(),
            'trafficGate' => $trafficGateResolver->resolve($site),
            'auditEvents' => $request->user()->hasPermission('audit.view')
                ? AuditLog::query()->where('organization_id', $site->organization_id)->where('auditable_id', $site->id)->latest()->limit(30)->get()
                : collect(),
        ]);
    }

    public function gamApproval(Site $site): \Illuminate\Contracts\View\View
    {
        return view('admin.sites.partials.gam-approval-progress', ['site' => $site, 'gamApproval' => SiteGamApproval::with('urlsConfirmer')->findOrFail($site->id)]);
    }

    public function confirmGamUrls(Request $request, Site $site, SiteGamApprovalService $approvals): RedirectResponse
    {
        $data = $request->validate(['done' => ['required', 'boolean']]);
        $approvals->confirmUrls($site, $request->user(), (bool) $data['done']);

        return back()->with('status', $data['done'] ? __('GAM URLs marked as done.') : __('GAM URLs task reopened.'));
    }

    public function retryGamApproval(Request $request, Site $site, SiteGamApprovalService $approvals, SiteAdsTxtInstallationService $adsTxt): RedirectResponse
    {
        if ($failure = $adsTxt->primaryVerificationFailure($site, $request->user())) {
            return back()->withErrors(['approval' => $failure]);
        }
        $approvals->retry($site, $request->user());

        return back()->with('status', __('GAM setup queued again. This panel updates by itself.'));
    }

    public function approve(Request $request, Site $site, SiteLifecycleService $lifecycle, SiteAdsTxtInstallationService $adsTxt): RedirectResponse
    {
        if ($request->input('gam_connection_id') === 'manual') $request->merge(['gam_connection_id' => null]);
        $data = $request->validate(['gam_connection_id' => ['nullable', 'ulid'], 'publisher_message' => ['nullable', 'string', 'max:5000'], 'internal_reason' => ['nullable', 'string', 'max:5000']]);
        if ($failure = $adsTxt->primaryVerificationFailure($site, $request->user())) {
            return back()->withErrors(['approval' => $failure]);
        }

        if (!empty($data['gam_connection_id'])) {
            app(SiteGamApprovalService::class)->enqueue($site, $request->user(), $data['gam_connection_id'], $data);
            return back()->with('status', __('GAM setup queued. Refresh this page to see progress.'));
        }

        DB::transaction(function () use ($site, $request, $data, $lifecycle): void {
            $site = Site::query()->lockForUpdate()->findOrFail($site->id);
            if (SiteGamApproval::whereKey($site->id)->whereIn('status', ['QUEUED', 'RUNNING'])->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['approval' => 'GAM approval is already running.']);
            }
            $reason = $data['internal_reason'] ?? 'Approved by Horus Media.';
            $lifecycle->transition($site, SiteStatus::Approved, $request->user(), $reason, notify: false);
            $lifecycle->transition($site->refresh(), SiteStatus::Active, $request->user(), 'Activated automatically with website approval.');
            $this->review($site->refresh(), $request, 'APPROVED', $data);
        });

        return back()->with('status', 'Website approved and activated. Production configuration was published automatically.');
    }

    public function reject(Request $request, Site $site, SiteLifecycleService $lifecycle): RedirectResponse
    {
        $data = $request->validate(['publisher_message' => ['required', 'string', 'max:5000'], 'internal_reason' => ['required', 'string', 'max:5000']]);
        $lifecycle->transition($site, SiteStatus::Rejected, $request->user(), $data['internal_reason']);
        $this->review($site, $request, 'REJECTED', $data);

        return back()->with('status', 'Website rejected with a publisher-visible explanation.');
    }

    public function activate(
        Request $request,
        Site $site,
        SiteLifecycleService $lifecycle,
        SiteAdsTxtInstallationService $adsTxt,
    ): RedirectResponse {
        abort_unless($site->status === SiteStatus::Approved, 422, 'Only an approved website can be activated.');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        if (! $adsTxt->hasCurrentCoreVerification($site)) {
            return back()->withErrors([
                'activation' => 'Activation blocked. Verify the current primary domain through both assigned Horus HMP/HMS DIRECT ads.txt records first.',
            ]);
        }
        $lifecycle->transition($site, SiteStatus::Active, $request->user(), $data['reason'] ?? 'Activated by Horus Media.');

        return back()->with('status', 'Website activated.');
    }

    public function forceActivate(
        Request $request,
        Site $site,
        SiteLifecycleService $lifecycle,
        AuditRecorder $audit,
    ): RedirectResponse {
        abort_unless($request->user()->hasRole(RoleName::SuperAdmin->value), 403);
        abort_unless($site->status === SiteStatus::Draft, 422, 'Force activation is only available for draft websites.');

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'confirmation' => ['required', 'accepted'],
        ]);
        $actor = $request->user();
        $reason = trim($data['reason']);
        $overrideReason = 'Super Admin force activation override: '.$reason;

        DB::transaction(function () use ($site, $request, $lifecycle, $audit, $actor, $reason, $overrideReason): void {
            $lifecycle->transition($site, SiteStatus::PendingReview, $actor, $overrideReason, notify: false);
            $lifecycle->transition($site->refresh(), SiteStatus::Approved, $actor, $overrideReason, notify: false);
            $lifecycle->transition($site->refresh(), SiteStatus::Active, $actor, $overrideReason, notify: false);

            $this->review($site->refresh(), $request, 'APPROVED', [
                'publisher_message' => 'Website approved and activated by Horus Media administration.',
                'internal_reason' => $reason,
            ]);

            $audit->record(
                'site.force_approved_and_activated',
                $site->organization_id,
                $actor,
                $site->refresh(),
                ['status' => SiteStatus::Draft->value],
                ['status' => SiteStatus::Active->value],
                [
                    'reason' => $reason,
                    'ads_txt_activation_verification_bypassed' => true,
                    'transition_path' => [
                        SiteStatus::Draft->value,
                        SiteStatus::PendingReview->value,
                        SiteStatus::Approved->value,
                        SiteStatus::Active->value,
                    ],
                ],
            );
        });

        return back()->with(
            'status',
            'Website force-approved and activated. The ads.txt activation gate was bypassed by a Super Admin and Production configuration was published automatically.',
        );
    }

    public function suspend(Request $request, Site $site, SiteLifecycleService $lifecycle): RedirectResponse
    {
        abort_unless(in_array($site->status, [SiteStatus::Approved, SiteStatus::Active], true), 422, 'Only approved or active websites can be operationally suspended.');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $lifecycle->transition($site, SiteStatus::Suspended, $request->user(), $data['reason']);

        return back()->with('status', 'Website suspended.');
    }

    public function reactivate(Request $request, Site $site, SiteLifecycleService $lifecycle): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $suspension = $site->statusHistory()->where('new_status', SiteStatus::Suspended)->latest('created_at')->first();
        $target = $suspension?->previous_status && $suspension->previous_status !== SiteStatus::Suspended ? $suspension->previous_status : SiteStatus::Active;
        $lifecycle->transition($site, $target, $request->user(), $data['reason']);

        return back()->with('status', 'Website restored to its pre-suspension status. Serving mode was not changed automatically.');
    }

    public function archive(Request $request, Site $site, SiteLifecycleService $lifecycle): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $lifecycle->transition($site, SiteStatus::Archived, $request->user(), $data['reason']);

        return back()->with('status', 'Website archived. Its history and permanent key are retained.');
    }

    public function servingMode(Request $request, Site $site, SiteLifecycleService $lifecycle, SiteConfigPublisher $publisher): RedirectResponse
    {
        $data = $request->validate(['serving_mode' => ['required', Rule::enum(ServingMode::class)], 'reason' => ['required', 'string', 'max:2000'], 'rollback_reference_id' => ['nullable', 'ulid']]);
        $rollback = isset($data['rollback_reference_id']) ? ServingModeChange::withoutGlobalScopes()->where('site_id', $site->id)->findOrFail($data['rollback_reference_id']) : null;
        $lifecycle->changeServingMode($site, ServingMode::from($data['serving_mode']), $request->user(), $data['reason'], $rollback);
        $version = $publisher->publishActiveProduction($site->refresh(), $request->user());

        $delivery = $version
            ? 'Production configuration v'.$version->version.' was queued automatically.'
            : 'The configuration was saved and will publish automatically when the website is activated.';

        return back()->with('status', 'Serving mode changed. '.$delivery.' Publisher installation code remains unchanged.');
    }

    public function revenueShare(Request $request, Site $site, SiteLifecycleService $lifecycle): RedirectResponse
    {
        $data = $request->validate(['revenue_share_percent' => ['required', 'numeric', 'between:0,100'], 'reason' => ['required', 'string', 'max:2000']]);
        $lifecycle->changeRevenueShare($site, (string) $data['revenue_share_percent'], $request->user(), $data['reason']);

        return back()->with('status', 'Website revenue share updated.');
    }

    public function note(Request $request, Site $site, AuditRecorder $audit): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:10000']]);
        $note = SiteNote::create(['organization_id' => $site->organization_id, 'site_id' => $site->id, 'author_id' => $request->user()->id, 'note' => $data['note']]);
        $audit->record('site.internal_note.added', $site->organization_id, $request->user(), $note, newValues: ['site_id' => $site->id]);

        return back()->with('status', 'Internal note added.');
    }

    public function manualVerify(Request $request, Site $site, SiteDomain $domain, DomainVerificationService $service, AuditRecorder $audit): RedirectResponse
    {
        abort_unless($domain->site_id === $site->id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $verification = $service->verify($domain, VerificationMethod::Manual, $request->user());
        $audit->record('site.domain.manually_verified', $site->organization_id, $request->user(), $domain, newValues: ['status' => $verification->status], metadata: ['reason' => $data['reason']]);

        return back()->with('status', 'Domain manually verified.');
    }

    public function emergencyPause(Request $request, Site $site, SiteLifecycleService $lifecycle): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $lifecycle->emergencyPause($site, $request->user(), $data['reason']);

        return back()->with('status', 'Emergency pause applied and one urgent static production update was queued.');
    }

    private function review(Site $site, Request $request, string $decision, array $data): void
    {
        SiteGamApprovalService::review($site, $request->user(), $data, $decision);
    }
}
