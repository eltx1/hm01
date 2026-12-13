<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

final class ConsoleShellTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    public function test_publisher_workspace_defaults_to_light_with_phone_tabs_search_and_toasts(): void
    {
        $this->seedIdentity();
        $user = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, 'Nile Publishing'), RoleName::PublisherAdmin);
        $this->makePublisherFor($user);

        $html = $this->actingAs($user)->withSession(['two_factor_passed_at' => now()->timestamp, 'status' => 'Website saved.'])
            ->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('data-hm-theme="light" data-hm-theme-default="light"', $html);
        $this->assertMatchesRegularExpression('/<body\b[^>]*\sclass="(?:[^"]*\s)?has-bottom-nav(?=\s|")[^"]*"/', $html);
        $this->assertStringContainsString('<nav class="bottom-nav" aria-label="Main sections">', $html);
        foreach (['Home', 'Websites', 'Payments', 'More'] as $tab) {
            $this->assertStringContainsString('<span>'.$tab.'</span>', $html);
        }
        $this->assertStringContainsString('href="'.route('dashboard').'" aria-current="page"', $html);
        $this->assertStringContainsString('data-command-palette data-search-url="'.route('workspace.search').'"', $html);
        $this->assertStringContainsString('class="topbar-search" data-command-open', $html);
        // Confirmations are toasts; the inline status banner is gone.
        $this->assertMatchesRegularExpression('/<div class="toast" role="status" data-toast>.*Website saved\./s', $html);
        $this->assertStringNotContainsString('<div class="notice" role="status">Website saved.', $html);
    }

    public function test_staff_workspace_defaults_to_dark_without_phone_tabs(): void
    {
        $this->seedIdentity();
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media'), RoleName::SuperAdmin);

        $html = $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('data-hm-theme="dark" data-hm-theme-default="dark"', $html);
        $this->assertStringNotContainsString('class="bottom-nav"', $html);
        $this->assertStringContainsString('Search pages, publishers, sites…', $html);
    }

    public function test_search_returns_only_records_the_user_may_open(): void
    {
        $this->seedIdentity();
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media'), RoleName::SuperAdmin);
        $owner = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, 'Nile Publishing'), RoleName::PublisherAdmin);
        $other = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, 'Delta Media'), RoleName::PublisherAdmin);
        $nile = $this->makePublisherFor($owner, ['display_name' => 'Nile News', 'legal_name' => 'Nile News LLC']);
        $delta = $this->makePublisherFor($other, ['display_name' => 'Delta Daily', 'legal_name' => 'Delta Daily LLC']);
        $nileSite = $this->makeSiteFor($nile, $owner, ['primary_domain' => 'nile-news.example']);
        $this->makeSiteFor($delta, $other, ['primary_domain' => 'news-delta.example']);
        $session = ['two_factor_passed_at' => now()->timestamp];

        $staff = $this->actingAs($admin)->withSession($session)->getJson(route('workspace.search', ['q' => 'news']))->assertOk()->json('results');
        $this->assertSame(['Nile News'], collect($staff)->where('group', 'Publishers')->pluck('label')->values()->all());
        $this->assertSame(['news-delta.example', 'nile-news.example'], collect($staff)->where('group', 'Websites')->pluck('label')->values()->all());
        $this->assertSame(route('admin.publishers.show', $nile), collect($staff)->firstWhere('group', 'Publishers')['url']);

        $own = $this->actingAs($owner)->withSession($session)->getJson(route('workspace.search', ['q' => 'news']))->assertOk()->json('results');
        $this->assertSame([[
            'group' => 'Websites', 'label' => 'nile-news.example', 'hint' => 'Example Site',
            'url' => route('publisher.sites.show', $nileSite), 'icon' => 'globe',
        ]], $own);

        $this->actingAs($owner)->withSession($session)->getJson(route('workspace.search', ['q' => 'n']))->assertOk()->assertExactJson(['results' => []]);
        // LIKE wildcards in the query are matched literally.
        $this->actingAs($admin)->withSession($session)->getJson(route('workspace.search', ['q' => '%%']))->assertOk()->assertExactJson(['results' => []]);
    }

    public function test_search_and_design_system_require_the_right_access(): void
    {
        $this->get(route('workspace.search', ['q' => 'news']))->assertRedirect();

        $this->seedIdentity();
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media'), RoleName::SuperAdmin);
        $publisher = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, 'Nile Publishing'), RoleName::PublisherAdmin);
        $this->makePublisherFor($publisher);
        $session = ['two_factor_passed_at' => now()->timestamp];

        $this->actingAs($admin)->withSession($session)->get(route('admin.design-system'))->assertOk()
            ->assertSee('Design system')->assertSee('--ds-money')->assertDontSee('onsubmit', false);
        $this->actingAs($publisher)->withSession($session)->get(route('admin.design-system'))->assertForbidden();
    }

    public function test_views_have_no_uppercase_kicker_labels_above_headings(): void
    {
        $offenders = [];
        // The traffic-protection pages are deliberately left exactly as they are.
        $untouched = ['admin/operations/traffic-quality.blade.php', 'admin/sites/serving-control-center.blade.php'];
        foreach (File::allFiles(resource_path('views')) as $file) {
            if (in_array(str_replace('\\', '/', $file->getRelativePathname()), $untouched, true)) {
                continue;
            }
            preg_match_all('/<p class="eyebrow">((?:(?!<\/p>).)*)<\/p>\s*<h[23][^>]*>((?:(?!<\/h[23]>).)*)<\/h[23]>/s', $file->getContents(), $matches, PREG_SET_ORDER);
            foreach ($matches as [, $label, $heading]) {
                // A label stays only when it carries information: a dynamic context line
                // (a domain, a statement number) or the name of a value shown as the heading.
                $headingText = trim(preg_replace('/\{\{.*?\}\}/s', '', $heading), " ·-—:");
                if (! str_contains($label, '{{') && mb_strlen($headingText) >= 3) {
                    $offenders[] = $file->getRelativePathname().': '.$label;
                }
                $this->assertDoesNotMatchRegularExpression('/^[A-Z][A-Z ]{5,}$/', trim($label), 'Labels are sentence case: '.$label);
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_interface_fonts_are_self_hosted(): void
    {
        $entrypoint = File::get(resource_path('js/app.js'));
        $this->assertStringContainsString("import '@fontsource-variable/inter/wght.css';", $entrypoint);
        $this->assertStringContainsString("import '../css/fonts.css';", $entrypoint);
        $fonts = File::get(resource_path('css/fonts.css'));
        $this->assertStringContainsString("font-family: 'IBM Plex Sans Arabic';", $fonts);
        $this->assertStringContainsString('unicode-range: U+0600-06FF', $fonts);
        $this->assertStringNotContainsString('fonts.googleapis.com', $fonts);
        $this->assertStringContainsString('"Inter Variable", "IBM Plex Sans Arabic"', File::get(resource_path('css/design-system.css')));
    }
}
