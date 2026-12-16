<?php

namespace Tests\Feature;

use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\PaymentAllocationService;
use App\Services\Payments\PaymentReconciliationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LandlordPaymentHistoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function attempt(?User $landlord = null, string $status = 'pending', ?string $due = null, bool $allocate = false): PaymentTransaction
    {
        $landlord ??= User::factory()->landlord()->create();
        $profile = $landlord->landlordProfile()->firstOrCreate([]);
        $property = Property::factory()->create(['landlord_profile_id' => $profile->id, 'title' => 'Collection property '.fake()->unique()->numerify('####')]);
        $payer = User::factory()->tenant()->create();
        $tenantProfile = $payer->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $tenantProfile->id,
            'status' => 'approved', 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 2])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id, 'customer_id' => $payer->id,
            'landlord_id' => $landlord->id, 'status' => 'active', 'currency' => 'MYR', 'monthly_rent' => '360.50', 'start_date' => today()->subYear(),
            'occupied_slots' => 2, 'customer_accepted_at' => now(), 'activated_at' => now()])->save();
        $bill = RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '360.50', 'due_date' => $due ?? today()]);

        return PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => $status,
            'provider_bill_code' => 'synthetic'.$bill->id, 'initiated_at' => '2026-11-26 01:00:00',
            'allocation_snapshot' => $allocate ? app(PaymentAllocationService::class)->snapshot($bill, 36050) : null]);
    }

    private function landlord(PaymentTransaction $attempt): User
    {
        return $attempt->rentalBill->rental->property->landlordProfile->user;
    }

    private function verify(PaymentTransaction $attempt): void
    {
        $this->assertSame('verified', app(PaymentReconciliationService::class)->apply($attempt, [[
            'provider_reference' => 'SYNTHETIC'.$attempt->id, 'provider_status' => '1', 'amount_minor' => $attempt->amount_minor,
            'reference_matches' => true, 'channel' => 'FPX B2C',
        ]], 'verified'));
    }

    public function test_guest_tenant_and_admin_cannot_access_landlord_finances(): void
    {
        $attempt = $this->attempt();
        foreach ([route('landlord.rent-collection.index'), route('landlord.rent-collection.show', $attempt)] as $url) {
            $this->get($url)->assertRedirect(route('login'));
            $this->actingAs(User::factory()->tenant()->create())->get($url)->assertForbidden();
            $this->actingAs(User::factory()->admin()->create())->get($url)->assertForbidden();
            auth()->forgetGuards();
        }
        Http::assertNothingSent();
    }

    public function test_landlord_records_filter_options_and_details_are_ownership_scoped(): void
    {
        $own = $this->attempt();
        $other = $this->attempt();
        $this->actingAs($this->landlord($own))->get(route('landlord.rent-collection.index'))->assertOk()
            ->assertSee($own->transaction_reference)->assertDontSee($other->transaction_reference)
            ->assertViewHas('tenants', fn ($tenants) => $tenants->pluck('id')->all() === [$own->payer_id])
            ->assertViewHas('properties', fn ($properties) => $properties->pluck('id')->all() === [$own->rentalBill->rental->property->id]);
        $this->get(route('landlord.rent-collection.show', $own))->assertOk()->assertSee('Back to Rent Collection');
        $this->get(route('landlord.rent-collection.show', $other))->assertNotFound();
        $this->get(route('landlord.rent-collection.show', 999999))->assertNotFound();
        $this->get(route('landlord.rent-collection.index', ['tab' => 'bills']))->assertOk()
            ->assertViewHas('schedules', fn ($page) => $page->total() === 1);
        Http::assertNothingSent();
    }

    public function test_verified_totals_exclude_failed_pending_and_uncredited_duplicate_attempts(): void
    {
        $this->freezeTime();
        $paid = $this->attempt();
        $landlord = $this->landlord($paid);
        $this->verify($paid);
        $this->attempt($landlord);
        $this->attempt($landlord, 'failed');
        PaymentTransaction::factory()->create(['rental_bill_id' => $paid->rental_bill_id, 'status' => 'successful', 'paid_at' => now()]);
        $other = $this->attempt();
        $this->verify($other);
        $this->actingAs($landlord)->get(route('landlord.rent-collection.index', ['status' => 'failed']))->assertOk()
            ->assertViewHas('summary', fn ($summary) => $summary['verified'] === '360.50' && $summary['count'] === 1)
            ->assertSee('lifetime totals');
        $this->get(route('landlord.rent-collection.show', $paid))->assertOk()->assertSee('Verified successful')->assertSee('Sandbox');
    }

    public function test_current_outstanding_excludes_future_and_paid_bills_and_counts_overdue(): void
    {
        $this->travelTo(now('Asia/Kuala_Lumpur')->setDate(2026, 11, 26)->setTime(12, 0));
        $due = $this->attempt();
        $landlord = $this->landlord($due);
        $this->attempt($landlord, 'pending', '2026-11-25');
        $this->attempt($landlord, 'failed', '2026-12-26');
        $paid = $this->attempt($landlord, 'pending', '2026-11-25');
        $this->verify($paid);
        $this->actingAs($landlord)->get(route('landlord.rent-collection.index', ['tab' => 'bills']))->assertOk()
            ->assertViewHas('summary', fn ($summary) => $summary['outstanding'] === '721.00' && $summary['overdue'] === 1)
            ->assertSee('Upcoming')->assertSee('Paid')->assertDontSee('Pay Now');
    }

    public function test_stored_allocation_is_displayed_without_claiming_bank_settlement(): void
    {
        config(['payment.platform_fee.enabled' => true, 'payment.platform_fee.rate_percent' => '5.00',
            'payment.platform_fee.mode' => 'percentage_of_rent', 'payment.platform_fee.manual_settlement_allowed' => true, 'payment.split_enabled' => false]);
        $attempt = $this->attempt(allocate: true);
        $this->verify($attempt->fresh());
        $this->actingAs($this->landlord($attempt))->get(route('landlord.rent-collection.show', $attempt))->assertOk()
            ->assertSee('Recognized platform commission')->assertSee('18.03')->assertSee('342.47')
            ->assertSee('Settlement not verified')->assertSee('not a completed bank payout');
        Http::assertNothingSent();
    }

    public function test_filters_pagination_and_date_range_are_scoped(): void
    {
        $attempt = $this->attempt(status: 'failed');
        $other = $this->attempt();
        PaymentTransaction::factory()->count(15)->create(['rental_bill_id' => $attempt->rental_bill_id, 'status' => 'failed', 'initiated_at' => $attempt->initiated_at]);
        $this->actingAs($this->landlord($attempt))->get(route('landlord.rent-collection.index', ['status' => 'failed']))->assertOk()
            ->assertViewHas('transactions', fn ($page) => $page->total() === 16 && $page->count() === 15)
            ->assertSee('page=2', false)->assertSee('status=failed', false);
        $this->get(route('landlord.rent-collection.index', ['reference' => $attempt->transaction_reference, 'from' => '2026-11-26', 'to' => '2026-11-26']))
            ->assertOk()->assertViewHas('transactions', fn ($page) => $page->total() === 1);
        $this->get(route('landlord.rent-collection.index', ['tenant' => $other->payer_id]))->assertOk()
            ->assertViewHas('transactions', fn ($page) => $page->total() === 0);
        $this->get(route('landlord.rent-collection.index', ['property' => $other->rentalBill->rental->property->id]))->assertOk()
            ->assertViewHas('transactions', fn ($page) => $page->total() === 0);
        $this->get(route('landlord.rent-collection.index', ['tenant' => $attempt->payer_id, 'property' => $attempt->rentalBill->rental->property->id]))
            ->assertOk()->assertViewHas('transactions', fn ($page) => $page->total() === 16);
        $this->get(route('landlord.rent-collection.index', ['tab' => 'bills', 'tenant' => $other->payer_id]))
            ->assertOk()->assertViewHas('schedules', fn ($page) => $page->total() === 0);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->actingAs(User::factory()->landlord()->create())->getJson(route('landlord.rent-collection.index', [
            'status' => 'fake', 'property' => -1, 'tenant' => -1, 'from' => '2026-12-01', 'to' => '2026-11-01', 'reference' => '<script>', 'tab' => 'other',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['status', 'property', 'tenant', 'to', 'reference', 'tab']);
    }

    public function test_empty_history_and_bills_render_without_manufactured_records(): void
    {
        $this->actingAs(User::factory()->landlord()->create())->get(route('landlord.rent-collection.index'))->assertOk()
            ->assertSee('No rental payment records yet')->assertViewHas('summary', fn ($summary) => $summary['verified'] === '0.00' && $summary['outstanding'] === '0.00');
        $this->get(route('landlord.rent-collection.index', ['tab' => 'bills']))->assertOk()->assertSee('No rental bills match this selection');
        $this->assertDatabaseCount('payment_transactions', 0);
        Http::assertNothingSent();
    }

    public function test_history_and_details_do_not_write_financial_records_or_expose_gateway_data(): void
    {
        Http::fake(['https://dev.toyyibpay.com/*' => Http::response([], 500)]);
        $attempt = $this->attempt();
        $this->verify($attempt);
        $before = [];
        foreach (['payment_transactions', 'payments', 'provider_payments', 'rentals', 'rental_payment_schedules', 'users', 'properties'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $this->actingAs($this->landlord($attempt))->get(route('landlord.rent-collection.index'))->assertOk();
        $this->get(route('landlord.rent-collection.index', ['tab' => 'bills']))->assertOk();
        $this->get(route('landlord.rent-collection.show', $attempt))->assertOk()->assertDontSee($attempt->provider_bill_code)
            ->assertDontSee('SYNTHETIC'.$attempt->id)->assertDontSee('allocation_snapshot')->assertDontSee($attempt->payer->email);
        foreach ($before as $table => $records) {
            $this->assertSame($records, DB::table($table)->orderBy('id')->get()->toJson());
        }
        Http::assertNothingSent();
    }

    public function test_dashboard_and_sidebar_open_the_same_rent_collection_destination(): void
    {
        $landlord = User::factory()->landlord()->create();
        $this->actingAs($landlord)->get(route('landlord.dashboard'))->assertOk()->assertSee(route('landlord.rent-collection.index'));
        $this->get(route('landlord.rent-collection.index'))->assertOk()
            ->assertSee('class="landlord-menu-link is-active" href="'.route('landlord.rent-collection.index').'"', false);
    }
}
