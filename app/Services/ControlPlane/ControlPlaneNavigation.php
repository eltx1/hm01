<?php

namespace App\Services\ControlPlane;

use App\Enums\OrganizationType;
use App\Models\User;
use Illuminate\Support\Collection;

final class ControlPlaneNavigation
{
    /** Sidebar icon per destination route (see x-ui-icon). */
    private const ICONS = [
        'dashboard' => 'dashboard',
        'admin.publishers.index' => 'users',
        'admin.sites.index' => 'globe',
        'admin.mobile-apps.index' => 'phone',
        'admin.organizations.index' => 'building',
        'admin.publisher-affiliates.index' => 'link',
        'admin.reporting.index' => 'chart',
        'admin.reporting.ad-formats' => 'pie',
        'admin.finance.overview' => 'wallet',
        'admin.demand.index' => 'target',
        'admin.campaigns.index' => 'megaphone',
        'admin.gam.connections.index' => 'plug',
        'admin.compliance.supply-chain.overview' => 'file-check',
        'admin.click-protection.index' => 'shield',
        'admin.operations.traffic-quality' => 'activity',
        'admin.operations.index' => 'server',
        'admin.thoth.settings' => 'sparkles',
        'admin.settings.index' => 'sliders',
        'admin.design-system' => 'palette',
        'admin.support.tickets.index' => 'help',
        'admin.advertisers.index' => 'briefcase',
        'admin.audit.index' => 'history',
        'admin.roles.index' => 'lock',
        'publisher.reporting.index' => 'chart',
        'publisher.finance.overview' => 'wallet',
        'publisher.sites.index' => 'globe',
        'publisher.mobile-apps.index' => 'phone',
        'publisher.monetization.index' => 'activity',
        'publisher.ads-txt.index' => 'file-check',
        'publisher.contracts.index' => 'file-text',
        'publisher.affiliate.index' => 'link',
        'admin.invitations.create' => 'user-plus',
        'support.tickets.index' => 'help',
        'notifications.index' => 'bell',
        'advertiser.campaigns.index' => 'megaphone',
        'advertiser.reporting.index' => 'chart',
    ];

    public function for(User $user): array
    {
        $user->loadMissing('roles.permissions');
        $permissions = $user->roles->flatMap->permissions->pluck('name')->unique();

        $groups = match ($user->organization?->type) {
            OrganizationType::HorusMedia => $this->administrator($permissions),
            OrganizationType::Publisher => $this->publisher($permissions),
            OrganizationType::Advertiser => $this->advertiser($permissions),
            OrganizationType::Partner => $this->partner($permissions),
            default => [],
        };

        return array_values(array_filter(array_map(function (array $group) use ($permissions): array {
            $group['items'] = array_values(array_filter(
                $group['items'],
                fn (array $item): bool => $permissions->contains($item['permission']),
            ));

            return $group;
        }, $groups), fn (array $group): bool => $group['items'] !== []));
    }

