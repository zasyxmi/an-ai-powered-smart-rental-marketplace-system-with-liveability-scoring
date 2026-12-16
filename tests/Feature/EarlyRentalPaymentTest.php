<?php

namespace Tests\Feature;

use App\Jobs\SendRentalPaymentReminder;
use App\Models\PaymentReminderDelivery;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\PaymentReminderService;
use App\Services\RentalBillSummaryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EarlyRentalPaymentTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-26T10:00:00+08:00'));
        config(['app.url' => 'http://127.0.0.1:8000', 'payment.enabled' => true, 'payment.provider' => 'toyyibpay', 'payment.mode' => 'sandbox',
            'payment.currency' => 'myr', 'payment.auto_deduction_enabled' => false, 'payment.split_enabled' => false,
            'payment.platform_fee' => ['enabled' => true, 'mode' => 'percentage_of_rent', 'rate_percent' => '5.00', 'manual_settlement_allowed' => true],
            'payment.toyyibpay' => ['base_url' => 'https://dev.toyyibpay.com', 'secret_key' => 'synthetic-early-key', 'category_code' => 'synthetic-category',
                'timeout' => 30, 'connect_timeout' => 10, 'callback_url' => null, 'split_contract' => null, 'split_recipients' => []]]);
    }

    private function bill(string $due = '2026-11-29', string $start = '2026-01-01'): RentalPaymentSchedule
    {
        $tenant = User::factory()->create(['phone' => '0123456789']);
        $property = Property::factory()->create(['pricing_type' => 'per_pax', 'monthly_rent' => '230.00', 'total_slots' => 4]);
        $profile = $tenant->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved',
            'move_in_date' => '2026-01-01', 'duration_months' => 12, 'requested_slots' => 2])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id, 'landlord_id' => $property->landlordProfile->user_id,
            'customer_id' => $tenant->id, 'status' => 'active', 'customer_accepted_at' => now(), 'activated_at' => now(),
            'currency' => 'MYR', 'monthly_rent' => '460.00', 'start_date' => $start, 'occupied_slots' => 2])->save();

        return RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '460.00', 'due_date' => $due, 'status' => 'scheduled'])->fresh();
    }

    private function checkout(RentalPaymentSchedule $bill): string
    {
        return route('tenant.bills.checkout', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]);
    }

    private function page(RentalPaymentSchedule $bill): string
    {
        return route('tenant.bills.show', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]);
    }

    #[DataProvider('deadlines')]
    public function test_existing_bill_checkout_is_independent_of_deadline(string $due, string $label): void
    {
        $bill = $this->bill($due);
        $before = $bill->getAttributes();
        $rentalBefore = $bill->rental->getAttributes();
        $propertyBefore = $bill->rental->property->fresh()->getAttributes();
        $this->assertTrue(RentalPaymentSchedule::payable()->whereKey($bill->id)->exists());
        $this->actingAs($bill->rental->customer)->get($this->page($bill))->assertOk()->assertSee($label)->assertSee('Pay Now');
        Http::assertNothingSent();
        Http::fake(['*/createBill' => Http::response([['BillCode' => 'syntheticEarly01']])]);
        $this->post($this->checkout($bill), ['confirmed' => '1', 'amount_minor' => 1])->assertRedirect('https://dev.toyyibpay.com/syntheticEarly01');
        $attempt = PaymentTransaction::firstOrFail();
        $snapshot = $attempt->allocation_snapshot;
        $this->assertSame(46000, $attempt->amount_minor);
        $this->assertNotNull($snapshot);
        config(['payment.platform_fee.rate_percent' => '9.00']);
        $this->get($this->page($bill))->assertOk()->assertSee('Continue Payment')->assertSee('Verify Payment');
        $this->post($this->checkout($bill), ['confirmed' => '1'])->assertRedirect('https://dev.toyyibpay.com/syntheticEarly01');
        $this->assertSame($snapshot, $attempt->fresh()->allocation_snapshot);
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertSame($rentalBefore, $bill->rental->fresh()->getAttributes());
        $this->assertSame($propertyBefore, $bill->rental->property->fresh()->getAttributes());
        $this->assertDatabaseCount('rental_payment_schedules', 1);
        $this->assertDatabaseCount('payment_transactions', 1);
        $this->assertDatabaseCount('payments', 0);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['billAmount'] === 46000);
    }

    public static function deadlines(): array
    {
        return [['2026-11-29', 'Scheduled / upcoming'], ['2026-11-26', 'Currently due / unpaid'], ['2026-11-25', 'Overdue (display only)']];
    }

    public function test_accepted_future_start_obligation_can_be_paid_without_becoming_current_debt(): void
    {
        $bill = $this->bill('2027-01-01', '2027-01-01');
        $summary = app(RentalBillSummaryService::class)->summarize($bill->rental->fresh());
        $this->assertSame('0.00', $summary['outstanding']);
        $this->assertSame('460.00', $summary['upcoming']);
        $this->assertTrue($summary['bills'][$bill->id]['checkout_eligible']);
        Http::fake(['*/createBill' => Http::response([['BillCode' => 'syntheticFuture01']])]);
        $this->actingAs($bill->rental->customer)->post($this->checkout($bill), ['confirmed' => '1'])->assertRedirect('https://dev.toyyibpay.com/syntheticFuture01');
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidStatuses')]
    public function test_upcoming_paid_cancelled_and_voided_bills_remain_blocked(string $status): void
    {
        $bill = $this->bill();
        $bill->forceFill(['status' => $status])->save();
        $this->assertFalse(RentalPaymentSchedule::payable()->whereKey($bill->id)->exists());
        $this->actingAs($bill->rental->customer)->get($this->page($bill))->assertOk()->assertDontSee('Pay Now');
        $this->post($this->checkout($bill), ['confirmed' => '1'])->assertSessionHas('error');
        $this->assertDatabaseCount('payment_transactions', 0);
        Http::assertNothingSent();
    }

    public static function invalidStatuses(): array
    {
        return [['paid'], ['cancelled'], ['voided']];
    }

    public function test_missing_or_other_tenants_future_bill_cannot_be_paid(): void
    {
        $bill = $this->bill();
        $this->actingAs(User::factory()->create())->post($this->checkout($bill), ['confirmed' => '1'])->assertNotFound();
        $this->actingAs($bill->rental->customer)->post(route('tenant.bills.checkout', ['tenancy' => $bill->rental_id, 'bill' => 999999]), ['confirmed' => '1'])->assertNotFound();
        $this->assertDatabaseCount('rental_payment_schedules', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
        Http::assertNothingSent();
    }

    public function test_uncertain_future_payment_cannot_create_a_duplicate_external_bill(): void
    {
        $bill = $this->bill();
        Http::fake(['*/createBill' => Http::response('ambiguous synthetic response')]);
        $this->actingAs($bill->rental->customer)->post($this->checkout($bill), ['confirmed' => '1'])->assertSessionHas('error');
        $this->get($this->page($bill))->assertOk()->assertSee('awaiting verification')->assertDontSee('Pay Now');
        $this->post($this->checkout($bill), ['confirmed' => '1'])->assertSessionHas('error');
        $this->assertSame('verification_required', PaymentTransaction::firstOrFail()->status);
        $this->assertDatabaseCount('payment_transactions', 1);
        Http::assertSentCount(1);
    }

    public function test_verified_early_payment_suppresses_queued_email_and_later_reminders(): void
    {
        $bill = $this->bill();
        $before = $bill->getAttributes();
        config(['payment_reminders.enabled' => true, 'payment_reminders.in_app_enabled' => true, 'payment_reminders.email_enabled' => true,
            'gmail.enabled' => true, 'gmail.sender_email' => 'sender@example.test', 'gmail.client_id' => 'synthetic-client',
            'gmail.client_secret' => 'synthetic-secret', 'gmail.refresh_token' => 'synthetic-refresh', 'queue.connections.database.connection' => null]);
        $reminders = app(PaymentReminderService::class);
        $reminders->dispatch(false, $bill->id);
        $delivery = PaymentReminderDelivery::where('channel', 'gmail')->firstOrFail();
        $this->assertDatabaseCount('notifications', 1);
        Http::fake(['*/createBill' => Http::response([['BillCode' => 'syntheticEarly01']]),
            '*/getBillTransactions' => function () {
                $attempt = PaymentTransaction::firstOrFail();

                return Http::response([['billpaymentStatus' => '1', 'billpaymentAmount' => '460.00', 'billpaymentInvoiceNo' => 'syntheticEarlyInvoice',
                    'billpaymentChannel' => 'FPX B2C', 'billExternalReferenceNo' => $attempt->transaction_reference]]);
            }]);
        $this->actingAs($bill->rental->customer)->post($this->checkout($bill), ['confirmed' => '1'])->assertRedirect();
        $attempt = PaymentTransaction::firstOrFail();
        $allocation = $attempt->allocation_snapshot;
        $this->post(route('tenant.payments.verify', $attempt->id))->assertRedirect();
        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertSame('successful', $attempt->fresh()->status);
        $this->assertSame($allocation, $attempt->fresh()->allocation_snapshot);
        foreach (['due_date', 'amount_due', 'period_start', 'period_end', 'rental_id'] as $field) {
            $this->assertSame($before[$field], $bill->fresh()->getAttributes()[$field]);
        }
        $this->get($this->page($bill))->assertOk()->assertSee('Verified paid')->assertDontSee('Pay Now')->assertDontSee('This bill is upcoming');
        $this->post($this->checkout($bill), ['confirmed' => '1'])->assertSessionHas('error');
        (new SendRentalPaymentReminder($delivery->id))->handle($reminders);
        $this->assertSame('suppressed', $delivery->fresh()->status);
        foreach (['2026-11-26', '2026-11-29', '2026-11-30'] as $date) {
            $this->travelTo(CarbonImmutable::parse($date.'T10:00:00+08:00'));
            $reminders->dispatch(false, $bill->id);
        }
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('payment_reminder_deliveries', 2);
        $this->assertDatabaseCount('payment_transactions', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('rental_payment_schedules', 1);
        Http::assertSentCount(2);
        Mail::assertNothingOutgoing();
    }
}
