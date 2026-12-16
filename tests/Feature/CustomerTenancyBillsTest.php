<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\MonthlyRentalScheduleService;
use App\Services\RentalPricingService;
use App\Services\TenancyAgreementService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CustomerTenancyBillsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Isolated in-memory testing database required.');
        }
        $this->travelTo(CarbonImmutable::parse('2026-11-19'));
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function tenancy(User $customer, string $status = 'active', string $type = 'per_pax'): Rental
    {
        $property = Property::factory()->create(['total_slots' => 4, 'pricing_type' => $type, 'monthly_rent' => '230.00']);
        $profile = $customer->tenantProfile ?? $customer->tenantProfile()->create([]);
        $customer->unsetRelation('tenantProfile');
        $quote = app(RentalPricingService::class)->calculate($type, '230.00', 2, 4);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'move_in_date' => '2026-12-01', 'duration_months' => 4, 'requested_slots' => 2, 'status' => 'approved', 'submitted_at' => now(), 'pricing_snapshot' => $quote])->save();
        $terms = app(MonthlyRentalScheduleService::class)->build(['start_date' => '2026-12-01', 'duration_months' => 4, 'monthly_rent' => $quote['monthly_rent'], 'payment_due_day' => 1, 'first_payment_due_date' => '2026-12-01']);
        $rows = $terms['schedule'];
        unset($terms['schedule']);
        $rental = new Rental;
        $rental->forceFill($terms + ['rental_application_id' => $application->id, 'property_id' => $property->id, 'landlord_id' => $property->landlordProfile->user_id, 'customer_id' => $customer->id, 'occupied_slots' => 2, 'status' => 'awaiting_acceptance', 'pricing_snapshot' => ['application_pricing' => $quote, 'final_monthly_rent' => $quote['monthly_rent'], 'negotiated' => false]])->save();
        foreach ($rows as $row) {
            $schedule = new RentalPaymentSchedule;
            $schedule->forceFill($row + ['rental_id' => $rental->id])->save();
        }
        app(TenancyAgreementService::class)->snapshot($rental);
        $rental->status = $status;
        if ($status === 'active') {
            $rental->customer_accepted_at = now();
            $rental->activated_at = now();
            $rental->accepted_agreement_version = $rental->agreement_version;
            $rental->accepted_agreement_hash = $rental->agreement_hash;
        }
        if ($status === 'declined') {
            $rental->declined_at = now();
            $application->reservation_released_at = now();
            $application->save();
            $rental->paymentSchedules()->update(['status' => 'cancelled']);
        }
        $rental->save();

        return $rental->fresh();
    }

    public function test_dashboard_scopes_records_totals_and_future_commitments_without_queries_per_tenancy(): void
    {
        $customer = User::factory()->create();
        $this->tenancy($customer);
        $this->tenancy($customer, 'active', 'fixed');
        $this->tenancy($customer, 'awaiting_acceptance');
        $this->tenancy($customer, 'declined');
        $other = $this->tenancy(User::factory()->create());
        $this->actingAs($customer);
        DB::enableQueryLog();
        $response = $this->get(route('tenant.tenancies.index'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $response->assertOk()->assertSee('My Tenancy and Rental Bills')->assertDontSee($other->agreement_reference);
        $this->assertSame(4, $response->viewData('tenancies')->total());
        $this->assertSame(2, (int) $response->viewData('counts')['active']);
        $this->assertSame(['monthly' => '690.00', 'future_monthly' => '690.00', 'confirmed' => '0.00', 'outstanding' => '0.00', 'upcoming' => '2760.00'], $response->viewData('summary'));
        $this->assertLessThan(20, count($queries));
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_per_pax_fixed_prices_and_accepted_snapshots_survive_listing_edits(): void
    {
        $customer = User::factory()->create();
        $perPax = $this->tenancy($customer);
        $fixed = $this->tenancy($customer, 'active', 'fixed');
        $oldTitle = $perPax->agreement_snapshot['property']['title'];
        $before = $perPax->getAttributes();
        $rows = $perPax->paymentSchedules->map->getAttributes()->all();
        $perPax->property->forceFill(['title' => 'Updated listing only', 'monthly_rent' => '999.00', 'pricing_type' => 'fixed', 'status' => 'full'])->save();
        $this->actingAs($customer);
        $response = $this->get(route('tenant.tenancies.show', $perPax));
        $response->assertOk()->assertSee($oldTitle)->assertDontSee('Updated listing only')->assertSee('460.00')->assertSee('1840.00')->assertSee('4 monthly bills')->assertSee('View Tenancy Agreement');
        $this->assertSame('1840.00', $response->viewData('summary')['contract']);
        $this->get(route('tenant.tenancies.show', $fixed))->assertOk()->assertSee('230.00')->assertSee('920.00')->assertDontSee('460.00');
        $this->get(route('agreements.show', $perPax))->assertOk()->assertSee($oldTitle);
        $perPax->property->forceFill(['status' => 'inactive'])->save();
        $this->get(route('tenant.tenancies.show', $perPax))->assertOk();
        $this->assertSame($before, $perPax->fresh()->getAttributes());
        $this->assertSame($rows, $perPax->fresh()->paymentSchedules->map->getAttributes()->all());
        $this->assertDatabaseCount('rental_payment_schedules', 8);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_kuala_lumpur_due_labels_outstanding_next_bill_and_read_only_statuses(): void
    {
        $customer = User::factory()->create();
        $rental = $this->tenancy($customer);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 16:30:00', 'UTC'));
        $response = $this->actingAs($customer)->get(route('tenant.tenancies.show', $rental));
        $response->assertOk()->assertSee('Overdue (display only)')->assertSee('Currently due / unpaid')->assertSee('Scheduled / upcoming');
        $summary = $response->viewData('summary');
        $this->assertSame('920.00', $summary['outstanding']);
        $this->assertSame('920.00', $summary['upcoming']);
        $this->assertSame('0.00', $summary['confirmed']);
        $this->assertSame('1840.00', $summary['remaining_contract']);
        $this->assertSame(2, $summary['scheduled_count']);
        $this->assertSame(1, $summary['next_due']['bill']->billing_sequence);
        $this->assertSame(3, $summary['next_upcoming']['bill']->billing_sequence);
        foreach ($summary['bills'] as $row) {
            config(['payment.enabled' => true]);
            $response = $this->get(route('tenant.bills.show', ['tenancy' => $rental->id, 'bill' => $row['bill']->id]))->assertOk();
            if ($response->viewData('paymentView')['can_pay']) {
                $response->assertSee('data-rental-checkout', false);
            } else {
                $response->assertDontSee('data-rental-checkout', false);
            }
        }
        $this->assertSame(['scheduled'], $rental->paymentSchedules()->pluck('status')->unique()->values()->all());
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_awaiting_and_declined_agreements_remain_non_payable_after_due_dates(): void
    {
        $customer = User::factory()->create();
        $awaiting = $this->tenancy($customer, 'awaiting_acceptance');
        $declined = $this->tenancy($customer, 'declined');
        $this->travelTo(CarbonImmutable::parse('2027-02-01'));
        $this->actingAs($customer);
        foreach ([$awaiting, $declined] as $rental) {
            $response = $this->get(route('tenant.tenancies.show', $rental));
            $response->assertOk()->assertSee('Non-payable');
            $this->assertSame('0.00', $response->viewData('summary')['outstanding']);
            $this->assertSame('0.00', $response->viewData('summary')['upcoming']);
            $this->assertNull($response->viewData('summary')['next_due']);
        }
    }

    public function test_status_filter_pagination_empty_state_and_navigation(): void
    {
        $customer = User::factory()->create();
        $this->actingAs($customer)->get(route('tenant.tenancies.index'))->assertOk()->assertSee('No tenancies match this selection');
        $first = $this->tenancy($customer, 'declined');
        for ($i = 0; $i < 12; $i++) {
            $this->tenancy($customer, 'awaiting_acceptance');
        }
        $response = $this->get(route('tenant.tenancies.index'));
        $response->assertOk();
        $this->assertSame(13, $response->viewData('tenancies')->total());
        $this->assertSame(12, $response->viewData('tenancies')->count());
        $this->assertSame($first->id, $this->get(route('tenant.tenancies.index', ['page' => 2]))->viewData('tenancies')->first()->id);
        $filtered = $this->get(route('tenant.tenancies.index', ['status' => 'declined']));
        $this->assertSame([$first->id], $filtered->viewData('tenancies')->modelKeys());
        $this->get(route('tenant.tenancies.index', ['status' => 'invalid']))->assertSessionHasErrors('status');
        $this->get(route('tenant.dashboard'))->assertOk()->assertSee(route('tenant.tenancies.index'));
    }

    public function test_authentication_roles_cross_customer_and_cross_bill_access_are_rejected(): void
    {
        $customer = User::factory()->create();
        $rental = $this->tenancy($customer);
        $other = $this->tenancy(User::factory()->create());
        $bill = $rental->paymentSchedules->first();
        $urls = [route('tenant.tenancies.index'), route('tenant.tenancies.show', $rental), route('tenant.bills.show', ['tenancy' => $rental->id, 'bill' => $bill->id])];
        foreach ($urls as $url) {
            $this->get($url)->assertRedirectToRoute('login');
        }
        $this->actingAs($rental->landlord);
        foreach ($urls as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->actingAs($customer)->get(route('tenant.tenancies.show', $other))->assertNotFound();
        $this->get(route('tenant.bills.show', ['tenancy' => $rental->id, 'bill' => $other->paymentSchedules->first()->id]))->assertNotFound();
        $this->get(route('agreements.show', $other))->assertNotFound();
        $this->patch($urls[1], ['status' => 'active', 'monthly_rent' => 1])->assertStatus(405);
        $this->post($urls[2], ['status' => 'paid'])->assertStatus(405);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_paid_schedule_flags_and_legacy_mock_payments_are_not_confirmed_money(): void
    {
        $customer = User::factory()->create();
        $rental = $this->tenancy($customer);
        $bill = $rental->paymentSchedules->first();
        $bill->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        DB::table('payments')->insert(['rental_id' => $rental->id, 'rental_amount' => '460.00', 'platform_fee' => '0.00', 'total_amount' => '460.00', 'payment_status' => 'paid', 'payment_gateway' => 'development_mock', 'gateway_transaction_id' => 'MOCK-1', 'paid_at' => now()]);
        $this->travelTo(CarbonImmutable::parse('2026-12-01'));
        $response = $this->actingAs($customer)->get(route('tenant.tenancies.show', $rental));
        $response->assertOk();
        $this->assertSame('0.00', $response->viewData('summary')['confirmed']);
        $this->assertSame(0, $response->viewData('summary')['completed_count']);
        $this->assertSame('460.00', $response->viewData('summary')['outstanding']);
        $this->assertSame(1, $response->viewData('summary')['ignored_payments']);
    }

    public function test_qualifying_monthly_transactions_are_matched_net_of_refunds(): void
    {
        $customer = User::factory()->create();
        $rental = $this->tenancy($customer);
        $bill = $rental->paymentSchedules->first();
        Schema::table('payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable();
            foreach (['payment_type', 'currency', 'status', 'gateway'] as $column) {
                $table->string($column)->nullable();
            }
            $table->decimal('amount', 10, 2)->nullable();
            $table->decimal('refunded_amount', 10, 2)->nullable();
            $table->date('billing_period_start')->nullable();
            $table->date('billing_period_end')->nullable();
            $table->text('gateway_response')->nullable();
        });
        DB::table('payments')->insert(['rental_id' => $rental->id, 'user_id' => $customer->id, 'payment_type' => 'monthly_rent', 'amount' => '460.00', 'refunded_amount' => '60.00', 'rental_amount' => '460.00', 'platform_fee' => '0.00', 'total_amount' => '460.00', 'status' => 'paid', 'currency' => 'MYR', 'gateway' => 'test_verified_gateway', 'gateway_transaction_id' => 'TEST-EVIDENCE-1', 'paid_at' => now(), 'billing_period_start' => $bill->period_start->toDateString(), 'billing_period_end' => $bill->period_end->toDateString()]);
        $this->travelTo(CarbonImmutable::parse('2026-12-01'));
        $response = $this->actingAs($customer)->get(route('tenant.tenancies.show', $rental));
        $response->assertOk();
        $this->assertSame('400.00', $response->viewData('summary')['confirmed']);
        $this->assertSame('60.00', $response->viewData('summary')['outstanding']);
        $this->assertSame('1440.00', $response->viewData('summary')['remaining_contract']);
        $this->assertSame('400.00', $this->get(route('tenant.tenancies.index'))->viewData('summary')['confirmed']);
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.tenancies.show', $rental))
            ->assertOk()->assertViewHas('summary', fn ($summary) => $summary['confirmed'] === '400.00'
                && $summary['verified_sandbox'] === '0.00' && $summary['outstanding'] === '60.00');
        $this->actingAs($customer);
        $this->assertDatabaseCount('payments', 1);
        DB::table('payments')->where('rental_id', $rental->id)->update(['refunded_amount' => '0.00']);
        $paid = $this->get(route('tenant.tenancies.show', $rental));
        $paid->assertOk()->assertSee('Verified paid');
        $this->assertSame('460.00', $paid->viewData('summary')['confirmed']);
        $this->assertSame(1, $paid->viewData('summary')['completed_count']);
        $this->assertNull($paid->viewData('summary')['next_due']);
        DB::table('payments')->where('rental_id', $rental->id)->update(['billing_period_start' => '2025-12-01']);
        $unmatched = $this->get(route('tenant.tenancies.show', $rental));
        $this->assertSame('0.00', $unmatched->viewData('summary')['confirmed']);
        $this->assertSame('460.00', $unmatched->viewData('summary')['unallocated']);
    }

    public function test_invalid_early_bill_is_not_presented_as_a_future_tenancy_debt(): void
    {
        $customer = User::factory()->create();
        $rental = $this->tenancy($customer);
        $rental->paymentSchedules->first()->forceFill(['due_date' => '2026-11-01'])->save();
        $response = $this->actingAs($customer)->get(route('tenant.tenancies.show', $rental));
        $response->assertOk()->assertSee('Non-payable');
        $this->assertSame('0.00', $response->viewData('summary')['outstanding']);
        $this->assertNull($response->viewData('summary')['next_due']);
    }

    public function test_customer_bill_access_is_scoped_to_the_selected_tenancy_even_for_same_owner(): void
    {
        $customer = User::factory()->create();
        $first = $this->tenancy($customer);
        $second = $this->tenancy($customer);
        $this->actingAs($customer)->get(route('tenant.bills.show', ['tenancy' => $first->id, 'bill' => $second->paymentSchedules->first()->id]))->assertNotFound();
        $this->get(route('tenant.bills.show', ['tenancy' => $second->id, 'bill' => $second->paymentSchedules->first()->id]))->assertOk();
    }

    public function test_altered_snapshot_is_refused_without_replacing_the_agreement(): void
    {
        $customer = User::factory()->create();
        $rental = $this->tenancy($customer);
        $snapshot = $rental->agreement_snapshot;
        $snapshot['terms']['monthly_rent'] = '1.00';
        DB::table('rentals')->where('id', $rental->id)->update(['agreement_snapshot' => json_encode($snapshot)]);
        $this->actingAs($customer)->get(route('tenant.tenancies.show', $rental))->assertStatus(409);
        $this->get(route('tenant.bills.show', ['tenancy' => $rental->id, 'bill' => $rental->paymentSchedules->first()->id]))->assertStatus(409);
        $this->assertSame($rental->agreement_hash, $rental->fresh()->agreement_hash);
    }
}
