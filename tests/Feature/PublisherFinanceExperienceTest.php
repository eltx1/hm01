<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\PublisherInvoiceStatus;
use App\Enums\PublisherPaymentProfileStatus;
use App\Enums\ReportFinality;
use App\Enums\ReportGranularity;
use App\Enums\ReportSourceCode;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\FinancialPeriod;
use App\Models\PublisherContract;
use App\Models\PublisherPaymentProfile;
use App\Models\PublisherStatement;
use App\Models\ReportSource;
use App\Models\ReportSourceConnection;
use App\Services\Reporting\PublisherFinanceService;
use App\Services\Reporting\PublisherPaymentProfileService;
use App\Services\Reporting\PublisherPaymentService;
use App\Services\Reporting\ReportImportService;
use Database\Seeders\InventoryDeliverySeeder;
use Database\Seeders\ReportingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class PublisherFinanceExperienceTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    public function test_publisher_roles_render_all_finance_routes_with_theme_and_only_authorized_controls(): void
    {
        [, $publisher, $admin, $viewer] = $this->context();
        $statement = $this->statement($publisher, 'HM-ROLE-ROUTES', 15000, 10000, PublisherInvoiceStatus::Required);
        foreach ([$admin, $viewer] as $user) {
            $this->actingAs($user);
            foreach (['publisher.reporting.index', 'publisher.finance.overview', 'publisher.finance.statements.index',
                'publisher.finance.payment-method.edit', 'publisher.finance.payouts.index'] as $route) {
                $this->get(route($route))->assertOk()->assertSee('data-theme-toggle', false)
                    ->assertSee('data-hm-theme="light"', false)->assertSee('data-hm-theme-default="light"', false)->assertSee('assets/dashboard-theme.js', false);
            }
            $page = $this->get(route('publisher.finance.statements.show', $statement))->assertOk();
            if ($user->is($admin)) {
                $page->assertSee('Upload private invoice');
                $this->get(route('publisher.finance.payment-method.edit'))->assertSee('Save payment method');
            } else {
                $page->assertDontSee('Upload private invoice');
                $this->get(route('publisher.finance.payment-method.edit'))->assertDontSee('Save payment method');
            }
            $this->get(route('admin.finance.overview'))->assertForbidden();
        }
    }

    public function test_ineligible_statement_invoice_uploads_leave_state_and_storage_unchanged(): void
    {
        Storage::fake('local');
        [$finance, $publisher, $user] = $this->context();
        $profile = app(PublisherPaymentProfileService::class)->save($publisher, [
            'beneficiary_name' => 'Publisher', 'payment_method' => 'WISE', 'currency' => 'USD',
            'country' => 'US', 'account_reference' => 'WISE-1234',
        ], $user);
        app(PublisherPaymentProfileService::class)->review($profile, PublisherPaymentProfileStatus::Verified, $finance);
        $statement = $this->statement($publisher, 'HM-INVOICE-STATES', 15000, 0, PublisherInvoiceStatus::Required);
        foreach ([
            ['status' => 'PAID'], ['balance_due_minor' => 0], ['status' => 'DRAFT'], ['finalized_at' => null],
            ['status' => 'CARRIED_FORWARD'], ['status' => 'BELOW_THRESHOLD'], ['payment_threshold_minor' => 20000],
            ['publisher_invoice_status' => 'NOT_REQUIRED'],
        ] as $overrides) {
            $statement->update(array_replace([
                'status' => 'PAYABLE', 'balance_due_minor' => 15000, 'payment_threshold_minor' => 0,
                'finalized_at' => now(), 'publisher_invoice_status' => 'REQUIRED',
            ], $overrides));
            $before = $statement->fresh()->getAttributes();
            $this->actingAs($user)->get(route('publisher.finance.statements.show', $statement))
                ->assertOk()->assertDontSee('Upload private invoice');
            foreach (['publisher.finance.statements.invoice', 'publisher.reporting.statements.invoice'] as $route) {
                $this->post(route($route, $statement), [
                    'invoice_number' => 'INVALID', 'invoice' => UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf'),
                ])->assertSessionHasErrors('invoice');
            }
            $this->assertSame($before, $statement->fresh()->getAttributes());
            $this->assertSame([], Storage::disk('local')->allFiles());
            if (($overrides['publisher_invoice_status'] ?? null) !== 'NOT_REQUIRED') {
                $overview = app(PublisherFinanceService::class)->overview($publisher->fresh());
                $this->assertFalse($overview['currencies']->firstWhere('currency', 'USD')['readiness']['ready']);
                $this->assertFalse(collect($overview['actions'])->contains(fn ($action) => str_starts_with($action['code'], 'UPLOAD_INVOICE_')));
            }
        }
    }

    public function test_zero_balance_generation_does_not_request_an_invoice_and_review_cannot_reopen_paid_statement(): void
    {
        [$finance, $publisher, $user] = $this->context();
        PublisherContract::withoutGlobalScopes()->where('publisher_id', $publisher->id)->update(['payment_threshold' => '0.00']);
        $period = FinancialPeriod::create([
            'period_key' => now()->format('Y-m'), 'currency' => 'USD',
            'starts_on' => now()->startOfMonth(), 'ends_on' => now()->endOfMonth(), 'status' => 'CLOSING',
        ]);
        $service = app(\App\Services\Reporting\PublisherStatementService::class);
        $statement = $service->generate($period, $publisher, $finance);
        $this->assertSame(PublisherInvoiceStatus::NotRequired, $statement->publisher_invoice_status);
        $this->assertFalse($statement->canUploadInvoice());
        $statement->update(['status' => 'PAID', 'publisher_invoice_status' => 'RECEIVED',
            'publisher_invoice_path' => 'private.pdf', 'publisher_invoice_number' => 'OLD']);
        $this->actingAs($finance)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.finance.statements.invoice-review', $statement), ['publisher_invoice_status' => 'ACCEPTED'])
            ->assertSessionHasErrors('publisher_invoice_status');
        $this->assertSame('PAID', $statement->fresh()->status->value);
    }

    public function test_publisher_finance_pages_separate_estimated_finalized_and_currencies(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(10));

        [$admin, $publisher, $publisherAdmin, , $site] = $this->context();
        $connection = $this->connection($admin->organization_id);
        $estimatedDate = now()->startOfMonth()->addDay()->toImmutable();
        $finalizedDate = $estimatedDate->addDay();
        $euroDate = $estimatedDate->addDays(2);

        app(ReportImportService::class)->importRows($connection, [[
            'date' => $estimatedDate, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 1000, 'gross_revenue_minor' => 10000, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Estimated, $estimatedDate, $estimatedDate, $admin, 'publisher-estimated');
        app(ReportImportService::class)->importRows($connection, [[
            'date' => $finalizedDate, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 2000, 'gross_revenue_minor' => 20000, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $finalizedDate, $finalizedDate, $admin, 'publisher-finalized');
        app(ReportImportService::class)->importRows($connection, [[
            'date' => $euroDate, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 500, 'gross_revenue_minor' => 5000, 'currency' => 'EUR',
        ]], ReportGranularity::Daily, ReportFinality::Estimated, $euroDate, $euroDate, $admin, 'publisher-eur-estimated');

        $response = $this->actingAs($publisherAdmin)->get(route('publisher.finance.overview'));
        $response->assertOk()
            ->assertSee('Reports &amp; earnings', false)
            ->assertSee('Reporting currency · USD')
            ->assertSee('Estimated earnings')
            ->assertSee('Finalized earnings')
            ->assertSee('USD 70.00')
            ->assertSee('USD 140.00')
            ->assertSee('Older accounting records in other currencies (1)')
            ->assertSee('EUR records')
            ->assertDontSee('EUR 35.00');
        $this->get(route('publisher.finance.statements.index'))->assertOk();
        $this->get(route('publisher.finance.payment-method.edit'))->assertOk();
        $this->get(route('publisher.finance.payouts.index'))->assertOk();
        $this->get(route('publisher.reporting.index'))->assertOk();
    }

    public function test_finance_does_not_promote_ineligible_finalized_rows_to_contractual_earnings(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(10));
        [$admin, $publisher, $publisherAdmin, , $site] = $this->context();
        $connection = $this->connection($admin->organization_id);
        foreach ([1 => 10000, 2 => 5000] as $day => $gross) {
            $date = now()->startOfMonth()->addDays($day)->toImmutable();
            app(ReportImportService::class)->importRows($connection, [[
                'date' => $date->toDateString(), 'publisher_id' => $publisher->id, 'site_id' => $site->id,
                'impressions' => 100, 'gross_revenue_minor' => $gross, 'currency' => 'USD',
            ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $admin, 'eligibility-'.$day);
        }
        // Legacy/corrected data can retain FINALIZED while settlement is withheld.
        \App\Models\DailyReport::withoutGlobalScopes()
            ->whereDate('report_date', now()->startOfMonth()->addDays(2)->toDateString())
            ->update(['settlement_eligible' => false]);
        $this->actingAs($publisherAdmin);
        $summary = app(PublisherFinanceService::class)->dashboard($publisher);
        $this->assertSame(7000, $summary['primary']['finalized_earnings_minor']);
        $this->assertSame(3500, $summary['primary']['estimated_earnings_minor']);
        $this->assertSame(100, $summary['impressions']);
        $this->assertSame(0, $summary['primary']['current_payable_minor']);
    }

    public function test_publisher_today_so_far_exposes_only_estimated_contractual_earnings(): void
    {
        [$admin, $publisher, $publisherAdmin, , $site] = $this->context();
        $connection = $this->connection($admin->organization_id);
        $today = now()->toImmutable();

        app(ReportImportService::class)->importRows($connection, [[
            'date' => $today->toDateString(),
            'publisher_id' => $publisher->id,
            'site_id' => $site->id,
            'impressions' => 321,
            'clicks' => 7,
            'gross_revenue_minor' => 10000,
            'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Estimated, $today, $today, $admin, 'publisher-today-estimate');

        $page = $this->actingAs($publisherAdmin)->get(route('publisher.finance.overview'));
        $page->assertOk()
            ->assertSee('Today so far')
            ->assertSee('321')
            ->assertSee('7')
            ->assertSee('USD 70.00')
            ->assertSee('Your contractual share');

        $summary = app(PublisherFinanceService::class)->overview($publisher);
        $usd = $summary['currencies']->firstWhere('currency', 'USD');
        $this->assertTrue($usd['today_available']);
        $this->assertSame(7000, $usd['today_estimated_earnings_minor']);
        $this->assertArrayNotHasKey('latest_statement', $usd);
    }

    public function test_dashboard_keeps_finalized_statement_balance_separate_from_performance(): void
    {
        [$admin, $publisher, $publisherAdmin] = $this->context();
        $this->statement($publisher, 'HM-SYNTHETIC-STATEMENT', 12345, 10000, PublisherInvoiceStatus::NotRequired);

        $this->actingAs($publisherAdmin)->get(route('dashboard'))->assertOk()
            ->assertSee('From your latest finalized statement')
            ->assertSee('<bdi>$123.45</bdi>', false)
            ->assertSee('Waiting for today’s report');

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('dashboard'))->assertOk()
            ->assertSee('Outstanding on latest statements, not limited to this month')
            ->assertSee('<bdi>$123.45</bdi>', false);
    }

    public function test_publisher_finance_projection_never_contains_gross_net_or_horus_margin(): void
    {
        [, $publisher] = $this->context();
        $statement = $this->statement($publisher, 'HM-SAFE-PROJECTION', 5000, 10000, PublisherInvoiceStatus::NotRequired, null, [[
            'source' => 'HORUS_GAM',
            'site' => 'Publisher Site',
            'impressions' => 50,
            'gross_revenue_minor' => 10000,
            'net_revenue_minor' => 8000,
            'publisher_earnings_minor' => 5000,
            'horus_earnings_minor' => 3000,
        ]]);

        $projection = app(PublisherFinanceService::class)->statement($statement);
        $payload = json_encode($projection, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('gross_revenue_minor', $payload);
        $this->assertStringNotContainsString('net_revenue_minor', $payload);
        $this->assertStringNotContainsString('horus_earnings_minor', $payload);
        $this->assertStringNotContainsString('deductions_minor', $payload);
        $this->assertSame(5000, $projection['line_items'][0]['amount_minor']);
    }

    public function test_publisher_dashboard_uses_one_canonical_usd_currency_without_mixing_legacy_money(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(10));

        [$admin, $publisher, $publisherAdmin, , $site] = $this->context();
        $usd = $this->connection($admin->organization_id, 'USD', 'publisher-finance-usd');
        $eur = $this->connection($admin->organization_id, 'EUR', 'publisher-finance-eur');
        $date = now()->startOfMonth()->addDay()->toImmutable();

        app(ReportImportService::class)->importRows($usd, [[
            'date' => $date->toDateString(), 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 100, 'gross_revenue_minor' => 10000, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $admin, 'dashboard-usd');
        app(ReportImportService::class)->importRows($eur, [[
            'date' => $date->toDateString(), 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 50, 'gross_revenue_minor' => 5000, 'currency' => 'EUR',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $admin, 'dashboard-eur');

        $summary = app(PublisherFinanceService::class)->dashboard($publisher);
        $this->assertSame('USD', $summary['canonical_currency']);
        $this->assertSame(100, $summary['impressions']);
        $this->assertSame(7000, $summary['primary']['finalized_earnings_minor']);
        $this->assertSame(1, $summary['legacy_currency_count']);

        $page = $this->actingAs($publisherAdmin)->get(route('dashboard'));
        $page->assertOk()
            ->assertSee('Reports &amp; earnings', false)
            ->assertSee('Earnings · last 30 days')
            ->assertSee('$70.00')
            ->assertSee('Older records in other currencies')
            ->assertDontSee('35.00');
    }

    public function test_publisher_finance_always_exposes_canonical_usd_even_with_only_legacy_currency_context(): void
    {
        [, $publisher, $publisherAdmin] = $this->context();
        PublisherContract::withoutGlobalScopes()
            ->where('publisher_id', $publisher->id)
            ->update(['currency' => 'EUR']);

        $overview = app(PublisherFinanceService::class)->overview($publisher);
        $this->assertNotNull($overview['currencies']->firstWhere('currency', 'USD'));
        $this->assertNotNull($overview['currencies']->firstWhere('currency', 'EUR'));

        $this->actingAs($publisherAdmin)->get(route('publisher.finance.overview'))
            ->assertOk()
            ->assertSee('Reporting currency · USD');
    }

    public function test_payment_profile_is_encrypted_masked_audited_and_reverification_is_automatic(): void
    {
        [$finance, $publisher, $publisherAdmin] = $this->context();
        $sensitive = 'PRIVATE-DESTINATION-9876';

        $this->actingAs($publisherAdmin)->put(route('publisher.finance.payment-method.update'), [
            'beneficiary_name' => 'Publisher Beneficiary', 'payment_method' => 'BANK_TRANSFER',
            'currency' => 'USD', 'country' => 'US', 'billing_address' => 'Publisher address',
            'account_reference' => $sensitive, 'routing_reference' => 'PRIVATE-ROUTING',
            'tax_identifier' => 'PRIVATE-TAX-ID',
        ])->assertRedirect();

        $profile = PublisherPaymentProfile::withoutGlobalScopes()->where('publisher_id', $publisher->id)->firstOrFail();
        $this->assertSame(PublisherPaymentProfileStatus::PendingVerification, $profile->verification_status);
        $this->assertFalse($profile->is_verified);
        $this->assertSame('9876', $profile->account_last_four);
        $raw = DB::table('publisher_payment_profiles')->where('id', $profile->id)->first();
        $this->assertStringNotContainsString($sensitive, (string) $raw->payment_details);
        $this->assertStringNotContainsString('PRIVATE-TAX-ID', (string) $raw->tax_identifier);

        $page = $this->get(route('publisher.finance.payment-method.edit'));
        $page->assertOk()->assertSee('••••9876')->assertDontSee($sensitive)->assertDontSee('PRIVATE-ROUTING')->assertDontSee('PRIVATE-TAX-ID');

        $this->actingAs($finance)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.publishers.payment-profile.review', $publisher), ['verification_status' => 'VERIFIED'])
            ->assertRedirect();
        $this->assertSame(PublisherPaymentProfileStatus::Verified, $profile->fresh()->verification_status);

        $replacement = 'NEW-PRIVATE-DESTINATION-1234';
        $this->actingAs($publisherAdmin)->put(route('publisher.finance.payment-method.update'), [
            'beneficiary_name' => 'Publisher Beneficiary', 'payment_method' => 'BANK_TRANSFER',
            'currency' => 'USD', 'country' => 'US', 'billing_address' => 'Publisher address',
            'account_reference' => $replacement, 'routing_reference' => 'NEW-PRIVATE-ROUTING',
        ])->assertRedirect();

        $profile->refresh();
        $this->assertSame(PublisherPaymentProfileStatus::NeedsUpdate, $profile->verification_status);
        $this->assertFalse($profile->is_verified);
        $this->assertNull($profile->verified_at);
        $this->assertNull($profile->verified_by);
        $auditPayload = AuditLog::query()->where('event', 'publisher.payment_profile.destination_changed')->latest()->firstOrFail()->toJson();
        $this->assertStringNotContainsString($replacement, $auditPayload);
        $this->assertStringNotContainsString('NEW-PRIVATE-ROUTING', $auditPayload);
        $this->assertStringNotContainsString('PRIVATE-TAX-ID', AuditLog::query()->get()->toJson());
    }

    public function test_sensitive_profile_values_are_not_flashed_after_validation_failure(): void
    {
        [, , $publisherAdmin] = $this->context();
        $this->actingAs($publisherAdmin)->from(route('publisher.finance.payment-method.edit'))
            ->put(route('publisher.finance.payment-method.update'), [
                'beneficiary_name' => 'Publisher', 'payment_method' => 'BANK_TRANSFER',
                'currency' => 'USD', 'country' => 'INVALID',
                'account_reference' => 'MUST-NOT-FLASH', 'routing_reference' => 'SECRET-ROUTING',
                'tax_identifier' => 'SECRET-TAX',
            ])->assertRedirect(route('publisher.finance.payment-method.edit'))->assertSessionHasErrors('country');

        $oldInput = session()->getOldInput();
        $this->assertArrayNotHasKey('account_reference', $oldInput);
        $this->assertArrayNotHasKey('routing_reference', $oldInput);
        $this->assertArrayNotHasKey('tax_identifier', $oldInput);
    }

    public function test_statement_invoice_and_download_enforce_object_ownership_and_private_storage(): void
    {
        Storage::fake('local');
        [, $publisher, $publisherAdmin, $publisherViewer] = $this->context();
        $own = $this->statement($publisher, 'HM-OWN-STATEMENT', 12000, 10000, PublisherInvoiceStatus::Required);

        $otherOrg = $this->makeOrganization(OrganizationType::Publisher, 'Other Publisher');
        $otherUser = $this->makeUser($otherOrg, RoleName::PublisherAdmin);
        $otherPublisher = $this->makePublisherFor($otherUser, ['display_name' => 'Other Publisher']);
        $other = $this->statement($otherPublisher, 'HM-OTHER-PRIVATE', 15000, 10000, PublisherInvoiceStatus::Received, 'publisher-invoices/other/private.pdf');
        Storage::disk('local')->put('publisher-invoices/other/private.pdf', 'other-private-invoice');

        $this->actingAs($publisherAdmin)->get(route('publisher.finance.statements.index'))
            ->assertOk()->assertSee('HM-OWN-STATEMENT')->assertDontSee('HM-OTHER-PRIVATE');
        $this->get(route('publisher.finance.statements.show', $own))
            ->assertOk()->assertSee('Publisher earnings')->assertDontSee('Gross Revenue')->assertDontSee('Net Revenue');
        $this->get(route('publisher.finance.statements.show', $other))->assertNotFound();
        $this->get(route('publisher.finance.statements.csv', $other))->assertNotFound();
        $this->get(route('publisher.finance.statements.invoice.download', $other))->assertNotFound();
        $this->post(route('publisher.finance.statements.invoice', $other), [
            'invoice_number' => 'TAMPERED',
            'invoice' => UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf'),
        ])->assertNotFound();

        $this->post(route('publisher.finance.statements.invoice', $own), [
            'invoice_number' => 'PUB-INV-100',
            'invoice' => UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf'),
        ])->assertRedirect();
        $own->refresh();
        $this->assertSame(PublisherInvoiceStatus::Received, $own->publisher_invoice_status);
        Storage::disk('local')->assertExists($own->publisher_invoice_path);
        $this->get(route('publisher.finance.statements.invoice.download', $own))->assertOk();

        $this->actingAs($publisherViewer)->post(route('publisher.finance.statements.invoice', $own), [
            'invoice_number' => 'VIEWER-TAMPER',
            'invoice' => UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf'),
        ])->assertForbidden();
    }

    public function test_safe_statement_csv_neutralizes_formula_cells_and_excludes_internal_economics(): void
    {
        [, $publisher, $publisherAdmin] = $this->context();
        $statement = $this->statement($publisher, 'HM-CSV-SAFE', 5000, 10000, PublisherInvoiceStatus::NotRequired, null, [[
            'source' => '=PRIVATE_SOURCE', 'site' => '=HYPERLINK("bad")', 'impressions' => 10,
            'gross_revenue_minor' => 10000, 'net_revenue_minor' => 8000,
            'publisher_earnings_minor' => 5000,
        ]]);

        $response = $this->actingAs($publisherAdmin)->get(route('publisher.finance.statements.csv', $statement));
        $response->assertOk();
        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('PRIVATE_SOURCE', $csv);
        $this->assertStringNotContainsString('Gross Revenue Minor', $csv);
        $this->assertStringNotContainsString('Net Revenue Minor', $csv);
        $this->assertStringNotContainsString('Deductions', $csv);
    }

    public function test_partial_payout_history_uses_settled_amount_and_never_creation_as_payment(): void
    {
        [$finance, $publisher, $publisherAdmin] = $this->context();
        $approver = $this->makeUser($finance->organization, RoleName::FinanceAdmin);
        $profile = app(PublisherPaymentProfileService::class)->save($publisher, [
            'beneficiary_name' => 'Publisher Beneficiary', 'payment_method' => 'WISE',
            'currency' => 'USD', 'country' => 'US', 'account_reference' => 'WISE-1234',
        ], $publisherAdmin);
        app(PublisherPaymentProfileService::class)->review($profile, PublisherPaymentProfileStatus::Verified, $finance);
        $statement = $this->statement($publisher, 'HM-PAYOUT-STATEMENT', 20000, 10000, PublisherInvoiceStatus::Accepted, 'publisher-invoices/own.pdf');

        $payment = app(PublisherPaymentService::class)->create($statement, 10000, [
            'payment_method' => 'WISE', 'scheduled_on' => now()->addDay()->toDateString(),
        ], $finance);
        $this->actingAs($publisherAdmin)->get(route('publisher.finance.payouts.index'))
            ->assertOk()->assertSee('PENDING')->assertSee('USD 0.00')->assertSee('USD 100.00');

        app(PublisherPaymentService::class)->approve($payment, $approver);
        app(PublisherPaymentService::class)->markPaid($payment->fresh(), 'SAFE-SETTLEMENT-REF', $finance, 4000);
        $page = $this->get(route('publisher.finance.payouts.index'));
        $page->assertOk()->assertSee('PARTIALLY_PAID')->assertSee('Partial settlement')
            ->assertSee('USD 40.00')->assertSee('USD 100.00')->assertSee('SAFE-SETTLEMENT-REF');
        $this->assertSame(16000, $statement->fresh()->balance_due_minor);
    }

    public function test_viewer_can_view_own_finance_but_cannot_change_profile_or_verify_it(): void
    {
        [$finance, $publisher, , $publisherViewer] = $this->context();
        $this->actingAs($publisherViewer)->get(route('publisher.finance.overview'))->assertOk();
        $this->put(route('publisher.finance.payment-method.update'), [
            'beneficiary_name' => 'Tamper', 'payment_method' => 'OTHER', 'currency' => 'USD', 'country' => 'US',
        ])->assertForbidden();
        $this->post(route('admin.publishers.payment-profile.review', $publisher), [
            'verification_status' => 'VERIFIED',
        ])->assertForbidden();

        $this->actingAs($finance)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('publisher.finance.overview'))->assertForbidden();
    }

    public function test_selected_period_is_publisher_safe_and_keeps_paid_statement_out_of_readiness(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(10));
        [$admin, $publisher, $user, , $site] = $this->context();
        $connection = $this->connection($admin->organization_id);
        $date = now()->subDay()->toImmutable();
        app(ReportImportService::class)->importRows($connection, [[
            'date' => $date->toDateString(), 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 1000, 'clicks' => 8, 'gross_revenue_minor' => 10000, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $admin, 'selected-period');
        $summary = app(\App\Services\Reporting\PublisherPerformanceService::class)->summary($publisher, $date->toDateString(), $date->toDateString());
        $this->assertSame(7000, $summary['earnings_minor']);
        $this->assertSame(7000, $summary['ecpm_minor']);
        $this->assertSame(1000, $summary['impressions']);
        $this->assertSame(0, $summary['estimated_minor']);
        $this->assertStringNotContainsString('gross_revenue_minor', json_encode($summary));
        $this->assertStringNotContainsString('horus_earnings_minor', json_encode($summary));
        $empty = app(\App\Services\Reporting\PublisherPerformanceService::class)->summary($publisher, $date->subDays(2)->toDateString(), $date->subDay()->toDateString());
        $this->assertFalse($empty['available']);

        $this->actingAs($user)->get(route('publisher.finance.overview', ['from' => $date->toDateString(), 'to' => $date->toDateString()]))
            ->assertOk()->assertSee('Your earnings at a glance')->assertSee('USD 70.00')
            ->assertSee('Paid to date')->assertSee('data-theme-toggle', false);
        $this->get(route('publisher.finance.overview', ['from' => 'bad-date']))->assertSessionHasErrors('from');
        $this->get(route('publisher.reporting.index', ['from' => '2026-09-20', 'to' => '2026-09-01']))->assertSessionHasErrors('to');
        $this->get(route('publisher.finance.overview', ['from' => '2020-01-01', 'to' => '2026-09-01']))->assertSessionHasErrors('to');

        $profile = app(PublisherPaymentProfileService::class)->save($publisher, [
            'beneficiary_name' => 'Publisher', 'payment_method' => 'WISE', 'currency' => 'USD',
            'country' => 'US', 'account_reference' => 'WISE-1234',
        ], $user);
        app(PublisherPaymentProfileService::class)->review($profile, PublisherPaymentProfileStatus::Verified, $admin);
        $statement = $this->statement($publisher, 'HM-ZERO-PAID', 0, 0, PublisherInvoiceStatus::Accepted);
        $statement->update(['status' => 'PAID']);
        $usd = app(PublisherFinanceService::class)->overview($publisher->fresh())['currencies']->firstWhere('currency', 'USD');
        $this->assertFalse($usd['readiness']['ready']);
        $this->assertSame('NO_BALANCE_DUE', $usd['readiness']['code']);
    }

    public function test_a_new_month_starts_at_zero_and_older_invoice_actions_remain_visible(): void
    {
        [$admin, $publisher, $user] = $this->context();
        $latest = $this->statement($publisher, 'HM-LATEST-MONTH', 4000, 10000, PublisherInvoiceStatus::NotRequired);
        $olderPeriod = FinancialPeriod::create([
            'period_key' => now()->subMonthsNoOverflow(2)->format('Y-m'), 'currency' => 'USD',
            'starts_on' => now()->subMonthsNoOverflow(2)->startOfMonth(),
            'ends_on' => now()->subMonthsNoOverflow(2)->endOfMonth(), 'status' => 'CLOSED',
        ]);
        $older = $latest->replicate();
        $older->fill([
            'financial_period_id' => $olderPeriod->id, 'statement_number' => 'HM-OLDER-LATE-IMPORT',
            'publisher_earnings_minor' => 12000,
            'balance_due_minor' => 12000, 'publisher_invoice_status' => 'REQUIRED', 'status' => 'PENDING_INVOICE',
        ])->save();
        // fillable excludes timestamps: explicitly emulate a backfilled historical statement.
        $older->forceFill(['created_at' => now()->addHour()])->save();
        $currentPeriod = FinancialPeriod::create([
            'period_key' => now()->format('Y-m'), 'currency' => 'USD',
            'starts_on' => now()->startOfMonth(), 'ends_on' => now()->endOfMonth(), 'status' => 'CLOSING',
        ]);
        $generated = app(\App\Services\Reporting\PublisherStatementService::class)->generate($currentPeriod, $publisher, $admin);
        $this->assertSame(0, (int) $generated->opening_balance_minor);
        $this->assertSame(0, (int) $generated->balance_due_minor);
        $this->assertSame(4000, (int) $latest->fresh()->balance_due_minor);
        $actions = collect(app(PublisherFinanceService::class)->overview($publisher)['actions']);
        $this->assertTrue($actions->contains(fn ($action) => ($action['href'] ?? '') === route('publisher.finance.statements.show', $older->id).'#publisher-invoice'));
        $this->actingAs($user)->get(route('publisher.finance.overview'))->assertOk()
            ->assertSee(route('publisher.finance.statements.show', $older->id).'#publisher-invoice', false);
    }

    private function context(): array
    {
        $this->seedIdentity();
        $this->seed([InventoryDeliverySeeder::class, ReportingSeeder::class]);
        $horus = $this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media');
        $finance = $this->makeUser($horus, RoleName::FinanceAdmin);
        $publisherOrg = $this->makeOrganization(OrganizationType::Publisher, 'Publisher');
        $publisherAdmin = $this->makeUser($publisherOrg, RoleName::PublisherAdmin);
        $publisherViewer = $this->makeUser($publisherOrg, RoleName::PublisherViewer);
        $publisher = $this->makePublisherFor($publisherAdmin, ['display_name' => 'Publisher']);
        $site = $this->makeSiteFor($publisher, $publisherAdmin, ['display_name' => 'Publisher Site']);
        PublisherContract::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id, 'publisher_id' => $publisher->id,
            'contract_reference' => 'FINANCE-EXPERIENCE', 'starts_at' => now()->subYear(),
            'auto_renews' => false, 'revenue_share_percent' => '70.00',
            'payment_threshold' => '100.00', 'currency' => 'USD', 'payment_terms' => 'NET_30',
            'status' => 'ACTIVE', 'created_by' => $finance->id,
        ]);

        return [$finance, $publisher, $publisherAdmin, $publisherViewer, $site];
    }

    private function connection(string $organizationId, string $currency = 'USD', string $connectionId = 'publisher-finance'): ReportSourceConnection
    {
        $source = ReportSource::query()->where('code', ReportSourceCode::HorusGam->value)->firstOrFail();

        return ReportSourceConnection::withoutGlobalScopes()->create([
            'organization_id' => $organizationId, 'report_source_id' => $source->id,
            'name' => 'Horus GAM '.$currency, 'connection_type' => 'TEST', 'connection_id' => $connectionId,
            'currency' => $currency, 'timezone' => 'UTC', 'status' => 'ACTIVE', 'is_enabled' => true,
        ]);
    }

    private function statement(
        $publisher,
        string $number,
        int $balance,
        int $threshold,
        PublisherInvoiceStatus $invoiceStatus,
        ?string $invoicePath = null,
        array $lineItems = [],
    ): PublisherStatement {
        $period = FinancialPeriod::query()->firstOrCreate([
            'organization_id' => null, 'period_key' => now()->subMonthNoOverflow()->format('Y-m'), 'currency' => 'USD',
        ], [
            'starts_on' => now()->subMonthNoOverflow()->startOfMonth(),
            'ends_on' => now()->subMonthNoOverflow()->endOfMonth(), 'status' => 'CLOSED',
        ]);

        return PublisherStatement::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id, 'publisher_id' => $publisher->id,
            'financial_period_id' => $period->id, 'statement_number' => $number,
            'status' => $balance >= $threshold ? 'PAYABLE' : 'BELOW_THRESHOLD', 'currency' => 'USD',
            'opening_balance_minor' => 0, 'deductions_minor' => 500,
            'publisher_earnings_minor' => $balance, 'paid_minor' => 0,
            'balance_due_minor' => $balance, 'carry_forward_minor' => 0,
            'payment_threshold_minor' => $threshold, 'line_items' => $lineItems,
            'snapshot' => [], 'snapshot_hash' => hash('sha256', $number), 'finalized_at' => now(),
            'publisher_invoice_status' => $invoiceStatus, 'publisher_invoice_path' => $invoicePath,
            'publisher_invoice_number' => $invoicePath ? 'INV-'.$number : null,
            'publisher_invoice_uploaded_at' => $invoicePath ? now() : null,
        ]);
    }
}
