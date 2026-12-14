<?php

namespace Tests\Feature;

use App\Enums\FinancialPeriodStatus;
use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\FinancialPeriod;
use App\Models\GlobalSetting;
use App\Models\PublisherAffiliateCommission;
use App\Models\PublisherStatement;
use App\Services\Reporting\AffiliateTerms;
use App\Services\Reporting\PublisherAffiliateService;
use App\Services\Reporting\PublisherStatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

final class PublisherAffiliateSystemTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    public function test_default_commission_is_five_percent_of_publisher_earnings_not_gross_or_other_affiliate_income(): void
    {
        [, $referrer, $referred] = $this->affiliateContext();
        $service = app(PublisherAffiliateService::class);
        $period = $this->period();

        $this->assertSame(500, $service->defaultRateBp());
        $this->assertSame(350, $service->calculateCommission(7000, 500));

        $source = PublisherStatement::withoutGlobalScopes()->create([
            'organization_id' => $referred->organization_id,
            'publisher_id' => $referred->id,
            'financial_period_id' => $period->id,
            'statement_number' => 'HM-AFF-SOURCE-001',
            'status' => 'FINALIZED',
            'currency' => 'USD',
            'gross_revenue_minor' => 20000,
            'net_revenue_minor' => 10000,
            'publisher_earnings_minor' => 7000,
            'affiliate_earnings_minor' => 9000,
            'balance_due_minor' => 16000,
            'line_items' => [],
            'snapshot' => [],
            'snapshot_hash' => hash('sha256', 'affiliate-source-001'),
            'finalized_at' => now(),
        ]);

        $summary = $service->reconcilePeriod($period, null);

        $this->assertSame(350, $summary[$referrer->id]['total_minor']);
        $this->assertDatabaseHas('publisher_affiliate_commissions', [
            'source_publisher_statement_id' => $source->id,
            'referrer_publisher_id' => $referrer->id,
            'referred_publisher_id' => $referred->id,
            'basis_minor' => 7000,
            'commission_rate_bp' => 500,
            'commission_minor' => 350,
        ]);
    }

    public function test_reconciliation_is_idempotent_and_affiliate_earnings_are_added_to_referrer_statement_without_reducing_referred_statement(): void
    {
        [, $referrer, $referred] = $this->affiliateContext();
        $service = app(PublisherAffiliateService::class);
        $period = $this->period();

        $source = PublisherStatement::withoutGlobalScopes()->create([
            'organization_id' => $referred->organization_id,
            'publisher_id' => $referred->id,
            'financial_period_id' => $period->id,
            'statement_number' => 'HM-AFF-SOURCE-002',
            'status' => 'FINALIZED',
            'currency' => 'USD',
            'gross_revenue_minor' => 10000,
            'net_revenue_minor' => 9000,
            'publisher_earnings_minor' => 7000,
            'balance_due_minor' => 7000,
            'line_items' => [],
            'snapshot' => [],
            'snapshot_hash' => hash('sha256', 'affiliate-source-002'),
            'finalized_at' => now(),
        ]);

        $first = $service->reconcilePeriod($period, null);
        $second = $service->reconcilePeriod($period, null);

        $this->assertSame(350, $first[$referrer->id]['total_minor']);
        $this->assertSame(350, $second[$referrer->id]['total_minor']);
        $this->assertSame(1, PublisherAffiliateCommission::query()->where('financial_period_id', $period->id)->count());
        $this->assertSame(7000, $source->fresh()->balance_due_minor);
        $this->assertSame(7000, $source->fresh()->publisher_earnings_minor);

        $referrerStatement = app(PublisherStatementService::class)->generate(
            $period,
            $referrer,
            null,
            $second[$referrer->id]['total_minor'],
            $second[$referrer->id]['line_items'],
        );

        $this->assertSame(0, $referrerStatement->publisher_earnings_minor);
        $this->assertSame(350, $referrerStatement->affiliate_earnings_minor);
        $this->assertSame(350, $referrerStatement->balance_due_minor);
        $this->assertSame(350, data_get($referrerStatement->snapshot, 'affiliate_earnings_minor'));
        $this->assertSame('AFFILIATE', data_get($referrerStatement->line_items, '0.source'));
    }

    public function test_rate_is_snapshotted_and_later_default_changes_do_not_mutate_finalized_commission_rows(): void
    {
        [$admin, $referrer, $referred] = $this->affiliateContext();
        $period = $this->period();
        $source = PublisherStatement::withoutGlobalScopes()->create([
            'organization_id' => $referred->organization_id,
            'publisher_id' => $referred->id,
            'financial_period_id' => $period->id,
            'statement_number' => 'HM-AFF-SOURCE-003',
            'status' => 'FINALIZED',
            'currency' => 'USD',
            'publisher_earnings_minor' => 10000,
            'balance_due_minor' => 10000,
            'line_items' => [],
            'snapshot' => [],
            'snapshot_hash' => hash('sha256', 'affiliate-source-003'),
            'finalized_at' => now(),
        ]);

        app(PublisherAffiliateService::class)->reconcilePeriod($period, $admin);
        $commission = PublisherAffiliateCommission::query()->where('source_publisher_statement_id', $source->id)->firstOrFail();
        $this->assertSame(500, $commission->commission_rate_bp);
        $this->assertSame(500, $commission->commission_minor);

        GlobalSetting::query()->updateOrCreate(
            ['key' => PublisherAffiliateService::SETTING_KEY],
            ['value' => ['commission_bp' => 1000], 'changed_by' => $admin->id],
        );

        $service = app(PublisherAffiliateService::class);
        $this->assertSame(1000, $service->defaultRateBp());
        $this->assertSame(1000, $service->effectiveRateBp($referrer->fresh()));

        $referrer->update(['affiliate_commission_override_bp' => 750]);
        $this->assertSame(750, $service->effectiveRateBp($referrer->fresh()));
        $this->assertSame(500, $commission->fresh()->commission_rate_bp);
        $this->assertSame(500, $commission->fresh()->commission_minor);
    }

    public function test_closed_period_affiliate_ledger_cannot_be_rebuilt(): void
    {
        $this->affiliateContext();
        $period = $this->period();
        $period->update(['status' => FinancialPeriodStatus::Closed]);

        $this->expectException(ValidationException::class);
        app(PublisherAffiliateService::class)->reconcilePeriod($period->fresh(), null);
    }

    public function test_referral_created_after_period_end_does_not_backdate_commission(): void
    {
        [, $referrer, $referred] = $this->affiliateContext();
        $period = $this->period();
        $referred->update(['referred_at' => now()]);

        PublisherStatement::withoutGlobalScopes()->create([
            'organization_id' => $referred->organization_id,
            'publisher_id' => $referred->id,
            'financial_period_id' => $period->id,
            'statement_number' => 'HM-AFF-SOURCE-004',
            'status' => 'FINALIZED',
            'currency' => 'USD',
            'publisher_earnings_minor' => 10000,
            'balance_due_minor' => 10000,
            'line_items' => [],
            'snapshot' => [],
            'snapshot_hash' => hash('sha256', 'affiliate-source-004'),
            'finalized_at' => now(),
        ]);

        $summary = app(PublisherAffiliateService::class)->reconcilePeriod($period, null);

        $this->assertArrayNotHasKey($referrer->id, $summary);
        $this->assertSame(0, PublisherAffiliateCommission::query()->where('financial_period_id', $period->id)->count());
    }

    public function test_existing_referral_attribution_is_not_replaced_by_a_later_signup_code(): void
    {
        [, $referrer, $referred] = $this->affiliateContext();
        $service = app(PublisherAffiliateService::class);

        $result = $service->attribute($referred, 'NOT-A-REAL-CODE');

        $this->assertSame($referrer->id, $result->referred_by_publisher_id);
    }

    public function test_invalid_referral_code_is_rejected_for_an_unattributed_publisher(): void
    {
        [, , $referred] = $this->affiliateContext();
        $service = app(PublisherAffiliateService::class);
        $referred->forceFill(['referred_by_publisher_id' => null, 'referred_at' => null])->save();

        $this->expectException(ValidationException::class);
        $service->attribute($referred->fresh(), 'NOT-A-REAL-CODE');
    }

    public function test_referral_progress_counts_only_authorized_non_deleted_site_aggregates(): void
    {
        [, $referrer, $referred, $referrerUser, $referredUser] = $this->affiliateContext();
        $active = $this->makeSiteFor($referred, $referredUser, ['primary_domain' => 'private-active.example.test']);
        $active->update(['status' => 'ACTIVE']);
        $this->makeSiteFor($referred, $referredUser, ['primary_domain' => 'private-draft.example.test', 'status' => 'DRAFT']);
        $deleted = $this->makeSiteFor($referred, $referredUser, ['primary_domain' => 'private-deleted.example.test', 'status' => 'ACTIVE']);
        $deleted->update(['status' => 'ACTIVE']);
        $deleted->delete();
        $this->actingAs($referrerUser)->get(route('publisher.affiliate.index'))->assertOk()
            ->assertViewHas('referralsCount', 1)->assertSee('1 active website(s)')->assertSee('1 awaiting setup or review')
            ->assertDontSee('private-active.example.test')->assertDontSee('private-draft.example.test')
            ->assertDontSee('private-deleted.example.test');
    }

    public function test_native_post_saves_the_referrer_rate_and_returns_to_a_readable_page(): void
    {
        [$admin, $referrer, $child, $user] = $this->affiliateContext();
        $url = route('admin.publisher-affiliates.publishers.update', $referrer);
        $index = route('admin.publisher-affiliates.index');
        $fields = ['referral_code' => $referrer->referral_code, 'commission_percent' => '10', 'referred_by_publisher_id' => ''];
        $this->actingAs($user)->post($url, $fields)->assertForbidden();
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $this->from($url)->post($url, $fields)->assertStatus(303)->assertRedirect($index)->assertSessionHasNoErrors();
        $this->get($index)->assertOk()->assertSee('10.00%');
        $this->assertSame($referrer->id, $child->fresh()->referred_by_publisher_id);
        $this->assertNull($child->fresh()->affiliate_commission_override_bp);
        $this->assertSame(500, app(PublisherAffiliateService::class)->defaultRateBp());
        $terms = new AffiliateTerms([$referrer->fresh(), $child]);
        $this->assertSame(500, $terms->rate($referrer->id, today()->toDateString()));
        $this->assertSame(1000, $terms->rate($referrer->id, today()->addDay()->toDateString()));
        $this->post($url, ['_method' => 'PUT'] + $fields)->assertRedirect($index);
        $this->assertSame(1, AuditLog::where('event', 'publisher_affiliate.publisher.updated')->count());
        $this->get($url)->assertMethodNotAllowed();
    }

    public function test_manage_adds_a_second_pair_in_the_correct_direction_and_rolls_back_conflicts(): void
    {
        [$admin, $existingParent, $existingChild] = $this->affiliateContext();
        $parent = $this->makePublisherFor($this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin));
        $child = $this->makePublisherFor($this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin));
        $index = route('admin.publisher-affiliates.index');
        $save = route('admin.publisher-affiliates.publishers.update', $parent);
        $fields = ['editing_publisher_id' => $parent->id, 'referral_code' => $parent->referral_code,
            'commission_percent' => '10', 'referred_by_publisher_id' => '', 'new_referral_id' => $child->id];
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])->from($index);
        $this->post($save, ['new_referral_id' => $existingChild->id] + $fields)->assertSessionHasErrors('publisher_ids');
        $this->post($save, ['new_referral_id' => $parent->id] + $fields)->assertSessionHasErrors('new_referral_id');
        $this->post($save, ['referred_by_publisher_id' => $child->id] + $fields)->assertSessionHasErrors('referred_by_publisher_id');
        $this->assertNull($parent->fresh()->affiliate_commission_override_bp);
        $this->assertNull($parent->fresh()->referred_by_publisher_id);
        $this->assertNull($child->fresh()->referred_by_publisher_id);
        $this->assertSame(0, AuditLog::where('event', 'publisher_affiliate.publisher.updated')->count());
        $this->post($save, $fields)->assertStatus(303)->assertRedirect($index)->assertSessionHasNoErrors();
        $this->post($save, $fields)->assertSessionHasNoErrors();
        $this->assertSame(2, AuditLog::where('event', 'publisher_affiliate.publisher.updated')->count());
        $this->assertSame($existingParent->id, $existingChild->fresh()->referred_by_publisher_id);
        $this->assertNull($existingParent->fresh()->affiliate_commission_override_bp);
        $this->assertSame(1000, $parent->fresh()->affiliate_commission_override_bp);
        $this->assertNull($parent->fresh()->referred_by_publisher_id);
        $this->assertSame($parent->id, $child->fresh()->referred_by_publisher_id);
        $this->assertNull($child->fresh()->affiliate_commission_override_bp);
        $this->assertSame(today()->addDay()->toDateString(), $child->fresh()->referred_at->toDateString());
    }

    public function test_native_post_for_defaults_is_protected_and_returns_to_affiliates(): void
    {
        [$admin, , , $user] = $this->affiliateContext();
        $url = route('admin.publisher-affiliates.settings.update');
        $fields = ['commission_percent' => '6.25'];
        $this->actingAs($user)->post($url, $fields)->assertForbidden();
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $this->post($url, $fields)->assertStatus(303)->assertRedirect(route('admin.publisher-affiliates.index'));
        $this->assertSame(625, app(PublisherAffiliateService::class)->defaultRateBp());
        $this->get($url)->assertMethodNotAllowed();
    }

    public function test_assignment_and_optional_referrer_rate_are_atomic_and_prospective(): void
    {
        [$admin, $referrer, $child] = $this->affiliateContext();
        $child->update(['referred_by_publisher_id' => null, 'referred_at' => null]);
        $another = $this->makePublisherFor($this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin));
        $index = route('admin.publisher-affiliates.index');
        $url = route('admin.publisher-affiliates.assign');
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])->from($index);
        $fields = ['referrer_id' => $referrer->id, 'publisher_ids' => [$child->id], 'referrer_commission_percent' => '10'];
        $this->post($url, ['referrer_commission_percent' => '100.01'] + $fields)->assertSessionHasErrors('referrer_commission_percent');
        $this->assertNull($child->fresh()->referred_by_publisher_id);
        $this->post($url, ['publisher_ids' => [$referrer->id, $child->id]] + $fields)->assertSessionHasErrors('referred_by_publisher_id');
        $this->assertNull($referrer->fresh()->affiliate_commission_override_bp);
        $this->assertNull($child->fresh()->referred_by_publisher_id);
        $this->post($url, $fields)->assertStatus(303)->assertRedirect($index)->assertSessionHasNoErrors();
        $this->post($url, $fields)->assertSessionHasNoErrors();
        $this->assertSame(2, AuditLog::where('event', 'publisher_affiliate.publisher.updated')->count());
        $this->post($url, ['publisher_ids' => [$another->id], 'referrer_commission_percent' => ''] + $fields)->assertSessionHasNoErrors();
        $this->assertSame($referrer->id, $another->fresh()->referred_by_publisher_id);
        $this->assertSame(1000, $referrer->fresh()->affiliate_commission_override_bp);
        $this->assertNull($child->fresh()->affiliate_commission_override_bp);
        $terms = new AffiliateTerms([$referrer->fresh(), $child->fresh()]);
        $this->assertNull($terms->referrer($child->id, today()->toDateString()));
        $this->assertSame($referrer->id, $terms->referrer($child->id, today()->addDay()->toDateString()));
        $this->assertSame(1000, $terms->rate($referrer->id, today()->addDay()->toDateString()));
        $this->assertSame(500, app(PublisherAffiliateService::class)->defaultRateBp());
    }

    private function affiliateContext(): array
    {
        $this->seedIdentity();
        $horus = $this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media');
        $admin = $this->makeUser($horus, RoleName::SuperAdmin);

        $referrerOrg = $this->makeOrganization(OrganizationType::Publisher, 'Referrer Publisher');
        $referrerUser = $this->makeUser($referrerOrg, RoleName::PublisherAdmin);
        $referrer = $this->makePublisherFor($referrerUser, [
            'legal_name' => 'Referrer Publisher LLC',
            'display_name' => 'Referrer Publisher',
            'billing_email' => 'referrer@example.test',
        ]);

        $referredOrg = $this->makeOrganization(OrganizationType::Publisher, 'Referred Publisher');
        $referredUser = $this->makeUser($referredOrg, RoleName::PublisherAdmin);
        $referred = $this->makePublisherFor($referredUser, [
            'legal_name' => 'Referred Publisher LLC',
            'display_name' => 'Referred Publisher',
            'billing_email' => 'referred@example.test',
            'referred_by_publisher_id' => $referrer->id,
            'referred_at' => now()->subMonthsNoOverflow(2),
        ]);

        return [$admin, $referrer, $referred, $referrerUser, $referredUser];
    }

    private function period(): FinancialPeriod
    {
        $date = now()->subMonthNoOverflow()->startOfMonth();

        return FinancialPeriod::query()->create([
            'period_key' => $date->format('Y-m'),
            'starts_on' => $date,
            'ends_on' => $date->endOfMonth(),
            'currency' => 'USD',
            'status' => FinancialPeriodStatus::Closing,
        ]);
    }
}
