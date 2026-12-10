<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\PlacementStatus;
use App\Enums\PlacementType;
use App\Enums\RoleName;
use App\Models\Placement;
use App\Models\Site;
use App\Models\User;
use App\Services\Inventory\PlacementPresetBuilder;
use App\Services\Sites\SiteInstallationMessage;
use Database\Seeders\InventoryDeliverySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class SiteInstallationMessageTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private User $admin;

    private User $owner;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->seed(InventoryDeliverySeeder::class);
        $this->admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);
        $this->owner = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($this->owner, ['business_domain' => 'news.example']);
        $this->site = $this->makeSiteFor($publisher, $this->owner, ['primary_domain' => 'news.example']);
    }

    public function test_message_contains_the_loader_and_every_active_code_in_install_order(): void
    {
        $presets = app(PlacementPresetBuilder::class);
        $bundle = $presets->responsiveBundle($this->site, $this->admin);
        $video = $presets->create($this->site, 'video_floating', $this->admin, [], false, true);
        $anchor = $presets->create($this->site, 'sticky_bottom', $this->admin, [], false, true);
        $manual = Placement::withoutGlobalScopes()->create(['organization_id' => $this->site->organization_id, 'site_id' => $this->site->id,
            'name' => 'Sidebar 300x600', 'code' => 'sidebar-300x600', 'type' => PlacementType::Display, 'status' => PlacementStatus::Active]);
        $paused = Placement::withoutGlobalScopes()->create(['organization_id' => $this->site->organization_id, 'site_id' => $this->site->id,
            'name' => 'Paused leaderboard', 'code' => 'paused-leaderboard', 'type' => PlacementType::Display, 'status' => PlacementStatus::Paused]);
        $removed = Placement::withoutGlobalScopes()->create(['organization_id' => $this->site->organization_id, 'site_id' => $this->site->id,
            'name' => 'Removed rectangle', 'code' => 'removed-rectangle', 'type' => PlacementType::Display, 'status' => PlacementStatus::Active]);
        $removed->delete();
        $responsive = collect($bundle['placements'] ?? $bundle)->filter(fn ($p) => $p instanceof Placement)->values();
        $this->assertNotEmpty($responsive);

        $message = app(SiteInstallationMessage::class)->forSite($this->site->fresh());
        $text = $message['text'];

        $this->assertSame($responsive->count() + 2, $message['codes']);
        $this->assertSame(1, $message['automatic']);
        $this->assertStringContainsString('news.example', $text);
        $this->assertStringContainsString($this->site->installationCode(), $text);
        $this->assertStringContainsString('<head>', $text);
        foreach ($responsive as $placement) {
            $this->assertStringContainsString('▪ Responsive Display '.data_get($placement->metadata, 'responsive_bundle_index')."\n".$placement->installationCode(), $text);
        }
        $this->assertStringContainsString("▪ Video\n".$video->installationCode(), $text);
        $this->assertStringContainsString("▪ Sidebar 300x600\n".$manual->installationCode(), $text);
        $this->assertStringContainsString('• Bottom Edge Anchor', $text);
        $this->assertStringNotContainsString($anchor->installationCode(), $text);
        $this->assertStringNotContainsString($paused->code, $text);
        $this->assertStringNotContainsString($removed->code, $text);

        $order = array_map(fn (string $needle) => mb_strpos($text, $needle), [
            $this->site->installationCode(), $responsive->first()->installationCode(), $responsive->last()->installationCode(),
            $video->installationCode(), $manual->installationCode(), 'Bottom Edge Anchor', 'Important notes',
        ]);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        $this->assertStringEndsWith('Horus Media Team', $text);
        $this->assertStringStartsWith("Hello,\n\nHere are the Horus Media ad codes for your website news.example, ready to install.\n", $text);
        $this->assertStringContainsString("\nDomain: news.example\n", $text);
        $this->assertStringContainsString('1) Site loader for news.example (Horus Loader)', $text);
        $this->assertStringContainsString('• These codes are issued for news.example only.', $text);
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $text);
    }

    public function test_subdomain_site_name_and_authorized_domains_are_named_in_the_message(): void
    {
        $site = $this->makeSiteFor($this->site->publisher, $this->owner, ['primary_domain' => 'sport.example-news.com', 'display_name' => 'Example Sport']);
        $site->domains()->create(['organization_id' => $site->organization_id, 'domain' => 'live.example-news.com', 'is_primary' => false, 'verification_status' => 'PENDING', 'verification_token' => 'token-live']);

        $text = app(SiteInstallationMessage::class)->forSite($site->fresh())['text'];

        $this->assertStringContainsString('ad codes for your website sport.example-news.com, ready to install.', $text);
        $this->assertStringContainsString("Website: Example Sport\nDomain: sport.example-news.com\nAlso authorized: live.example-news.com\n", $text);
        $this->assertStringContainsString('Site loader for sport.example-news.com', $text);
        $this->assertStringContainsString('issued for sport.example-news.com only', $text);
    }

    public function test_message_without_active_ads_still_sends_the_loader_with_a_clear_note(): void
    {
        $message = app(SiteInstallationMessage::class)->forSite($this->site);

        $this->assertSame(0, $message['codes']);
        $this->assertStringContainsString($this->site->installationCode(), $message['text']);
        $this->assertStringContainsString('There are no active ad codes for this website yet', $message['text']);
        $this->assertStringNotContainsString('Responsive Display', $message['text']);
    }

    public function test_admin_site_and_inventory_pages_show_one_copy_button_without_listing_the_codes(): void
    {
        $presets = app(PlacementPresetBuilder::class);
        $presets->create($this->site, 'video_floating', $this->admin, [], false, true);
        $this->actingAs($this->admin)->withSession(['two_factor_passed_at' => now()->timestamp]);

        $expected = e(app(SiteInstallationMessage::class)->forSite($this->site->fresh())['text']);
        foreach ([route('admin.sites.show', $this->site), route('admin.sites.inventory.index', $this->site)] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, 'data-copy-target="site-tags-message-'.$this->site->id.'"'));
            $this->assertStringContainsString('Copy tags', $html);
            $this->assertStringContainsString('Loader + 1 active ad code', $html);
            $this->assertMatchesRegularExpression('/<textarea id="site-tags-message-[^"]+" hidden readonly aria-hidden="true">/', $html);
            $this->assertStringContainsString($expected, $html);
        }
    }

    public function test_publisher_site_page_has_no_copy_tags_button(): void
    {
        $this->actingAs($this->owner)->withSession(['two_factor_passed_at' => now()->timestamp]);

        $this->get(route('publisher.sites.show', $this->site))->assertOk()->assertDontSee('site-tags-message-', false);
    }
}
