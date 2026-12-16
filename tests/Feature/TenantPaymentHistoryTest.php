<?php

namespace Tests\Feature;

use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\PaymentReconciliationService;
use App\Services\Payments\RentalReceiptService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TenantPaymentHistoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function attempt(?User $payer = null, string $status = 'pending'): PaymentTransaction
    {
        $payer ??= User::factory()->tenant()->create();
        $property = Property::factory()->create(['title' => 'History property '.fake()->unique()->numerify('####')]);
        $profile = $payer->tenantProfile()->firstOrCreate([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id,
            'status' => 'approved', 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 2])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id, 'customer_id' => $payer->id,
            'status' => 'active', 'currency' => 'MYR', 'monthly_rent' => '360.50', 'start_date' => '2026-11-01',
            'occupied_slots' => 2, 'customer_accepted_at' => now(), 'activated_at' => now()])->save();
        $bill = RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '360.50']);

        return PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => $status,
            'provider_bill_code' => 'synthetic'.$bill->id, 'initiated_at' => '2026-11-26 01:00:00']);
    }

    private function verify(PaymentTransaction $attempt): void
    {
        $this->assertSame('verified', app(PaymentReconciliationService::class)->apply($attempt, [[
            'provider_reference' => 'SYNTHETIC'.$attempt->id, 'provider_status' => '1', 'amount_minor' => $attempt->amount_minor,
            'reference_matches' => true, 'channel' => 'FPX B2C',
        ]], 'verified'));
    }

    public function test_verified_payment_details_offer_the_authorized_receipt_download(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->actingAs($attempt->payer)->get(route('tenant.payment-history.show', $attempt))->assertOk()
            ->assertSee('Download PDF Receipt')->assertSee(route('tenant.payments.receipt', $attempt), false);
        Http::assertNothingSent();
    }

    public function test_pending_or_inconsistent_payments_do_not_offer_a_receipt_button(): void
    {
        $attempt = $this->attempt();
        $this->actingAs($attempt->payer)->get(route('tenant.payment-history.show', $attempt))->assertOk()->assertDontSee('Download PDF Receipt');
        $this->verify($attempt);
        DB::table('provider_payments')->where('payment_transaction_id', $attempt->id)->update(['review_reason' => 'duplicate_payment_review']);
        $this->get(route('tenant.payment-history.show', $attempt))->assertOk()->assertDontSee('Download PDF Receipt')
            ->assertSee('A PDF receipt is unavailable');
        Http::assertNothingSent();
    }

    public function test_guest_and_other_roles_cannot_access_history_or_details(): void
    {
        $attempt = $this->attempt();
        foreach (['tenant.payment-history.index', 'tenant.payment-history.show'] as $route) {
            $url = route($route, $route === 'tenant.payment-history.show' ? $attempt->id : []);
            $this->get($url)->assertRedirect(route('login'));
            $this->actingAs(User::factory()->landlord()->create())->get($url)->assertForbidden();
            $this->actingAs(User::factory()->admin()->create())->get($url)->assertForbidden();
            auth()->forgetGuards();
        }
        Http::assertNothingSent();
    }

    public function test_tenant_sees_only_owned_records_and_cannot_open_other_payment(): void
    {
        $own = $this->attempt();
        $other = $this->attempt();
        $this->actingAs($own->payer)->get(route('tenant.payment-history.index'))->assertOk()
            ->assertSee($own->transaction_reference)->assertDontSee($other->transaction_reference);
        $this->get(route('tenant.payment-history.show', $other))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_lifetime_summary_requires_credited_evidence_and_excludes_duplicate_attempts(): void
    {
        $this->freezeTime();
        $paid = $this->attempt();
        $this->verify($paid);
        $pending = $this->attempt($paid->payer);
        $this->attempt($paid->payer, 'failed');
        PaymentTransaction::factory()->create(['rental_bill_id' => $paid->rental_bill_id, 'status' => 'successful', 'verified_at' => now(), 'paid_at' => now()]);
        $this->actingAs($paid->payer)->get(route('tenant.payment-history.index', ['status' => 'failed']))->assertOk()
            ->assertViewHas('summary', ['verified' => '360.50', 'count' => 1, 'awaiting' => 2]);
        $this->get(route('tenant.payment-history.show', $paid))->assertOk()->assertSee('Verified successful')
            ->assertSee('360.50')->assertSee('Remaining balance')->assertSee('0.00')->assertSee('Sandbox');
        $this->get(route('tenant.payment-history.show', $pending))->assertOk()->assertSee('Not confirmed');
        Http::assertNothingSent();
    }

    public function test_mismatched_provider_evidence_is_never_counted_as_verified(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        DB::table('provider_payments')->where('payment_transaction_id', $attempt->id)->update(['reference_matches' => false]);
        $this->actingAs($attempt->payer)->get(route('tenant.payment-history.index'))->assertOk()
            ->assertViewHas('summary', ['verified' => '0.00', 'count' => 0, 'awaiting' => 1])
            ->assertSee('credit requires review');
    }

    public static function statuses(): array
    {
        return [['initiated', 'Initiated'], ['pending', 'Pending'], ['verification_required', 'Awaiting verification'],
            ['successful', 'Successful attempt - credit requires review'], ['failed', 'Failed'], ['cancelled', 'Cancelled']];
    }

    #[DataProvider('statuses')]
    public function test_stored_statuses_have_honest_labels(string $status, string $label): void
    {
        $attempt = $this->attempt(status: $status);
        $this->actingAs($attempt->payer)->get(route('tenant.payment-history.show', $attempt))->assertOk()
            ->assertSee($label)->assertSee('Sandbox')->assertDontSee('Verified successful');
    }

    public function test_filters_and_pagination_are_scoped_and_preserved(): void
    {
        $attempt = $this->attempt(status: 'failed');
        $other = $this->attempt(status: 'failed');
        PaymentTransaction::factory()->count(15)->create(['rental_bill_id' => $attempt->rental_bill_id, 'status' => 'failed', 'initiated_at' => $attempt->initiated_at]);
        $this->actingAs($attempt->payer)->get(route('tenant.payment-history.index', ['status' => 'failed']))->assertOk()
            ->assertViewHas('transactions', fn ($page) => $page->total() === 16 && $page->count() === 15)
            ->assertSee('page=2', false)->assertSee('status=failed', false)->assertDontSee($other->transaction_reference);
        $this->get(route('tenant.payment-history.index', ['reference' => $attempt->transaction_reference, 'from' => '2026-11-26', 'to' => '2026-11-26']))
            ->assertOk()->assertViewHas('transactions', fn ($page) => $page->total() === 1);
        $this->get(route('tenant.payment-history.index', ['property' => $other->rentalBill->rental->rentalApplication->property_id]))
            ->assertOk()->assertViewHas('transactions', fn ($page) => $page->total() === 0)->assertDontSee($other->transaction_reference);
        $this->get(route('tenant.payment-history.index', ['property' => $attempt->rentalBill->rental->rentalApplication->property_id]))
            ->assertOk()->assertViewHas('transactions', fn ($page) => $page->total() === 16);
        $this->get(route('tenant.payment-history.index', ['from' => '2027-01-01']))->assertOk()->assertViewHas('transactions', fn ($page) => $page->total() === 0);
        $this->get(route('tenant.payment-history.index', ['to' => '2026-11-26', 'page' => 2]))->assertOk()
            ->assertViewHas('transactions', fn ($page) => $page->count() === 1);
    }

    public function test_payer_id_alone_cannot_grant_access_to_another_primary_tenants_bill(): void
    {
        $attempt = $this->attempt();
        $other = User::factory()->tenant()->create();
        $mismatched = PaymentTransaction::factory()->create(['rental_bill_id' => $attempt->rental_bill_id, 'payer_id' => $other->id, 'status' => 'failed']);
        $this->actingAs($other)->get(route('tenant.payment-history.index'))->assertOk()->assertDontSee($mismatched->transaction_reference);
        $this->get(route('tenant.payment-history.show', $mismatched))->assertNotFound();
    }

    public function test_property_text_is_escaped_and_unknown_transactions_are_not_found(): void
    {
        $attempt = $this->attempt();
        $attempt->rentalBill->rental->property->update(['title' => '<script>alert(1)</script>']);
        $this->actingAs($attempt->payer)->get(route('tenant.payment-history.index'))->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->get(route('tenant.payment-history.show', 999999))->assertNotFound();
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->actingAs(User::factory()->tenant()->create())->getJson(route('tenant.payment-history.index', [
            'status' => 'fake', 'property' => -1, 'from' => '2026-12-01', 'to' => '2026-11-01', 'reference' => '<script>', 'page' => 0,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['status', 'property', 'to', 'reference', 'page']);
    }

    public function test_date_filters_match_the_displayed_malaysia_calendar_day(): void
    {
        config(['app.timezone' => 'UTC']);
        $attempt = $this->attempt(status: 'failed');
        $nextDay = PaymentTransaction::factory()->create(['rental_bill_id' => $attempt->rental_bill_id,
            'status' => 'failed', 'initiated_at' => '2026-11-26 23:00:00']);
        $this->actingAs($attempt->payer)->get(route('tenant.payment-history.index', ['from' => '2026-11-27', 'to' => '2026-11-27']))
            ->assertOk()->assertSee($nextDay->transaction_reference)->assertDontSee($attempt->transaction_reference)
            ->assertViewHas('transactions', fn ($page) => $page->total() === 1);
    }

    public function test_empty_history_and_tenant_navigation_render(): void
    {
        $this->actingAs(User::factory()->tenant()->create())->get(route('tenant.payment-history.index'))->assertOk()
            ->assertSee('No payment records yet')->assertSee('Payment History')
            ->assertViewHas('summary', ['verified' => '0.00', 'count' => 0, 'awaiting' => 0]);
        Http::assertNothingSent();
    }

    public function test_reading_history_and_details_does_not_write_or_expose_private_gateway_data(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $before = [];
        foreach (['payment_transactions', 'payments', 'provider_payments', 'rentals', 'rental_payment_schedules'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $this->actingAs($attempt->payer)->get(route('tenant.payment-history.index'))->assertOk()->assertDontSee($attempt->provider_bill_code);
        $this->get(route('tenant.payment-history.show', $attempt))->assertOk()->assertDontSee($attempt->provider_bill_code)
            ->assertDontSee('SYNTHETIC'.$attempt->id)->assertDontSee('allocation_snapshot');
        foreach ($before as $table => $records) {
            $this->assertSame($records, DB::table($table)->orderBy('id')->get()->toJson());
        }
        Http::assertNothingSent();
    }
}
