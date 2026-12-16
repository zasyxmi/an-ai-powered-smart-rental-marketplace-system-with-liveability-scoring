<?php

namespace Tests\Feature;

use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RentalPaymentCheckoutTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['app.url' => 'http://127.0.0.1:8000', 'payment.enabled' => true, 'payment.provider' => 'toyyibpay', 'payment.mode' => 'sandbox', 'payment.currency' => 'myr',
            'payment.toyyibpay.base_url' => 'https://dev.toyyibpay.com', 'payment.toyyibpay.secret_key' => 'fake-checkout-key', 'payment.toyyibpay.category_code' => 'fake-category',
            'payment.toyyibpay.timeout' => 30, 'payment.toyyibpay.connect_timeout' => 10, 'payment.auto_deduction_enabled' => false, 'payment.split_enabled' => false, 'payment.toyyibpay.callback_url' => null]);
    }

    private function bill(string $pricing = 'per_pax', string $amount = '460.00'): RentalPaymentSchedule
    {
        $payer = User::factory()->create(['phone' => '+6012 345 6789']);
        $property = Property::factory()->create(['total_slots' => 4, 'pricing_type' => $pricing, 'monthly_rent' => '230.00']);
        $profile = $payer->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved', 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 2])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'customer_id' => $payer->id, 'status' => 'active', 'customer_accepted_at' => now(), 'activated_at' => now(), 'currency' => 'MYR', 'monthly_rent' => $amount, 'start_date' => today()->subDay(), 'occupied_slots' => 2])->save();

        return RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => $amount, 'status' => 'unpaid'])->fresh();
    }

    private function url(RentalPaymentSchedule $bill): string
    {
        return route('tenant.bills.checkout', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]);
    }

    public function test_authorized_checkout_commits_claim_uses_exact_fields_and_reuses_pending_bill(): void
    {
        $bill = $this->bill();
        $payer = $bill->rental->customer;
        $before = $bill->getAttributes();
        $level = DB::transactionLevel();
        Http::fake(function ($request, $options) use ($payer, $bill, $level) {
            $attempt = PaymentTransaction::firstOrFail();
            $this->assertNotNull($attempt->provider_dispatched_at);
            $this->assertSame('verification_required', $attempt->status);
            $this->assertSame($level, DB::transactionLevel());
            $this->assertSame('https://dev.toyyibpay.com/index.php/api/createBill', $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertTrue($request->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($options['verify']);
            $this->assertSame(46000, $request['billAmount']);
            $this->assertSame(1, $request['billPriceSetting']);
            $this->assertSame(1, $request['billPayorInfo']);
            $this->assertSame(0, $request['billSplitPayment']);
            $this->assertSame(0, $request['billPaymentChannel']);
            $this->assertSame($attempt->transaction_reference, $request['billExternalReferenceNo']);
            $this->assertSame('http://127.0.0.1:8000/tenant/payments/return', $request['billReturnUrl']);
            $this->assertSame($payer->email, $request['billEmail']);
            $this->assertSame('60123456789', $request['billPhone']);
            $this->assertMatchesRegularExpression('/\A[A-Za-z0-9 _]{1,30}\z/', $request['billName']);
            $this->assertMatchesRegularExpression('/\A[A-Za-z0-9 _]{1,100}\z/', $request['billDescription']);
            $this->assertStringContainsString($bill->period_start->format('M Y'), $request['billDescription']);
            $this->assertArrayNotHasKey('billCallbackUrl', $request->data());
            $this->assertArrayNotHasKey('billChargeToCustomer', $request->data());

            return Http::response([['BillCode' => 'syntheticbill01']]);
        });
        $this->actingAs($payer)->post($this->url($bill), ['confirmed' => '1', 'amount_minor' => 1, 'endpoint' => 'https://evil.test'])->assertRedirect('https://dev.toyyibpay.com/syntheticbill01');
        $attempt = PaymentTransaction::firstOrFail();
        $this->assertSame('pending', $attempt->status);
        $this->assertSame(46000, $attempt->amount_minor);
        $this->assertNull($attempt->paid_at);
        $this->assertNull($attempt->verified_at);
        $this->post($this->url($bill), ['confirmed' => '1'])->assertRedirect('https://dev.toyyibpay.com/syntheticbill01');
        Http::assertSentCount(1);
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertDatabaseCount('payment_transactions', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('rental_payment_schedules', 1);
    }

    #[DataProvider('uncertainResponses')]
    public function test_ambiguous_outcomes_keep_durable_claim_and_block_retries(mixed $body, int $status): void
    {
        $bill = $this->bill();
        Http::fake(['https://dev.toyyibpay.com/index.php/api/createBill' => Http::response($body, $status)]);
        $this->actingAs($bill->rental->customer)->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        $attempt = PaymentTransaction::firstOrFail();
        $this->assertSame('verification_required', $attempt->status);
        $this->assertNotNull($attempt->provider_dispatched_at);
        $this->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        Http::assertSentCount(1);
        $this->assertSame('unpaid', $bill->fresh()->status);
    }

    public static function uncertainResponses(): array
    {
        return [['not json', 200], [[], 200], [[['BillCode' => '../evil']], 200], [[['BillCode' => 'https://evil.test']], 200],
            [[['BillCode' => 'first'], ['BillCode' => 'second']], 200], [['status' => 'error', 'msg' => 'private-key'], 200], ['', 401], ['', 403], ['', 429], ['', 500], ['', 302]];
    }

    public function test_timeout_leaves_attempt_unresolved(): void
    {
        $bill = $this->bill();
        Http::fake(['https://dev.toyyibpay.com/index.php/api/createBill' => Http::failedConnection('cURL error 28 timed out fake-checkout-key')]);
        $this->actingAs($bill->rental->customer)->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        $this->assertSame('verification_required', PaymentTransaction::firstOrFail()->status);
        Http::assertSentCount(1);
    }

    public function test_return_status_is_untrusted_and_never_updates_financial_records(): void
    {
        $bill = $this->bill();
        Http::fake(['https://dev.toyyibpay.com/index.php/api/createBill' => Http::response([['BillCode' => 'syntheticbill01']])]);
        $this->actingAs($bill->rental->customer)->post($this->url($bill), ['confirmed' => '1']);
        $attempt = PaymentTransaction::firstOrFail();
        $return = route('tenant.payments.return', ['order_id' => $attempt->transaction_reference, 'billcode' => 'syntheticbill01', 'status_id' => 1]);
        $this->get($return)->assertOk()->assertSee('awaiting verification')->assertDontSee('fake-checkout-key');
        $this->get($return)->assertOk();
        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertSame('unpaid', $bill->fresh()->status);
        $this->get(route('tenant.payments.return'))->assertUnprocessable();
        $this->get(route('tenant.payments.return', ['order_id' => $attempt->transaction_reference, 'billcode' => 'wrong']))->assertNotFound();
        $this->actingAs(User::factory()->create())->get($return)->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_authentication_missing_profile_and_confirmation_prevent_requests(): void
    {
        $bill = $this->bill();
        $this->post($this->url($bill), ['confirmed' => '1'])->assertRedirect(route('login'));
        $payer = $bill->rental->customer;
        $this->actingAs($payer)->post($this->url($bill), [])->assertSessionHasErrors('confirmed');
        $payer->phone = null;
        $payer->save();
        $this->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        Http::assertNothingSent();
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_other_tenant_and_landlord_are_denied(): void
    {
        $bill = $this->bill();
        $this->actingAs(User::factory()->create())->post($this->url($bill), ['confirmed' => '1'])->assertNotFound();
        $this->actingAs(User::factory()->landlord()->create())->post($this->url($bill), ['confirmed' => '1'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_persistence_failure_after_provider_response_never_permits_a_second_dispatch(): void
    {
        $bill = $this->bill();
        Http::fake(['https://dev.toyyibpay.com/index.php/api/createBill' => Http::response([['BillCode' => 'syntheticbill01']])]);
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (str_starts_with($query, 'update') && str_contains($query, 'set "provider_bill_code"')) {
                throw new QueryException('sqlite', 'synthetic failure', [], new \PDOException('synthetic failure'));
            }
        });
        $this->actingAs($bill->rental->customer)->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        $attempt = PaymentTransaction::firstOrFail();
        $this->assertSame('verification_required', $attempt->status);
        $this->assertNull($attempt->provider_bill_code);
        $this->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        Http::assertSentCount(1);
    }

    public function test_terminal_status_with_external_bill_evidence_cannot_create_a_new_bill(): void
    {
        $bill = $this->bill();
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'failed', 'provider_bill_code' => 'olderbill']);
        $this->actingAs($bill->rental->customer)->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        Http::assertNothingSent();
        $this->assertDatabaseCount('payment_transactions', 1);
    }

    public function test_optional_callback_and_host_header_do_not_control_the_return_origin(): void
    {
        $bill = $this->bill();
        config(['payment.toyyibpay.callback_url' => 'https://callbacks.example.com/payments/toyyibpay/callback']);
        Http::fake(function ($request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://dev.toyyibpay.com/index.php/api/createBill', $request->url());
            $this->assertTrue($request->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));
            $this->assertSame('https://callbacks.example.com/payments/toyyibpay/callback', $request['billCallbackUrl']);
            $this->assertSame('http://127.0.0.1:8000/tenant/payments/return', $request['billReturnUrl']);

            return Http::response([['BillCode' => 'syntheticbill01']]);
        });
        $this->actingAs($bill->rental->customer)->withHeader('Host', 'evil.example')->post($this->url($bill), ['confirmed' => '1'])->assertRedirect('https://dev.toyyibpay.com/syntheticbill01');
        Http::assertSentCount(1);
    }

    public function test_disabled_payment_and_production_url_and_paid_bill_prevent_dispatch(): void
    {
        $bill = $this->bill();
        $this->actingAs($bill->rental->customer);
        config(['payment.enabled' => false]);
        $this->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        config(['payment.enabled' => true, 'payment.toyyibpay.base_url' => 'https://toyyibpay.com']);
        $this->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        config(['payment.toyyibpay.base_url' => 'https://dev.toyyibpay.com']);
        $bill->status = 'paid';
        $bill->save();
        $this->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        Http::assertNothingSent();
    }

    public function test_bill_page_and_confirmation_do_not_call_provider_and_pending_attempt_displays_continue(): void
    {
        $bill = $this->bill();
        $this->actingAs($bill->rental->customer)->get(route('tenant.bills.show', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]))
            ->assertOk()->assertSee('Pay Now')->assertSee('460.00')->assertDontSee('fake-checkout-key')->assertDontSee('fake-category');
        Http::assertNothingSent();
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'pending', 'provider_bill_code' => 'syntheticbill01']);
        $this->get(route('tenant.bills.show', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]))->assertOk()->assertSee('Continue Payment')->assertSee('do not pay again');
        Http::assertNothingSent();
    }

    public function test_checkout_rate_limit_prevents_further_provider_requests(): void
    {
        $bill = $this->bill();
        config(['payment.checkout_per_minute' => 1]);
        Http::fake(['https://dev.toyyibpay.com/index.php/api/createBill' => Http::response([['BillCode' => 'syntheticbill01']])]);
        $this->actingAs($bill->rental->customer)->post($this->url($bill), ['confirmed' => '1'])->assertRedirect();
        $this->post($this->url($bill), ['confirmed' => '1'])->assertTooManyRequests();
        Http::assertSentCount(1);
    }

    public function test_failed_browser_status_and_forged_references_never_verify_payment(): void
    {
        $bill = $this->bill();
        $attempt = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'pending', 'provider_bill_code' => 'syntheticbill01']);
        $this->actingAs($bill->rental->customer)->get(route('tenant.payments.return', ['order_id' => $attempt->transaction_reference, 'billcode' => 'syntheticbill01', 'status_id' => 3]))->assertOk()->assertSee('actual provider result has not been verified');
        $this->get(route('tenant.payments.return', ['order_id' => (string) Str::ulid(), 'billcode' => 'syntheticbill01', 'status_id' => 1]))->assertNotFound();
        $this->get(route('tenant.payments.return', ['order_id' => $attempt->transaction_reference, 'billcode' => 'syntheticbill01', 'status_id' => 99]))->assertUnprocessable();
        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertSame('unpaid', $bill->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_fixed_price_ignores_new_listing_price_and_full_property_status(): void
    {
        $bill = $this->bill('fixed', '230.00');
        $bill->rental->property->update(['monthly_rent' => '999.00', 'status' => 'full']);
        Http::fake(function ($request) {
            $this->assertSame(23000, $request['billAmount']);

            return Http::response([['BillCode' => 'fixedbill01']]);
        });
        $this->actingAs($bill->rental->customer)->post($this->url($bill), ['confirmed' => '1'])->assertRedirect('https://dev.toyyibpay.com/fixedbill01');
        $this->assertSame('230.00', $bill->fresh()->amount_due);
        Http::assertSentCount(1);
    }

    public function test_csrf_is_required_outside_framework_test_bypass(): void
    {
        $bill = $this->bill();
        $this->app['env'] = 'local';
        $this->actingAs($bill->rental->customer)->postJson($this->url($bill), ['confirmed' => '1'])->assertStatus(419);
        Http::assertNothingSent();
    }

    public function test_invalid_callback_is_rejected_before_a_local_attempt_or_http_request(): void
    {
        $bill = $this->bill();
        config(['payment.toyyibpay.callback_url' => 'http://localhost/callback']);
        $this->actingAs($bill->rental->customer)->post($this->url($bill), ['confirmed' => '1'])->assertSessionHas('error');
        $this->assertDatabaseCount('payment_transactions', 0);
        Http::assertNothingSent();
    }
}
