<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Models\Publisher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

final class PublisherDirectorySearchTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private User $owner;
    private Publisher $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->owner = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, 'River Group'),
            RoleName::PublisherAdmin, ['email' => 'editor+ops@river.test']);
        $this->target = $this->makePublisherFor($this->owner, [
            'display_name' => 'Zebra News', 'legal_name' => 'Zebra Publishing LLC', 'billing_email' => 'ac_ct@money.test',
        ]);
        $this->target->contacts()->create(['organization_id' => $this->owner->organization_id,
            'name' => 'Support', 'email' => 'desk@contacts.test']);
        $this->actingAs($this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin))
            ->withSession(['two_factor_passed_at' => now()->timestamp]);
    }

    public function test_both_searches_handle_email_sources_domain_and_literal_wildcards(): void
    {
        $this->makeSiteFor($this->target, $this->owner, ['primary_domain' => 'journal.test']);
        foreach (['  EDITOR+Ops@River.Test ', 'ac_ct', 'desk@contacts', 'journal.test', 'River Group', 'Zebra Publishing', $this->target->id] as $term) {
            $this->post(route('admin.publishers.search'), ['q' => $term, 'status' => 'ACTIVE'])
                ->assertOk()->assertSee('Zebra News')->assertDontSee('desk@contacts.test');
            $this->postJson(route('workspace.search'), ['q' => $term])->assertOk()
                ->assertJsonPath('results.0.label', 'Zebra News')->assertDontSee('editor+ops@river.test');
        }
        foreach (['ac%ct', 'ac__ct', '%%', '__', '!!'] as $term) {
            $this->post(route('admin.publishers.search'), ['q' => $term])->assertOk()->assertSee('No publishers found');
            $this->postJson(route('workspace.search'), ['q' => $term])->assertOk()->assertExactJson(['results' => []]);
        }
        $this->post(route('admin.publishers.search'), ['q' => 'editor+', 'status' => 'SUSPENDED'])
            ->assertOk()->assertSee('No publishers found');
    }

    public function test_match_before_pagination_and_exact_email_before_the_six_result_limit(): void
    {
        $this->target->forceFill(['created_at' => now()->subDay()])->save();
        for ($i = 1; $i <= 25; $i++) {
            $this->makePublisherFor($this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin),
                ['display_name' => 'Another '.$i, 'billing_email' => $i.'editor+ops@river.test']);
        }
        $this->get(route('admin.publishers.index'))->assertOk()->assertSee('Email, name, domain or ID')->assertDontSee('Zebra News');
        $this->post(route('admin.publishers.search'), ['q' => 'editor+ops@river.test'])
            ->assertOk()->assertSeeInOrder(['Zebra News', 'Another '])->assertSee('Page 1 of 2');
        $this->post(route('admin.publishers.search'), ['q' => '@river.test', 'page' => 2])
            ->assertOk()->assertSee('Page 2 of 2')->assertSee('Zebra News');
        $this->postJson(route('workspace.search'), ['q' => 'editor+ops@river.test'])
            ->assertOk()->assertJsonCount(6, 'results')->assertJsonPath('results.0.label', 'Zebra News');
    }

    public function test_deleted_records_and_non_staff_access(): void
    {
        $this->owner->delete();
        $this->postJson(route('workspace.search'), ['q' => 'editor+ops'])->assertExactJson(['results' => []]);
        $this->target->delete();
        $this->post(route('admin.publishers.search'), ['q' => 'desk@contacts'])->assertOk()->assertSee('No publishers found');
        $this->postJson(route('workspace.search'), ['q' => 'Zebra'])->assertExactJson(['results' => []]);
        $other = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $this->makePublisherFor($other);
        $this->actingAs($other)->post(route('admin.publishers.search'), ['q' => 'billing'])->assertForbidden();
        $this->postJson(route('workspace.search'), ['q' => 'billing@publisher.test'])->assertExactJson(['results' => []]);
    }
}
