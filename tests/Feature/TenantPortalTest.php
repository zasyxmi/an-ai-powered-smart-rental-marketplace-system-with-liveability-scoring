<?php

namespace Tests\Feature;

use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\PaymentVerificationService;
use App\Services\RentalApplicationNotificationService;
use App\Services\TenancyAgreementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TenantPortalTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake([]);
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-26T10:00:00+08:00'));
        config(['app.url' => 'http://127.0.0.1:8000', 'payment.enabled' => true, 'payment.provider' => 'toyyibpay', 'payment.mode' => 'sandbox',
            'payment.currency' => 'myr', 'payment.auto_deduction_enabled' => false, 'payment.split_enabled' => false,
            'payment.platform_fee' => ['enabled' => false, 'mode' => 'percentage_of_rent', 'rate_percent' => null, 'manual_settlement_allowed' => false],
            'payment.toyyibpay' => ['base_url' => 'https://dev.toyyibpay.com', 'secret_key' => 'synthetic-portal-key', 'category_code' => 'synthetic-category',
                'timeout' => 30, 'connect_timeout' => 10, 'callback_url' => null, 'split_contract' => null, 'split_recipients' => []]]);
    }

    private function bill(User $tenant, string $due = '2026-12-26', string $status = 'active'): RentalPaymentSchedule
    {
        $profile = $tenant->tenantProfile()->firstOrCreate();
        $property = Property::factory()->create(['title' => 'Agreed Green Home', 'total_slots' => 4, 'pricing_type' => 'per_pax', 'monthly_rent' => '240.00']);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved',
            'move_in_date' => '2026-01-01', 'duration_months' => 12, 'requested_slots' => 2])->save();
        $snapshot = ['property' => ['title' => 'Agreed Green Home', 'address' => 'Original address', 'city' => 'Shah Alam', 'state' => 'Selangor'],
            'terms' => ['monthly_rent' => '480.00', 'total_contractual_rent' => '5760.00']];
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id, 'landlord_id' => $property->landlordProfile->user_id,
            'customer_id' => $tenant->id, 'status' => $status, 'customer_accepted_at' => $status === 'active' ? now() : null,
            'activated_at' => $status === 'active' ? now() : null, 'currency' => 'MYR', 'monthly_rent' => '480.00',
            'agreement_snapshot' => $snapshot, 'agreement_hash' => app(TenancyAgreementService::class)->hash($snapshot),
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'occupied_slots' => 2])->save();

        return RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '480.00', 'due_date' => $due])->fresh();
    }

    #[DataProvider('dates')]
    public function test_dashboard_makes_existing_eligible_bill_easy_to_find_without_writes(string $due, string $label): void
    {
        $tenant = User::factory()->create(['name' => 'Aina Tenant', 'phone' => '0123456789']);
        $bill = $this->bill($tenant, $due);
        $before = $bill->getAttributes();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $response = $this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->assertSee('Welcome back, Aina.')
            ->assertSee('Next Rental Payment')->assertSee('RM 480.00')->assertSee($label)->assertSee('Pay Rent')
            ->assertSee(route('tenant.bills.show', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]));
        $this->assertTrue($response->viewData('portal')['payment']['can_pay']);
        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete|replace|create|alter)\b/i', $sql);
        }
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertDatabaseCount('rental_payment_schedules', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public static function dates(): array
    {
        return [['2026-12-26', 'Upcoming'], ['2026-11-29', 'Due Soon'], ['2026-11-26', 'Due Today'], ['2026-11-25', 'Overdue']];
    }

    #[DataProvider('attemptStates')]
    public function test_dashboard_preserves_processing_and_continue_payment_safeguards(string $status, ?string $code, bool $canPay): void
    {
        $tenant = User::factory()->create(['phone' => '0123456789']);
        $bill = $this->bill($tenant);
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => $status, 'provider_bill_code' => $code, 'provider_dispatched_at' => now()]);
        $response = $this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->assertSee('Payment Processing')->assertDontSee('>Pay Rent</a>', false);
        $this->assertSame($canPay, $response->viewData('portal')['payment']['can_pay']);
        $response->assertSee($canPay ? 'Continue Payment' : 'View Bill');
        Http::assertNothingSent();
        $this->assertDatabaseCount('payment_transactions', 1);
    }

    public static function attemptStates(): array
    {
        return [['verification_required', null, false], ['pending', 'syntheticPortalBill', true], ['successful', 'syntheticPortalBill', false], ['failed', 'syntheticPortalBill', false]];
    }

    public function test_verified_paid_bill_has_no_payment_action_even_before_its_deadline(): void
    {
        $tenant = User::factory()->create(['phone' => '0123456789']);
        $bill = $this->bill($tenant);
        $attempt = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'pending', 'provider_bill_code' => 'syntheticPortalBill']);
        Http::fake(['https://dev.toyyibpay.com/index.php/api/getBillTransactions' => Http::response([['billpaymentStatus' => '1', 'billpaymentAmount' => '480.00',
            'billpaymentInvoiceNo' => 'syntheticPortalInvoice', 'billpaymentChannel' => 'FPX B2C', 'billExternalReferenceNo' => $attempt->transaction_reference]])]);
        app(PaymentVerificationService::class)->verify($attempt->id, true);
        $this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->assertSee('No Outstanding Bill')->assertDontSee('>Pay Rent</a>', false);
        $this->get(route('tenant.tenancies.show', $bill->rental_id))->assertOk()->assertSee('Paid')->assertSee('View Bill Details')->assertDontSee('>Pay Now</a>', false);
        Http::assertSentCount(1);
    }

    public function test_multiple_rentals_remain_owned_and_snapshot_prices_survive_listing_changes(): void
    {
        $tenant = User::factory()->create(['phone' => '0123456789']);
        $first = $this->bill($tenant);
        $second = $this->bill($tenant, '2026-11-25');
        $foreign = $this->bill(User::factory()->create(['phone' => '0123456789']));
        $foreign->rental->property->update(['title' => 'PRIVATE OTHER PROPERTY']);
        $first->rental->property->update(['monthly_rent' => '999.00', 'title' => 'Changed listing title', 'status' => 'full']);
        DB::enableQueryLog();
        $response = $this->actingAs($tenant)->get(route('tenant.dashboard'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $response->assertOk()->assertSee('Agreed Green Home')->assertDontSee('999.00')->assertDontSee('PRIVATE OTHER PROPERTY');
        $this->assertSame(2, $response->viewData('portal')['active']);
        $this->assertSame($second->id, $response->viewData('portal')['payment']['row']['bill']->id);
        $this->assertLessThanOrEqual(20, count($queries));
        $this->get(route('tenant.tenancies.show', $foreign->rental_id))->assertNotFound();
        $this->get(route('tenant.bills.show', ['tenancy' => $foreign->rental_id, 'bill' => $foreign->id]))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_empty_dashboard_and_nonpayable_agreement_are_clear(): void
    {
        $tenant = User::factory()->create(['phone' => '0123456789']);
        $this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->assertSee('Your next home starts here')->assertSee('No Outstanding Bill')->assertSee('Browse Properties');
        $bill = $this->bill($tenant, '2026-12-26', 'awaiting_acceptance');
        $this->get(route('tenant.dashboard'))->assertOk()->assertSee('Review Agreement')->assertDontSee('>Pay Rent</a>', false);
        $this->get(route('tenant.tenancies.show', $bill->rental_id))->assertOk()->assertDontSee('>Pay Now</a>', false);
        Http::assertNothingSent();
    }

    public function test_incomplete_profile_or_disabled_gateway_never_shows_a_pay_action(): void
    {
        $tenant = User::factory()->create(['phone' => null]);
        $bill = $this->bill($tenant);
        $this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->assertDontSee('>Pay Rent</a>', false);
        $tenant->update(['phone' => '0123456789']);
        config(['payment.enabled' => false]);
        $this->get(route('tenant.dashboard'))->assertOk()->assertDontSee('>Pay Rent</a>', false);
        $this->get(route('tenant.bills.show', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]))->assertOk()->assertDontSee('data-rental-checkout', false);
        Http::assertNothingSent();
    }

    public function test_tenancy_payment_precedes_bills_and_secondary_breakdown_and_navigation_is_active(): void
    {
        $tenant = User::factory()->create(['phone' => '0123456789']);
        $bill = $this->bill($tenant);
        $response = $this->actingAs($tenant)->get(route('tenant.tenancies.show', $bill->rental_id))->assertOk()->assertSee('Tenant navigation')->assertSee('aria-current="page"', false);
        $html = $response->getContent();
        $this->assertLessThan(strpos($html, 'Monthly Rental Bills'), strpos($html, 'Next Rental Payment'));
        $this->assertLessThan(strpos($html, 'Rental Breakdown &amp; Additional Details'), strpos($html, 'Monthly Rental Bills'));
        $response->assertSee('tenant-bill')->assertSee('>Pay Now</a>', false);
        Http::assertNothingSent();
    }

    public function test_application_list_highlights_unread_decision_until_details_are_opened(): void
    {
        $tenant = User::factory()->create(['phone' => '0123456789']);
        $bill = $this->bill($tenant);
        $applicationId = $bill->rental->rental_application_id;
        app(RentalApplicationNotificationService::class)->send($applicationId, 'approved');
        $this->actingAs($tenant)->get(route('tenant.applications.index'))->assertOk()->assertSee('New decision')->assertSee('Approved');
        $this->get(route('tenant.applications.show', $applicationId))->assertOk();
        $this->get(route('tenant.applications.index'))->assertOk()->assertDontSee('New decision');
        Http::assertNothingSent();
    }
}
