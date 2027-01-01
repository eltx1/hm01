<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Services\ControlPlane\ControlPlaneNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

final class DashboardDesignSystemTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    public function test_shell_uses_svg_icons_breadcrumb_avatar_and_page_heading(): void
    {
        $this->seedIdentity();
        $user = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, 'Nile Publishing'), RoleName::PublisherAdmin, ['name' => 'Mona Adel']);
        $this->makePublisherFor($user);

        $html = $this->actingAs($user)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('dashboard'))->assertOk()->getContent();

        // Emoji icons were replaced by one SVG icon family.
        $this->assertStringNotContainsString('🔔', $html);
        $this->assertStringNotContainsString('☰', $html);
        $this->assertStringContainsString('class="ui-icon navigation-icon"', $html);
        $this->assertStringContainsString('class="topbar-icon-button theme-toggle"', $html);
        $this->assertStringContainsString('data-theme-label', $html);
        $this->assertStringContainsString('aria-label="Switch to White Mode"', $html);
        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
        $this->assertStringContainsString('<span aria-current="page">Dashboard</span>', $html);
        $this->assertMatchesRegularExpression('/<div class="page-heading">\s*<h1>Dashboard<\/h1>/', $html);
        $this->assertStringContainsString('<span class="account-avatar" aria-hidden="true">MA</span>', $html);
        $this->assertStringContainsString('<span>My account</span>', $html);
        $this->assertStringContainsString('<span>Sign out</span>', $html);
        // The workspace badge is no longer duplicated next to the title.
        $this->assertStringNotContainsString('<span class="status">Publisher workspace</span>', $html);
        $this->assertStringNotContainsString('A C T I V E', $html);
    }

    public function test_coverage_and_daily_chart_distinguish_gaps_zero_and_signed_values(): void
    {
        $series = [
            ['date' => '2026-11-01', 'earnings_minor' => null],
            ['date' => '2026-11-02', 'earnings_minor' => 0, 'estimated' => true],
            ['date' => '2026-11-03', 'earnings_minor' => -100],
            ['date' => '2026-11-04', 'earnings_minor' => 100],
        ];
        $model = (string) $this->blade('<x-reporting-days :series="$series" />', compact('series'));
        $this->assertSame(1, substr_count($model, 'data-day-state="missing"'));
        $this->assertSame(1, substr_count($model, 'data-day-state="estimated"'));
        $this->assertSame(2, substr_count($model, 'data-day-state="finalized"'));
        $this->assertStringContainsString('3 <span>/ 4</span>', $model);

        $chart = (string) $this->blade('<x-earnings-chart :series="$series" />', compact('series'));
        $this->assertSame(1, preg_match("/data-points='([^']+)'/", $chart, $matches));
        $points = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([null, 52, 100, 4], array_column($points, 'y'));
        $this->assertSame(['—', '$0.00', '-$1.00', '$1.00'], array_column($points, 'value'));
        $this->assertSame(['No data', 'Estimated', 'Finalized', 'Finalized'], array_column($points, 'status'));
        $this->assertStringContainsString('earnings-chart-base" x1="0" x2="100" y1="52"', $chart);
        $this->assertStringContainsString('<td class="money">-$1.00</td>', $chart);
    }

    public function test_every_navigation_destination_has_an_icon(): void
    {
        $this->seedIdentity();
        foreach ([[OrganizationType::HorusMedia, RoleName::SuperAdmin], [OrganizationType::Publisher, RoleName::PublisherAdmin]] as [$type, $role]) {
            $user = $this->makeUser($this->makeOrganization($type), $role);
            $items = collect(app(ControlPlaneNavigation::class)->for($user))->pluck('items')->flatten(1);

            $this->assertNotEmpty($items);
            $this->assertSame([], $items->where('icon', 'dot')->pluck('label')->all(), 'Navigation items without a dedicated icon.');
        }
    }

    public function test_design_layer_loads_last_and_defines_both_themes(): void
    {
        $entrypoint = File::get(resource_path('js/app.js'));
        $this->assertMatchesRegularExpression("/import '..\\/css\\/workspace-navigation\\.css';\\s*import '..\\/css\\/design-system\\.css';/", $entrypoint);

        $css = File::get(resource_path('css/design-system.css'));
        foreach (['--ds-surface', '--ds-border', ':root[data-hm-theme="light"]', '.navigation-links a.active', '.topbar', '.notification-bell .notification-popover', '.status-badge::before', '@media (max-width: 760px)', '@media (max-width: 1100px)'] as $contract) {
            $this->assertStringContainsString($contract, $css);
        }
        // Brand rule: gold is reserved for money and the primary action; one blue drives interaction.
        $this->assertStringContainsString('--ds-money', $css);
        $this->assertStringContainsString('--ds-accent', $css);
        $this->assertStringContainsString('.hm-button-primary { border: 1px solid transparent; background: var(--ds-primary-bg)', $css);
        $this->assertStringNotContainsString('#3b82f6', $css);
        // No glows or decorative grids on page intros.
        $this->assertStringContainsString('.hero::before, .hero::after { content: none; display: none; }', $css);
    }
}
