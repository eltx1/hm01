<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Models\Publisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithIdentity;
use Tests\TestCase;

class WhatsAppContactTest extends TestCase
{
    use InteractsWithIdentity, RefreshDatabase;

    public function test_publisher_admins_and_viewers_can_contact_horus_from_shared_workspace_pages(): void
    {
        $this->seedIdentity();
        $organization = $this->makeOrganization(OrganizationType::Publisher);
        Publisher::withoutGlobalScopes()->create([
            'organization_id' => $organization->id,
            'legal_name' => 'Publisher LLC',
            'display_name' => 'Publisher',
            'status' => AccountStatus::Active,
        ]);

        foreach ([RoleName::PublisherAdmin, RoleName::PublisherViewer] as $role) {
            $user = $this->makeUser($organization, $role);
            foreach (['dashboard', 'account.index'] as $route) {
                $response = $this->actingAs($user)->get(route($route))->assertOk()
                    ->assertSee('href="https://wa.me/18058318277"', false)
                    ->assertSee('Chat with Horus Media on WhatsApp (opens in a new tab)')
                    ->assertSee('rel="noopener noreferrer"', false);

                $classes = $this->bodyClasses($response->getContent());
                $this->assertContains('hm-whatsapp-enabled', $classes);
                $this->assertContains('has-bottom-nav', $classes);
                $this->assertSame($route === 'dashboard', in_array('workspace-command-home', $classes, true));
            }
        }
    }

    public function test_contact_button_is_not_added_to_other_workspaces_or_login(): void
    {
        $this->seedIdentity();
        $this->get(route('login'))->assertOk()->assertDontSee('https://wa.me/18058318277', false);

        foreach ([
            [OrganizationType::HorusMedia, RoleName::SuperAdmin],
            [OrganizationType::Advertiser, RoleName::AdvertiserAdmin],
            [OrganizationType::Partner, RoleName::PartnerAdmin],
        ] as [$type, $role]) {
            $user = $this->makeUser($this->makeOrganization($type), $role);
            $response = $this->actingAs($user)->withSession(['two_factor_passed_at' => now()->timestamp])
                ->get(route('account.index'))->assertOk()
                ->assertDontSee('https://wa.me/18058318277', false);

            $this->assertNotContains('hm-whatsapp-enabled', $this->bodyClasses($response->getContent()));
        }
    }

    /** @return list<string> */
    private function bodyClasses(string $html): array
    {
        $matched = preg_match('/<body\\b[^>]*\\sclass="([^"]*)"/i', $html, $matches);
        $this->assertSame(1, $matched, 'The workspace body must expose its CSS classes.');

        return preg_split('/\\s+/', trim($matches[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