    /**
     * Up to four primary destinations for the phone tab bar. Client workspaces
     * only: staff keep the full sidebar, which is reached from the menu button.
     *
     * @return list<array{label: string, route: string, active: list<string>, icon: string}>
     */
    public function mobileTabs(User $user): array
    {
        $user->loadMissing('roles.permissions');
        $permissions = $user->roles->flatMap->permissions->pluck('name')->unique();
        $reports = $permissions->contains('reporting.publisher.view');

        $tabs = match ($user->organization?->type) {
            OrganizationType::Publisher => [
                ['Home', 'dashboard', 'dashboard.publisher.view', ['dashboard'], 'dashboard'],
                ['Reports', $reports ? 'publisher.reporting.index' : 'publisher.finance.overview', $reports ? 'reporting.publisher.view' : 'finance.publisher.view_own', $reports ? ['publisher.reporting.*'] : ['publisher.finance.overview'], 'chart'],
                ['Websites', 'publisher.sites.index', 'sites.view', ['publisher.sites.*', 'publisher.monetization.*'], 'globe'],
                ['Payments', 'publisher.finance.payouts.index', 'finance.publisher.view_own', $reports ? ['publisher.finance.*'] : ['publisher.finance.payouts.*', 'publisher.finance.statements.*', 'publisher.finance.payment-method.*'], 'wallet'],
            ],
            OrganizationType::Advertiser => [
                ['Home', 'dashboard', 'dashboard.advertiser.view', ['dashboard'], 'dashboard'],
                ['Campaigns', 'advertiser.campaigns.index', 'campaigns.view', ['advertiser.campaigns.*'], 'megaphone'],
                ['Reports', 'advertiser.reporting.index', 'reporting.advertiser.view', ['advertiser.reporting.*'], 'chart'],
            ],
            default => [],
        };

        return array_values(array_map(
            fn (array $tab): array => ['label' => $tab[0], 'route' => $tab[1], 'active' => $tab[3], 'icon' => $tab[4]],
            array_filter($tabs, fn (array $tab): bool => $permissions->contains($tab[2]) && \Illuminate\Support\Facades\Route::has($tab[1])),
        ));
    }

    private function administrator(Collection $permissions): array
    {
        return [
            $this->group('Home', [
                $this->item('Dashboard', 'dashboard', 'dashboard.admin.view', ['dashboard']),
            ]),
            $this->group('Publishers & Sites', [
                $this->item('Publishers', 'admin.publishers.index', 'publishers.view', ['admin.publishers.*']),
                $this->item('Websites', 'admin.sites.index', 'sites.view', ['admin.sites.*']),
                $this->item('Mobile apps', 'admin.mobile-apps.index', 'sites.view', ['admin.mobile-apps.*']),
                $this->item('Organizations', 'admin.organizations.index', 'organizations.view', ['admin.organizations.*']),
                $this->item('Publisher affiliates', 'admin.publisher-affiliates.index', 'publishers.view', ['admin.publisher-affiliates.*']),
            ]),
            $this->group('Revenue & Reporting', [
                $this->item('Reports', 'admin.reporting.index', 'reporting.admin.view', ['admin.reporting.*']),
                $this->item('Ad formats', 'admin.reporting.ad-formats', 'reporting.admin.view', ['admin.reporting.ad-formats', 'admin.reporting.publishers.ad-formats']),
                $this->item('Finance', 'admin.finance.overview', 'finance.operations.view', ['admin.finance.*']),
                $this->item('Direct Demand', 'admin.demand.index', 'demand.view', ['admin.demand.*']),
                $this->item('Direct campaigns', 'admin.campaigns.index', 'campaigns.review', ['admin.campaigns.*']),
            ]),
            $this->group('Delivery & Compliance', [
                $this->item('GAM connections', 'admin.gam.connections.index', 'gam.connections.view', ['admin.gam.*']),
                $this->item('Ads.txt & supply chain', 'admin.compliance.supply-chain.overview', 'supply_chain.ads_txt.view', [
                    'admin.compliance.supply-chain.*', 'admin.compliance.ads-txt.*', 'admin.compliance.sellers.*', 'admin.prebid.ads-txt.*',
                ]),
                $this->item('Click protection', 'admin.click-protection.index', 'settings.view', ['admin.click-protection.*']),
                $this->item('Traffic quality', 'admin.operations.traffic-quality', 'traffic_gate.manage', ['admin.operations.traffic-quality*']),
            ]),
            $this->group('Platform', [
                $this->item('Production', 'admin.operations.index', 'operations.view', ['admin.operations.index', 'admin.operations.controls', 'admin.operations.static-delivery.*', 'admin.operations.loader.*']),
                $this->item('AI Control Center', 'admin.thoth.settings', 'thoth.settings.view', ['admin.thoth.*']),
                $this->item('Settings', 'admin.settings.index', 'settings.view', ['admin.settings.*']),
                $this->item('Design system', 'admin.design-system', 'settings.view', ['admin.design-system']),
            ]),
            $this->group('Support & Access', [
                $this->item('Support tickets', 'admin.support.tickets.index', 'support.admin.view', ['admin.support.*']),
                $this->item('Advertisers', 'admin.advertisers.index', 'advertisers.view', ['admin.advertisers.*']),
                $this->item('Audit log', 'admin.audit.index', 'audit.view', ['admin.audit.*']),
                $this->item('Access control', 'admin.roles.index', 'roles.view', ['admin.roles.*']),
            ]),
        ];
    }

