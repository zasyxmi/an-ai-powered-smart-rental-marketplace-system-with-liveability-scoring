<?php

namespace Tests\Feature;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Exceptions\PaymentTransactionException;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\ProviderPayment;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\MoneyConverter;
use App\Services\Payments\PaymentTransactionService;
use App\Services\Payments\PaymentVerificationService;
use App\Services\Payments\PlatformFeeCalculator;
use App\Services\Payments\RentalPaymentCheckoutService;
use App\Services\Payments\ToyyibPaySplitPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlatformFeeIntegrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['app.url' => 'http://127.0.0.1:8000', 'payment.enabled' => true, 'payment.provider' => 'toyyibpay', 'payment.mode' => 'sandbox',
            'payment.currency' => 'myr', 'payment.auto_deduction_enabled' => false, 'payment.split_enabled' => false,
            'payment.platform_fee' => ['enabled' => false, 'mode' => 'percentage_of_rent', 'rate_percent' => null, 'manual_settlement_allowed' => false],
            'payment.toyyibpay' => ['base_url' => 'https://dev.toyyibpay.com', 'secret_key' => 'synthetic-fee-key', 'category_code' => 'synthetic-category',
                'timeout' => 30, 'connect_timeout' => 10, 'callback_url' => null, 'split_contract' => null, 'split_recipients' => []]]);
    }

    private function bill(string $amount = '230.00', string $pricing = 'fixed'): RentalPaymentSchedule
    {
        $payer = User::factory()->create(['phone' => '0123456789']);
        $property = Property::factory()->create(['pricing_type' => $pricing, 'monthly_rent' => '230.00', 'total_slots' => 4]);
        $profile = $payer->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved',
            'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 2])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id, 'landlord_id' => $property->landlordProfile->user_id,
            'customer_id' => $payer->id, 'status' => 'active', 'customer_accepted_at' => now(), 'activated_at' => now(),
            'currency' => 'MYR', 'monthly_rent' => $amount, 'start_date' => today()->subDay(), 'occupied_slots' => 2])->save();

        return RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => $amount, 'status' => 'unpaid'])->fresh();
    }

    private function fee(string $rate = '5.00', bool $manual = true): void
    {
        config(['payment.platform_fee.enabled' => true, 'payment.platform_fee.rate_percent' => $rate, 'payment.platform_fee.manual_settlement_allowed' => $manual]);
    }

    private function split(RentalPaymentSchedule $bill, string $unit = 'minor'): void
    {
        $confirmation = ['confirmed' => true, 'environment' => 'sandbox', 'evidence_reference' => 'SYNTHETIC-support-01',
            'confirmed_at' => now()->subDay()->toIso8601String()];
        config(['payment.split_enabled' => true, 'payment.toyyibpay.split_contract' => $confirmation + ['amount_unit' => $unit,
            'amount_semantics' => 'landlord_gross_allocation', 'remainder' => 'owner_commission',
            'gateway_charge_handling_confirmed' => true, 'fixed_fpx_eligibility_confirmed' => true],
            'payment.toyyibpay.split_recipients' => [$bill->rental->landlord_id => $confirmation + ['id' => 'syntheticLandlord']]]);
    }

    private function checkout(RentalPaymentSchedule $bill): PaymentTransaction
    {
        app(RentalPaymentCheckoutService::class)->checkout($bill->rental->customer, $bill->rental_id, $bill->id);

        return PaymentTransaction::where('rental_bill_id', $bill->id)->firstOrFail();
    }

    private function verify(PaymentTransaction $attempt, array $extra = []): array
    {
        $row = array_replace(['billpaymentStatus' => '1', 'billpaymentAmount' => app(MoneyConverter::class)->toMajor($attempt->amount_minor),
            'billpaymentInvoiceNo' => 'TPsyntheticFee01', 'billpaymentChannel' => 'FPX B2C', 'billExternalReferenceNo' => $attempt->transaction_reference], $extra);
        Http::fake(['https://dev.toyyibpay.com/index.php/api/getBillTransactions' => Http::response([$row])]);

        return app(PaymentVerificationService::class)->verify($attempt->id, true);
    }

    #[DataProvider('amounts')]
    public function test_integer_percentage_and_half_up_rounding_preserve_gross(int $gross, bool $enabled, ?string $rate, int $commission): void
    {
        $result = app(PlatformFeeCalculator::class)->calculate($gross, $enabled, $rate);
        $this->assertSame($commission, $result['commission_minor']);
        $this->assertSame($gross - $commission, $result['landlord_minor']);
        $this->assertSame($gross, $result['commission_minor'] + $result['landlord_minor']);
        Http::assertNothingSent();
    }

    public static function amounts(): array
    {
        return [[23000, false, null, 0], [23000, true, '5.00', 1150], [23000, true, '0.00', 0], [23000, true, '3.25', 748],
            [1, true, '50.00', 1], [1, true, '49.99', 0], [3, true, '50', 2], [23000, true, '100', 23000],
            [PHP_INT_MAX, true, '100.00', PHP_INT_MAX]];
    }

    #[DataProvider('invalidRates')]
    public function test_invalid_explicit_fee_configuration_is_rejected(mixed $rate): void
    {
        $this->expectException(PaymentTransactionException::class);
        app(PlatformFeeCalculator::class)->calculate(23000, true, $rate);
    }

    public static function invalidRates(): array
    {
        return [[null], [''], ['-1'], ['100.01'], ['5.001'], ['1e2'], [5.0], [[]]];
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_gross_is_rejected(mixed $amount): void
    {
        $this->expectException(PaymentTransactionException::class);
        app(PlatformFeeCalculator::class)->calculate($amount, false);
    }

    public static function invalidAmounts(): array
    {
        return [[0], [-1], [230.0], ['23000'], [null]];
    }

    public function test_enabled_commission_requires_explicit_manual_collection_policy_when_split_is_off(): void
    {
        $bill = $this->bill();
        $this->fee('5.00', false);
        try {
            $this->checkout($bill);
            $this->fail('Checkout must fail closed.');
        } catch (PaymentTransactionException $exception) {
            $this->assertSame('manual_allocation_not_authorized', $exception->classification);
        }
        $this->assertDatabaseCount('payment_transactions', 0);
        Http::assertNothingSent();
    }

    public function test_snapshot_frozen_before_dispatch_and_pending_reuse_ignores_later_fee_changes(): void
    {
        $bill = $this->bill();
        $this->fee();
        $before = $bill->rental->getAttributes();
        Http::fake(function ($request) {
            $attempt = PaymentTransaction::firstOrFail();
            $this->assertNotNull($attempt->provider_dispatched_at);
            $this->assertSame(1150, $attempt->allocation_snapshot['commission_minor']);
            $this->assertSame(23000, $request['billAmount']);
            $this->assertSame(0, $request['billSplitPayment']);
            $this->assertArrayNotHasKey('billSplitPaymentArgs', $request->data());
            $this->assertArrayNotHasKey('billChargeToCustomer', $request->data());

            return Http::response([['BillCode' => 'syntheticFeeBill']]);
        });
        $attempt = $this->checkout($bill);
        $snapshot = $attempt->allocation_snapshot;
        $this->fee('77.77', false);
        $again = $this->checkout($bill);
        $this->assertSame($attempt->id, $again->id);
        $this->assertSame($snapshot, $again->allocation_snapshot);
        $this->assertSame($before, $bill->rental->fresh()->getAttributes());
        $this->assertSame('230.00', $bill->fresh()->amount_due);
        Http::assertSentCount(1);
    }

    public function test_snapshot_cannot_be_mutated_or_backfilled(): void
    {
        $bill = $this->bill();
        $legacy = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id]);
        $this->expectException(\LogicException::class);
        $legacy->forceFill(['allocation_snapshot' => ['commission_minor' => 999]])->save();
    }

    public function test_legacy_pending_attempt_is_reused_without_retrospective_fee_even_when_policy_changes(): void
    {
        $bill = $this->bill();
        $legacy = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'pending', 'provider_bill_code' => 'legacyFeeBill']);
        $before = $legacy->fresh()->getAttributes();
        $this->fee('99.00', false);
        $this->checkout($bill);
        $this->assertSame($before, $legacy->fresh()->getAttributes());
        $this->assertNull($legacy->fresh()->allocation_snapshot);
        Http::assertNothingSent();
    }

    #[DataProvider('units')]
    public function test_split_mapping_requires_synthetic_confirmed_contract_and_exact_server_recipient(string $unit, string $amount): void
    {
        $bill = $this->bill();
        $this->fee('5.00', false);
        $this->split($bill, $unit);
        Http::fake(function ($request) use ($amount) {
            $this->assertSame(23000, $request['billAmount']);
            $this->assertSame(1, $request['billPriceSetting']);
            $this->assertSame(0, $request['billPaymentChannel']);
            $this->assertSame(1, $request['billSplitPayment']);
            $this->assertSame([['id' => 'syntheticLandlord', 'amount' => $amount]], json_decode($request['billSplitPaymentArgs'], true));

            return Http::response([['BillCode' => 'syntheticSplitBill']]);
        });
        $attempt = $this->checkout($bill);
        $this->assertTrue($attempt->allocation_snapshot['split_requested']);
        $this->assertNull($attempt->allocation_recognized_at);
        Http::assertSentCount(1);
    }

    public static function units(): array
    {
        return [['minor', '21850'], ['major', '218.50']];
    }

    #[DataProvider('missingPrerequisites')]
    public function test_unverified_or_malformed_split_configuration_never_dispatches(string $field, mixed $value): void
    {
        $bill = $this->bill();
        $this->fee();
        $this->split($bill);
        config([$field => $value]);
        try {
            $this->checkout($bill);
            $this->fail('Unsafe split dispatched.');
        } catch (PaymentTransactionException) {
            $this->assertDatabaseCount('payment_transactions', 0);
        }
        Http::assertNothingSent();
    }

    public static function missingPrerequisites(): array
    {
        return [['payment.toyyibpay.split_contract', null], ['payment.toyyibpay.split_contract.amount_unit', null],
            ['payment.toyyibpay.split_contract.amount_semantics', 'unknown'], ['payment.toyyibpay.split_contract.gateway_charge_handling_confirmed', false],
            ['payment.toyyibpay.split_contract.confirmed', false], ['payment.toyyibpay.split_recipients', []],
            ['payment.toyyibpay.split_recipients', '[{"id":"attacker"}]'], ['payment.toyyibpay.split_contract.confirmed_at', 'tomorrow']];
    }

    public function test_dynamic_or_non_fpx_split_and_changed_recipient_are_rejected(): void
    {
        $bill = $this->bill();
        $this->fee();
        $this->split($bill);
        $attempt = app(PaymentTransactionService::class)->initiate($bill->rental->customer, $bill->rental_id, $bill->id);
        foreach ([[0, 0], [1, 1]] as [$fixed, $channel]) {
            try {
                app(ToyyibPaySplitPolicy::class)->requestFields($attempt->allocation_snapshot, 23000, $fixed, $channel);
                $this->fail('Unsupported split allowed.');
            } catch (PaymentTransactionException $exception) {
                $this->assertSame('split_dispatch_not_permitted', $exception->classification);
            }
        }
        config(['payment.toyyibpay.split_recipients.'.$bill->rental->landlord_id.'.id' => 'otherRecipient']);
        try {
            app(PaymentGatewayInterface::class)->createBill($attempt);
            $this->fail('Recipient was silently changed.');
        } catch (PaymentTransactionException $exception) {
            $this->assertSame('split_snapshot_mismatch', $exception->classification);
        }
        Http::assertNothingSent();
    }

    public function test_verified_payment_recognizes_original_allocation_once_without_claiming_settlement(): void
    {
        $bill = $this->bill();
        $this->fee();
        Http::fake(['https://dev.toyyibpay.com/index.php/api/createBill' => Http::response([['BillCode' => 'syntheticFeeBill']])]);
        $attempt = $this->checkout($bill);
        $snapshot = $attempt->allocation_snapshot;
        $this->fee('90.00');
        $extra = ['transactionCharge' => '1.00', 'chargeOn' => 'Amount', 'billpaymentSettlement' => 'Settlement Done', 'billSplitPayment' => '0'];
        $this->assertSame('verified', $this->verify($attempt, $extra)['status']);
        $recognized = $attempt->fresh()->allocation_recognized_at;
        $this->assertNotNull($recognized);
        $this->assertSame('already_verified', $this->verify($attempt, $extra)['status']);
        $this->assertEquals($recognized, $attempt->fresh()->allocation_recognized_at);
        $this->assertSame($snapshot, $attempt->fresh()->allocation_snapshot);
        $this->assertSame(100, ProviderPayment::firstOrFail()->allocation_evidence['gateway_charge_minor']);
        $this->assertSame('not_verified', ProviderPayment::firstOrFail()->allocation_evidence['recipient_settlement_status']);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('paid', $bill->fresh()->status);
        $response = $this->actingAs($bill->rental->landlord)->get(route('landlord.tenancies.show', $bill->rental_id))->assertOk();
        $response->assertSee('11.50')->assertSee('218.50')->assertSee('Settlement not verified')->assertDontSee('Paid Out');
    }

    #[DataProvider('unpaidStatuses')]
    public function test_non_success_does_not_recognize_commission(string $status): void
    {
        $bill = $this->bill();
        $this->fee();
        $attempt = app(PaymentTransactionService::class)->initiate($bill->rental->customer, $bill->rental_id, $bill->id);
        $attempt->forceFill(['provider_bill_code' => 'syntheticUnpaidBill', 'status' => 'pending'])->save();
        $this->verify($attempt, ['billpaymentStatus' => $status]);
        $this->assertNull($attempt->fresh()->allocation_recognized_at);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('unpaid', $bill->fresh()->status);
    }

    public static function unpaidStatuses(): array
    {
        return [['2'], ['3'], ['4']];
    }

    public function test_legacy_verified_success_remains_without_fee_recognition_after_policy_enablement(): void
    {
        $bill = $this->bill();
        $attempt = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'pending', 'provider_bill_code' => 'legacySuccess']);
        $this->verify($attempt);
        $before = $attempt->fresh()->getAttributes();
        $this->fee();
        $this->verify($attempt);
        $this->assertSame($before, $attempt->fresh()->getAttributes());
        $this->assertNull($attempt->fresh()->allocation_snapshot);
        $this->assertNull($attempt->fresh()->allocation_recognized_at);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_client_cannot_set_fee_recipient_or_access_other_landlord_allocation(): void
    {
        $bill = $this->bill();
        $this->fee();
        Http::fake(['https://dev.toyyibpay.com/index.php/api/createBill' => Http::response([['BillCode' => 'syntheticSecureBill']])]);
        $this->actingAs($bill->rental->customer)->post(route('tenant.bills.checkout', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]),
            ['confirmed' => '1', 'rate_percent' => '99', 'commission_minor' => 1, 'recipient' => 'attacker', 'billSplitPayment' => 1])->assertRedirect();
        $attempt = PaymentTransaction::firstOrFail();
        $this->assertSame(1150, $attempt->allocation_snapshot['commission_minor']);
        $this->assertFalse($attempt->allocation_snapshot['split_requested']);
        $this->assertArrayNotHasKey('allocation_snapshot', $attempt->toArray());
        $this->get(route('landlord.tenancies.show', $bill->rental_id))->assertForbidden();
        $otherLandlord = User::factory()->create(['role' => 'landlord']);
        $this->actingAs($otherLandlord)->get(route('landlord.tenancies.show', $bill->rental_id))->assertNotFound();
    }

    public function test_per_pax_final_monthly_amount_is_not_multiplied_again(): void
    {
        $bill = $this->bill('460.00', 'per_pax');
        $this->fee();
        Http::fake(function ($request) {
            $this->assertSame(46000, $request['billAmount']);

            return Http::response([['BillCode' => 'syntheticPaxBill']]);
        });
        $attempt = $this->checkout($bill);
        $this->assertSame(2300, $attempt->allocation_snapshot['commission_minor']);
        $this->assertSame(43700, $attempt->allocation_snapshot['landlord_minor']);
        Http::assertSentCount(1);
    }

    public function test_signed_duplicate_callbacks_recognize_one_commission_and_browser_return_cannot_do_so(): void
    {
        $bill = $this->bill();
        $this->fee();
        Http::fake(['https://dev.toyyibpay.com/index.php/api/createBill' => Http::response([['BillCode' => 'syntheticCallbackFee']])]);
        $attempt = $this->checkout($bill);
        $this->actingAs($bill->rental->customer)->get(route('tenant.payments.return', ['order_id' => $attempt->transaction_reference, 'billcode' => $attempt->provider_bill_code, 'status_id' => '1']))->assertOk();
        $this->assertNull($attempt->fresh()->allocation_recognized_at);
        $this->assertDatabaseCount('payments', 0);
        Http::assertSentCount(1);
        Http::fake(['https://dev.toyyibpay.com/index.php/api/getBillTransactions' => Http::response([[
            'billpaymentStatus' => '1', 'billpaymentAmount' => '230.00', 'billpaymentInvoiceNo' => 'TPfeeCallback',
            'billpaymentChannel' => 'FPX B2C', 'billExternalReferenceNo' => $attempt->transaction_reference]])]);
        $payload = ['order_id' => $attempt->transaction_reference, 'billcode' => $attempt->provider_bill_code, 'status' => '1', 'refno' => 'syntheticCallbackRef', 'amount' => '230.00'];
        $payload['hash'] = md5('synthetic-fee-key'.'1'.$payload['order_id'].$payload['refno'].'ok');
        $this->post(route('payments.toyyibpay.callback'), $payload)->assertOk();
        $recognized = $attempt->fresh()->allocation_recognized_at;
        $this->post(route('payments.toyyibpay.callback'), $payload)->assertOk();
        $this->assertNotNull($recognized);
        $this->assertEquals($recognized, $attempt->fresh()->allocation_recognized_at);
        $this->assertSame(1150, $attempt->fresh()->allocation_snapshot['commission_minor']);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('provider_payments', 1);
    }

    public function test_missing_or_mismatched_split_metadata_does_not_become_confirmed_recipient_settlement(): void
    {
        $bill = $this->bill();
        $this->fee();
        $this->split($bill);
        Http::fake(['https://dev.toyyibpay.com/index.php/api/createBill' => Http::response([['BillCode' => 'syntheticSplitMetadata']])]);
        $attempt = $this->checkout($bill);
        $this->verify($attempt, ['billSplitPayment' => '1', 'billSplitPaymentArgs' => '[{"id":"wrongRecipient","amount":"21850"}]',
            'billpaymentSettlement' => 'Settlement Done', 'transactionCharge' => '1.00', 'chargeOn' => 'Prepaid']);
        $evidence = ProviderPayment::firstOrFail()->allocation_evidence;
        $this->assertFalse($evidence['split_matches_snapshot']);
        $this->assertTrue($evidence['provider_settlement_reported']);
        $this->assertSame('not_verified', $evidence['recipient_settlement_status']);
        $this->assertSame(100, $evidence['gateway_charge_minor']);
        $this->assertSame(21850, $attempt->fresh()->allocation_snapshot['landlord_minor']);
    }
}
