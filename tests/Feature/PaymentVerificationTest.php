<?php

namespace Tests\Feature;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Exceptions\PaymentTransactionException;
use App\Models\Payment;
use App\Models\PaymentReminderDelivery;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\ProviderPayment;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\AdminAccountStatusService;
use App\Services\Payments\PaymentVerificationService;
use App\Services\RentalBillSummaryService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentVerificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const ENDPOINT = 'https://dev.toyyibpay.com/index.php/api/getBillTransactions';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['payment.enabled' => true, 'payment.provider' => 'toyyibpay', 'payment.mode' => 'sandbox', 'payment.currency' => 'myr',
            'payment.toyyibpay.base_url' => 'https://dev.toyyibpay.com', 'payment.toyyibpay.secret_key' => 'synthetic-verification-key', 'payment.toyyibpay.category_code' => 'synthetic-category',
            'payment.toyyibpay.timeout' => 30, 'payment.toyyibpay.connect_timeout' => 10, 'payment.auto_deduction_enabled' => false, 'payment.split_enabled' => false]);
    }

    private function attempt(): PaymentTransaction
    {
        $payer = User::factory()->create();
        $property = Property::factory()->create(['total_slots' => 4]);
        $profile = $payer->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved', 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 2])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id, 'customer_id' => $payer->id, 'status' => 'active', 'customer_accepted_at' => now(), 'activated_at' => now(), 'currency' => 'MYR', 'monthly_rent' => '360.50', 'start_date' => today()->subDay(), 'occupied_slots' => 2])->save();
        $bill = RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '360.50', 'status' => 'unpaid']);

        return PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'provider_bill_code' => 'syntheticbill'.$bill->id, 'status' => 'pending']);
    }

    private function row(PaymentTransaction $attempt, array $changes = []): array
    {
        return array_replace(['billpaymentStatus' => '1', 'billpaymentAmount' => '360.50', 'billpaymentInvoiceNo' => 'TPsynthetic01', 'billpaymentChannel' => 'FPX B2C', 'billExternalReferenceNo' => $attempt->transaction_reference], $changes);
    }

    private function signedPayload(PaymentTransaction $attempt, array $changes = []): array
    {
        $data = array_replace(['refno' => 'DIFFERENTcallbackRef', 'status' => '1', 'billcode' => $attempt->provider_bill_code, 'order_id' => $attempt->transaction_reference, 'amount' => '360.50', 'reason' => 'Synthetic', 'transaction_time' => '2026-11-26 12:00:00'], $changes);
        $data['hash'] = md5('synthetic-verification-key'.$data['status'].$data['order_id'].$data['refno'].'ok');

        return $data;
    }

    public function test_verified_callback_settles_exactly_one_monthly_bill_and_legacy_payment_atomically(): void
    {
        $attempt = $this->attempt();
        $bill = $attempt->rentalBill->fresh();
        $before = $bill->getAttributes();
        $rentalBefore = $bill->rental->getAttributes();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $data = $this->signedPayload($attempt);
        $this->post(route('payments.toyyibpay.callback'), $data)->assertOk()->assertExactJson(['status' => 'accepted']);
        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertSame('successful', $attempt->fresh()->status);
        $this->assertSame('TPsynthetic01', $attempt->fresh()->provider_transaction_id);
        $this->assertNotNull($attempt->fresh()->verified_at);
        $this->assertNotNull($bill->fresh()->paid_at);
        $this->assertSame($before['amount_due'], $bill->fresh()->getAttributes()['amount_due']);
        $this->assertSame($before['due_date'], $bill->fresh()->getAttributes()['due_date']);
        $this->assertSame($rentalBefore, $bill->rental->fresh()->getAttributes());
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('rental_payment_schedules', 1);
        $summary = app(RentalBillSummaryService::class)->summarize($bill->rental->fresh());
        $this->assertSame('360.50', $summary['confirmed']);
        $this->assertSame('0.00', $summary['outstanding']);
        $this->post(route('payments.toyyibpay.callback'), $data)->assertOk();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('provider_payments', 1);
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->url() === self::ENDPOINT && $r->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
            && $r->data() === ['billCode' => $attempt->provider_bill_code, 'userSecretKey' => 'synthetic-verification-key']);
    }

    public function test_moderation_preserves_financial_records_and_allows_signed_callback(): void
    {
        $attempt = $this->attempt();
        $settled = $this->attempt();
        Http::fakeSequence(self::ENDPOINT)->push([$this->row($settled)])
            ->push([$this->row($attempt, ['billpaymentInvoiceNo' => 'TPsynthetic02'])]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($settled))->assertOk();
        $bill = $attempt->rentalBill->fresh();
        $rental = $bill->rental->fresh();
        $listing = $rental->property->fresh();
        $verified = $settled->fresh()->getAttributes();
        $credit = ProviderPayment::query()->sole()->getAttributes();
        $this->actingAs(User::factory()->admin()->create())->patch(route('admin.properties.moderate', [$listing, 'hide']), [
            'reason' => 'Listing details require review.', 'revision' => $listing->moderationVersion(), 'current_password' => 'password',
        ])->assertRedirect();
        $this->assertSame($rental->getAttributes(), $rental->fresh()->getAttributes());
        $this->assertSame($bill->getAttributes(), $bill->fresh()->getAttributes());
        $this->assertSame($verified, $settled->fresh()->getAttributes());
        $this->assertSame($credit, ProviderPayment::query()->sole()->getAttributes());
        $this->assertTrue($listing->fresh()->isModerationHidden());
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertOk();
        $this->assertSame('paid', $bill->fresh()->status);
    }

    public function test_admin_tenancy_monitoring_reads_verified_sandbox_credit_without_provider_lookup(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertOk();
        $bill = $attempt->rentalBill->fresh();
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'failed']);
        $paymentsBefore = Payment::query()->sole()->getAttributes();

        $this->actingAs(User::factory()->admin()->create())->get(route('admin.tenancies.show', $bill->rental_id))
            ->assertOk()->assertSee('Verified Sandbox credits')->assertViewHas('summary', fn ($summary) => $summary['verified_sandbox'] === '360.50'
                && $summary['confirmed'] === '360.50' && $summary['completed_count'] === 1 && $summary['outstanding'] === '0.00');
        Http::assertSentCount(1);
        $this->assertSame($paymentsBefore, Payment::query()->sole()->getAttributes());
    }

    public function test_admin_payment_monitoring_reads_credited_and_failed_attempts_without_mutating_records(): void
    {
        $attempt = $this->attempt();
        $bill = $attempt->rentalBill;
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertOk();
        $failed = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'failed']);
        $uncredited = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'successful']);
        PaymentReminderDelivery::factory()->create([
            'rental_payment_schedule_id' => $bill->id, 'recipient_id' => $attempt->payer_id,
            'channel' => 'gmail', 'status' => 'gmail_accepted', 'accepted_at' => now(),
        ]);
        $before = $bill->fresh()->getAttributes();
        $payment = Payment::query()->sole()->getAttributes();
        $this->get(route('admin.payments.index'))->assertRedirect(route('admin.login'));
        foreach (['tenant', 'landlord'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get(route('admin.payments.transactions.show', $attempt))->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create());
        $this->get(route('admin.payments.index'))->assertOk()->assertViewHas('d', fn ($d) => $d['financial']['gross'] === 36050 && $d['financial']['count'] === 1);
        $this->get(route('admin.analytics.section', ['type' => 'financial', 'period' => 'all']))->assertOk()
            ->assertSee('No actual funds transferred')->assertViewHas('sections', fn ($sections) => $sections['financial']['Selected period (Sandbox)']['Verified payment volume (MYR)'] === '360.50'
                && $sections['financial']['Selected period (Sandbox)']['Verified transactions'] === 1);
        $this->get(route('admin.payments.transactions.index', ['q' => $bill->rental_id.'-'.$bill->billing_sequence, 'verification' => 'uncredited']))
            ->assertOk()->assertSee($uncredited->transaction_reference)->assertDontSee($attempt->transaction_reference);
        $this->get(route('admin.payments.transactions.index', ['status' => 'failed']))->assertOk()->assertSee($failed->transaction_reference);
        $this->get(route('admin.payments.transactions.show', $attempt))->assertOk()->assertSee('RCP-'.$attempt->transaction_reference)
            ->assertDontSee('TPsynthetic01')->assertDontSee('synthetic-verification-key')->assertDontSee($attempt->provider_bill_code);
        $this->get(route('admin.payments.transactions.show', $failed))->assertOk()->assertDontSee('RCP-');
        $this->get(route('admin.payments.bills.index', ['balance_state' => 'paid']))->assertOk()->assertSee('Fully credited');
        $this->get(route('admin.payments.bills.show', $bill))->assertOk()->assertSee($failed->transaction_reference)->assertSee('Gmail accepted');
        $this->get(route('admin.payments.reminders.index', ['channel' => 'gmail']))->assertOk()->assertSee('Provider accepted');
        $this->get('/admin/payments/transactions/999999')->assertNotFound();
        $this->post(route('admin.payments.bills.show', $bill))->assertMethodNotAllowed();
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertSame($payment, Payment::query()->sole()->getAttributes());
        Http::assertSentCount(1);
        Mail::assertNothingSent();
    }

    public function test_admin_transaction_filters_are_bounded_and_keep_sort_and_query_across_pages(): void
    {
        $attempt = $this->attempt();
        $bill = $attempt->rentalBill;
        PaymentTransaction::factory()->count(11)->create([
            'rental_bill_id' => $bill->id, 'status' => 'failed', 'amount_minor' => 45000,
        ]);
        $lower = PaymentTransaction::factory()->create([
            'rental_bill_id' => $bill->id, 'status' => 'failed', 'amount_minor' => 12000,
        ]);
        $this->actingAs(User::factory()->admin()->create());
        $filters = ['q' => $bill->rental_id.'-'.$bill->billing_sequence, 'status' => 'failed', 'sort' => 'low', 'min_amount' => '120.00'];
        $this->get(route('admin.payments.transactions.index', $filters))->assertOk()
            ->assertViewHas('records', fn ($records) => $records->total() === 12 && $records->count() === 10 && $records->first()['cells'][0] === $lower->transaction_reference)
            ->assertSee('sort=low')->assertSee('page=2');
        $this->get(route('admin.payments.transactions.index', $filters + ['page' => 2]))->assertOk()
            ->assertViewHas('records', fn ($records) => $records->count() === 2);
        $this->getJson(route('admin.payments.transactions.index', ['min_amount' => '500.00', 'max_amount' => '1.00']))->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_invalid_hash_or_unsigned_billcode_cannot_trigger_a_provider_lookup(): void
    {
        $attempt = $this->attempt();
        $data = $this->signedPayload($attempt);
        $data['hash'] = str_repeat('0', 32);
        $this->post(route('payments.toyyibpay.callback'), $data)->assertForbidden();
        $data = $this->signedPayload($attempt);
        $data['billcode'] = 'otherbill';
        $this->post(route('payments.toyyibpay.callback'), $data)->assertStatus(409);
        $this->assertSame('unpaid', $attempt->rentalBill->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_signed_callback_reconciles_an_existing_payment_for_suspended_accounts(): void
    {
        $attempt = $this->attempt();
        $rental = $attempt->rentalBill->rental;
        config(['session.driver' => 'database']);
        $admin = User::factory()->admin()->create();
        $statuses = app(AdminAccountStatusService::class);
        $before = $rental->getAttributes();
        $billBefore = $attempt->rentalBill->getAttributes();
        $attemptBefore = $attempt->fresh()->getAttributes();
        $propertyBefore = $rental->property->fresh()->getAttributes();
        foreach ([$rental->customer_id, $rental->property->landlordProfile->user_id] as $id) {
            $user = User::findOrFail($id);
            $statuses->change($admin, $user, 'suspend', $statuses->version($user), 'Account access requires administrative review.', 'password');
        }
        $this->assertSame($before, $rental->fresh()->getAttributes());
        $this->assertSame($billBefore, $attempt->rentalBill->fresh()->getAttributes());
        $this->assertSame($attemptBefore, $attempt->fresh()->getAttributes());
        $this->assertSame($propertyBefore, $rental->property->fresh()->getAttributes());
        Http::assertNothingSent();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);

        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))
            ->assertOk()->assertExactJson(['status' => 'accepted']);
        $this->assertSame('paid', $attempt->rentalBill->fresh()->status);
        $this->assertSame($before, $rental->fresh()->getAttributes());
        Http::assertSentCount(1);
    }

    #[DataProvider('providerChanges')]
    public function test_unconfirmed_or_mismatched_provider_data_cannot_credit_the_bill(array $changes, string $status): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt, $changes)])]);
        $result = app(PaymentVerificationService::class)->verify($attempt->id, true);
        $this->assertSame($status, $result['status']);
        $this->assertSame('unpaid', $attempt->rentalBill->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('verification_required', $attempt->fresh()->status);
        Http::assertSentCount(1);
    }

    public static function providerChanges(): array
    {
        return [[['billpaymentStatus' => '2'], 'pending'], [['billpaymentStatus' => '3'], 'pending'], [['billpaymentStatus' => '4'], 'pending'],
            [['billpaymentAmount' => '1.00'], 'mismatched'], [['billpaymentAmount' => '999.00'], 'mismatched'], [['billpaymentAmount' => '360.501'], 'mismatched'],
            [['billpaymentAmount' => null], 'mismatched'], [['billExternalReferenceNo' => 'wrong'], 'mismatched'], [['billpaymentInvoiceNo' => null], 'mismatched'],
            [['billpaymentChannel' => 'Credit Card'], 'mismatched'], [['currency' => 'USD'], 'mismatched']];
    }

    public function test_multiple_successes_are_audited_without_selecting_the_first_array_row(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt), $this->row($attempt, ['billpaymentInvoiceNo' => 'TPsecond'])])]);
        $this->assertSame('ambiguous', app(PaymentVerificationService::class)->verify($attempt->id, true)['status']);
        $this->assertDatabaseCount('provider_payments', 2);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_callback_amount_is_not_financial_evidence_and_invoice_reference_is_not_assumed_equal_to_refno(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt, ['billpaymentAmount' => '1.00'])])]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt, ['amount' => '360.50']))->assertStatus(409);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_read_only_verification_has_no_local_writes(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $this->assertSame('verified', app(PaymentVerificationService::class)->verify($attempt->id)['status']);
        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertDatabaseCount('provider_payments', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    #[DataProvider('invalidCallbacks')]
    public function test_malformed_callbacks_never_query_provider(string $field, mixed $value, int $http): void
    {
        $attempt = $this->attempt();
        $payload = $this->signedPayload($attempt);
        $payload[$field] = $value;
        $this->post(route('payments.toyyibpay.callback'), $payload)->assertStatus($http);
        Http::assertNothingSent();
        $this->assertDatabaseCount('payments', 0);
    }

    public static function invalidCallbacks(): array
    {
        return [['hash', null, 422], ['hash', str_repeat('0', 32), 403], ['order_id', '', 422], ['refno', ['bad'], 422], ['amount', 'invalid', 422], ['amount', '1.001', 422], ['status', '7', 422], ['status', '01', 422]];
    }

    public function test_callback_csrf_exemption_has_no_session_and_does_not_exempt_checkout(): void
    {
        $attempt = $this->attempt();
        $payload = $this->signedPayload($attempt);
        $payload['hash'] = str_repeat('0', 32);
        $this->app['env'] = 'local';
        $response = $this->post(route('payments.toyyibpay.callback'), $payload)->assertForbidden();
        $response->assertCookieMissing(config('session.cookie'));
        $bill = $attempt->rentalBill;
        $this->actingAs($attempt->payer)->postJson(route('tenant.bills.checkout', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]), ['confirmed' => '1'])->assertStatus(419);
        Http::assertNothingSent();
    }

    public function test_unknown_signed_reference_and_body_limits_are_safe(): void
    {
        $attempt = $this->attempt();
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt, ['order_id' => (string) Str::ulid()]))->assertNotFound();
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt, ['reason' => str_repeat('x', 9000)]))->assertStatus(413);
        $this->postJson(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertStatus(415);
        Http::assertNothingSent();
    }

    #[DataProvider('unavailableProviders')]
    public function test_provider_failure_returns_no_false_ack_and_keeps_attempt_unresolved(mixed $body, int $http): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response($body, $http)]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertStatus(503);
        $this->assertSame('verification_required', $attempt->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
        Http::assertSentCount(1);
    }

    public static function unavailableProviders(): array
    {
        return [['bad JSON', 200], [['status' => 'error'], 200], ['', 401], ['', 429], ['', 500], [[], 200]];
    }

    public function test_timeout_does_not_credit_or_release_an_attempt(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::failedConnection('Synthetic timeout')]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertStatus(503);
        $this->assertSame('verification_required', $attempt->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_newest_failed_event_does_not_hide_older_success_and_later_failure_cannot_revert_it(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::sequence()->push([$this->row($attempt, ['billpaymentStatus' => '3', 'billpaymentInvoiceNo' => 'TPfailed']), $this->row($attempt)])
            ->push([$this->row($attempt, ['billpaymentStatus' => '3'])])]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertOk();
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt, ['status' => '3']))->assertOk();
        $this->assertSame('successful', $attempt->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('paid', $attempt->rentalBill->fresh()->status);
    }

    public function test_additional_real_provider_payment_remains_auditable_without_another_credit(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::sequence()->push([$this->row($attempt)])->push([$this->row($attempt), $this->row($attempt, ['billpaymentInvoiceNo' => 'TPextra'])])]);
        $this->assertSame('verified', app(PaymentVerificationService::class)->verify($attempt->id, true)['status']);
        $this->assertSame('duplicate_payment_review', app(PaymentVerificationService::class)->verify($attempt->id, true)['status']);
        $this->assertDatabaseCount('provider_payments', 2);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('successful', $attempt->fresh()->status);
        $this->assertSame('duplicate_payment_review', ProviderPayment::where('provider_reference', 'TPextra')->firstOrFail()->review_reason);
    }

    public function test_same_provider_invoice_reference_is_not_automatically_credited_to_a_second_obligation(): void
    {
        $first = $this->attempt();
        $second = $this->attempt();
        Http::fake([self::ENDPOINT => Http::sequence()->push([$this->row($first)])->push([$this->row($second)])]);
        app(PaymentVerificationService::class)->verify($first->id, true);
        $this->assertSame('mismatched', app(PaymentVerificationService::class)->verify($second->id, true)['status']);
        $this->assertSame('unpaid', $second->rentalBill->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('provider_payments', 2);
    }

    public function test_callback_unsigned_amount_cannot_override_independent_provider_amount(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt, ['amount' => '999.00']))->assertOk();
        $this->assertSame(36050, $attempt->fresh()->amount_minor);
        $this->assertSame('paid', $attempt->rentalBill->fresh()->status);
    }

    public function test_duplicate_provider_identity_is_not_automatically_selected(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt), $this->row($attempt)])]);
        $this->assertSame('mismatched', app(PaymentVerificationService::class)->verify($attempt->id, true)['status']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('unpaid', $attempt->rentalBill->fresh()->status);
    }

    public function test_financial_insert_failure_rolls_back_evidence_bill_and_success_status(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        Payment::creating(static function (): void {
            throw new \RuntimeException('Synthetic insert failure');
        });
        try {
            $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertStatus(503);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('provider_payments', 0);
            $this->assertSame('unpaid', $attempt->rentalBill->fresh()->status);
            $this->assertSame('pending', $attempt->fresh()->status);
        } finally {
            Payment::flushEventListeners();
        }
    }

    public function test_customer_verify_is_owned_csrf_post_and_return_refresh_makes_no_requests(): void
    {
        $attempt = $this->attempt();
        $payer = User::findOrFail($attempt->payer_id);
        $this->actingAs(User::factory()->create())->post(route('tenant.payments.verify', $attempt->id))->assertNotFound();
        Http::assertNothingSent();
        $parameters = ['order_id' => $attempt->transaction_reference, 'billcode' => $attempt->provider_bill_code, 'status_id' => '1'];
        $this->actingAs($payer)->get(route('tenant.payments.return', $parameters))->assertOk()->assertSee('Verify Payment');
        $this->assertSame('pending', $attempt->fresh()->status);
        Http::assertNothingSent();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $this->post(route('tenant.payments.verify', $attempt->id))->assertRedirect(route('tenant.bills.show', ['tenancy' => $attempt->rentalBill->rental_id, 'bill' => $attempt->rental_bill_id]));
        Http::assertSentCount(1);
        $this->get(route('tenant.payments.return', $parameters))->assertOk()->assertSee('Sandbox payment verified')->assertDontSee('name="confirmed"', false);
        Http::assertSentCount(1);
    }

    public function test_local_command_is_read_only_unless_apply_is_explicitly_confirmed(): void
    {
        $attempt = $this->attempt();
        $this->artisan('payment:verify', ['payment_transaction_id' => $attempt->id])->assertFailed();
        Http::assertNothingSent();
        app()->detectEnvironment(fn () => 'local');
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $this->artisan('payment:verify', ['payment_transaction_id' => $attempt->id])->expectsOutput('Mode: read-only')->assertSuccessful();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('provider_payments', 0);
        $this->artisan('payment:verify', ['payment_transaction_id' => $attempt->id, '--apply' => true])
            ->expectsConfirmation('Apply independently verified Sandbox evidence to local financial records?', 'yes')->assertSuccessful();
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(2);
    }

    public function test_additive_settlement_supports_existing_modern_payment_columns_without_raw_payloads(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('payment_reference')->nullable()->unique();
            $table->string('payment_type')->nullable();
            $table->decimal('amount', 10, 2)->nullable();
            $table->string('currency')->nullable();
            $table->string('status')->nullable();
            $table->string('gateway')->nullable();
            $table->json('gateway_response')->nullable();
            $table->date('billing_period_start')->nullable();
            $table->date('billing_period_end')->nullable();
        });
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $this->assertSame('verified', app(PaymentVerificationService::class)->verify($attempt->id, true)['status']);
        $payment = Payment::firstOrFail();
        $this->assertSame($attempt->payer_id, (int) $payment->user_id);
        $this->assertSame('360.50', $payment->amount);
        $this->assertNull($payment->gateway_response);
        $this->assertNull($payment->gateway_transaction_id);
        $this->assertSame('360.50', app(RentalBillSummaryService::class)->summarize($attempt->rentalBill->rental->fresh())['confirmed']);
    }

    public function test_verification_rate_limit_bounds_owned_provider_lookups(): void
    {
        $attempt = $this->attempt();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt, ['billpaymentStatus' => '2'])])]);
        $this->actingAs(User::findOrFail($attempt->payer_id));
        for ($request = 0; $request < 3; $request++) {
            $this->post(route('tenant.payments.verify', $attempt->id))->assertRedirect();
        }
        $this->post(route('tenant.payments.verify', $attempt->id))->assertTooManyRequests();
        Http::assertSentCount(3);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_established_provider_bill_cannot_be_reassigned(): void
    {
        $attempt = $this->attempt();
        $this->expectException(\LogicException::class);
        $attempt->forceFill(['provider_bill_code' => 'differentBill'])->save();
    }

    public function test_cancelled_diagnostic_confirmation_makes_no_request_or_change(): void
    {
        $attempt = $this->attempt();
        app()->detectEnvironment(fn () => 'local');
        $this->artisan('payment:verify', ['payment_transaction_id' => $attempt->id, '--apply' => true])
            ->expectsConfirmation('Apply independently verified Sandbox evidence to local financial records?', 'no')->assertFailed();
        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_synthetic_delivery_probe_reaches_guest_callback_validation_without_any_financial_action(): void
    {
        $diagnostic = [];
        Log::shouldReceive('info')->once()->withArgs(function (string $event, array $context) use (&$diagnostic): bool {
            $diagnostic = $context;

            return $event === 'payments.toyyibpay.callback';
        });
        $this->get(route('payments.toyyibpay.callback'))->assertStatus(405);
        $response = $this->post(route('payments.toyyibpay.callback'), ['status' => '1', 'refno' => 'synthetic-delivery-probe'])->assertStatus(422);
        $this->assertSame($response->headers->get('X-Callback-Diagnostic-Id'), $diagnostic['event_id']);
        $this->assertSame('validating_callback', $diagnostic['stage']);
        $this->assertSame('invalid_callback', $diagnostic['outcome']);
        $this->assertNull($diagnostic['hash_valid']);
        $this->assertFalse($diagnostic['verification_attempted']);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_callback_diagnostics_identify_verified_and_duplicate_delivery_without_private_metadata(): void
    {
        $attempt = $this->attempt();
        $events = [];
        Log::shouldReceive('info')->twice()->withArgs(function (string $event, array $context) use (&$events): bool {
            $events[] = $context;

            return $event === 'payments.toyyibpay.callback';
        });
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $payload = $this->signedPayload($attempt, ['reason' => 'PRIVATEreason', 'transaction_time' => 'PRIVATEtime']);
        $this->post(route('payments.toyyibpay.callback'), $payload)->assertOk();
        $this->post(route('payments.toyyibpay.callback'), $payload)->assertOk();
        $this->assertSame(['verified', 'already_verified'], array_column($events, 'outcome'));
        $this->assertNotSame($events[0]['event_id'], $events[1]['event_id']);
        foreach ($events as $context) {
            $this->assertSame(['event_id', 'received_at', 'path', 'stage', 'hash_valid', 'transaction_found', 'verification_attempted', 'outcome', 'http_status'], array_keys($context));
            $this->assertTrue($context['hash_valid']);
            $this->assertTrue($context['transaction_found']);
            $this->assertTrue($context['verification_attempted']);
            $this->assertSame(200, $context['http_status']);
            $serialized = json_encode($context);
            foreach (['synthetic-verification-key', $payload['hash'], $payload['refno'], $payload['billcode'], $payload['order_id'], 'PRIVATEreason', 'PRIVATEtime', 'TPsynthetic01', '360.50', $attempt->payer->email] as $privateValue) {
                $this->assertStringNotContainsString($privateValue, $serialized);
            }
        }
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(2);
    }

    public function test_invalid_hash_diagnostic_records_rejection_without_verification(): void
    {
        $attempt = $this->attempt();
        Log::shouldReceive('info')->once()->withArgs(fn (string $event, array $context): bool => $context['hash_valid'] === false && $context['verification_attempted'] === false && $context['http_status'] === 403 && $context['outcome'] === 'invalid_callback_hash');
        $payload = $this->signedPayload($attempt);
        $payload['hash'] = str_repeat('0', 32);
        $this->post(route('payments.toyyibpay.callback'), $payload)->assertForbidden();
        Http::assertNothingSent();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_unknown_transaction_diagnostic_records_valid_hash_but_no_provider_lookup(): void
    {
        $attempt = $this->attempt();
        Log::shouldReceive('info')->once()->withArgs(fn (string $event, array $context): bool => $context['hash_valid'] === true && $context['transaction_found'] === false && $context['verification_attempted'] === false && $context['http_status'] === 404);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt, ['order_id' => (string) Str::ulid()]))->assertNotFound();
        Http::assertNothingSent();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_provider_failure_diagnostic_does_not_claim_success_or_log_raw_provider_data(): void
    {
        $attempt = $this->attempt();
        Log::shouldReceive('info')->once()->withArgs(fn (string $event, array $context): bool => $context['hash_valid'] === true && $context['transaction_found'] === true && $context['verification_attempted'] === true && $context['outcome'] === 'unavailable' && $context['http_status'] === 503 && ! str_contains(json_encode($context), 'SECRETproviderBody'));
        Http::fake([self::ENDPOINT => Http::response('SECRETproviderBody', 500)]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertStatus(503);
        $this->assertDatabaseCount('payments', 0);
        Http::assertSentCount(1);
    }

    public function test_logging_failure_does_not_change_committed_callback_acknowledgment(): void
    {
        $attempt = $this->attempt();
        Log::shouldReceive('info')->once()->andThrow(new \RuntimeException('Synthetic logging outage'));
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        $this->post(route('payments.toyyibpay.callback'), $this->signedPayload($attempt))->assertOk()->assertExactJson(['status' => 'accepted']);
        $this->assertSame('successful', $attempt->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_paid_settlement_cannot_be_downgraded_and_other_monthly_bill_is_untouched(): void
    {
        $attempt = $this->attempt();
        $otherBill = RentalPaymentSchedule::factory()->create(['rental_id' => $attempt->rentalBill->rental_id, 'billing_sequence' => 2]);
        $before = $otherBill->fresh()->getAttributes();
        Http::fake([self::ENDPOINT => Http::response([$this->row($attempt)])]);
        app(PaymentVerificationService::class)->verify($attempt->id, true);
        $this->assertSame($before, $otherBill->fresh()->getAttributes());
        $this->expectException(\LogicException::class);
        $attempt->fresh()->forceFill(['status' => 'failed'])->save();
    }

    public function test_callback_url_must_be_public_https_and_match_the_exact_route(): void
    {
        $payer = User::factory()->create(['phone' => '0123456789']);
        $gateway = app(PaymentGatewayInterface::class);
        foreach (['https://127.0.0.1/payments/toyyibpay/callback', 'https://192.168.1.1/payments/toyyibpay/callback', 'https://localhost/payments/toyyibpay/callback', 'https://callback.example.com/wrong', 'https://callback.example.com/payments/toyyibpay/callback?secret=x'] as $url) {
            config(['payment.toyyibpay.callback_url' => $url]);
            try {
                $gateway->validateCheckout($payer);
                $this->fail('An invalid callback URL was accepted.');
            } catch (PaymentTransactionException $exception) {
                $this->assertSame('invalid_callback_url', $exception->classification);
            }
        }
        Http::assertNothingSent();
    }
}