    private function publisher(Collection $permissions): array
    {
        return [
            $this->group('Home', [
                $this->item('Dashboard', 'dashboard', 'dashboard.publisher.view', ['dashboard']),
            ]),
            $this->group('Reports & Money', [
                // Statements, payout history, and payment details remain one
                // click away as workspace tabs inside this destination. Avoid
                // duplicating the same finance workspace in the sidebar.
                $this->item('Reports & earnings',
                    $permissions->contains('reporting.publisher.view') ? 'publisher.reporting.index' : 'publisher.finance.overview',
                    $permissions->contains('reporting.publisher.view') ? 'reporting.publisher.view' : 'finance.publisher.view_own', [
                    'publisher.finance.*', 'publisher.reporting.*',
                ]),
            ]),
            $this->group('Monetization', [
                $this->item('Websites', 'publisher.sites.index', 'sites.view', ['publisher.sites.*']),
                $this->item('Mobile apps', 'publisher.mobile-apps.index', 'sites.view', ['publisher.mobile-apps.*']),
                $this->item('Monetization health', 'publisher.monetization.index', 'sites.view', ['publisher.monetization.*']),
                $this->item('Ads.txt & compliance', 'publisher.ads-txt.index', 'publisher.ads_txt.view', ['publisher.ads-txt.*']),
            ]),
            $this->group('Account', [
                $this->item('Commercial terms', 'publisher.contracts.index', 'contracts.view', ['publisher.contracts.*']),
                $this->item('Affiliate referrals', 'publisher.affiliate.index', 'finance.publisher.view_own', ['publisher.affiliate.*']),
                $this->item('Invite team member', 'admin.invitations.create', 'users.invite', ['admin.invitations.*']),
            ]),
            $this->group('Help', [
                $this->item('Support', 'support.tickets.index', 'support.tickets.view_own', ['support.*']),
            ]),
        ];
    }

    private function advertiser(Collection $permissions): array
    {
        return [
            $this->group('Overview', [
                $this->item('Advertiser overview', 'dashboard', 'dashboard.advertiser.view', ['dashboard']),
                $this->item('Notifications', 'notifications.index', 'notifications.view_own', ['notifications.*']),
            ]),
            $this->group('Campaigns', [
                $this->item('Campaigns', 'advertiser.campaigns.index', 'campaigns.view', ['advertiser.campaigns.*']),
            ]),
            $this->group('Reporting', [
                $this->item('Performance reports', 'advertiser.reporting.index', 'reporting.advertiser.view', ['advertiser.reporting.*']),
            ]),
            $this->group('Support', [
                $this->item('Support Tickets', 'support.tickets.index', 'support.tickets.view_own', ['support.*']),
            ]),
        ];
    }

    private function partner(Collection $permissions): array
    {
        return [
            $this->group('Overview', [
                $this->item('Partner overview', 'dashboard', 'dashboard.partner.view', ['dashboard']),
                $this->item('Notifications', 'notifications.index', 'notifications.view_own', ['notifications.*']),
            ]),
            $this->group('Support', [
                $this->item('Support Tickets', 'support.tickets.index', 'support.tickets.view_own', ['support.*']),
            ]),
        ];
    }

    private function group(string $label, array $items): array
    {
        return compact('label', 'items');
    }

    private function item(string $label, string $route, string $permission, array $active, array $parameters = []): array
    {
        $icon = self::ICONS[$route] ?? 'dot';

        return compact('label', 'route', 'permission', 'active', 'parameters', 'icon');
    }
}
