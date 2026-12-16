<?php

namespace Tests\Feature;

use App\Exceptions\PaymentTransactionException;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\ProviderPayment;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\PaymentTransactionService;
use App\Services\Payments\PaymentVerificationService;
use App\Services\Payments\RentalPaymentCheckoutService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MySqlPaymentConcurrencyTest extends TestCase
{
    private ?string $isolatedDatabase = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('RUN_PAYMENT_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('Opt-in MySQL payment race test requires dedicated disposable-database credentials.');
        }
        $username = getenv('PAYMENT_TEST_MYSQL_USERNAME');
        if (! $username) {
            $this->fail('Provide dedicated PAYMENT_TEST_MYSQL_* credentials; development credentials are never reused.');
        }
        $configuration = ['driver' => 'mysql', 'url' => null, 'host' => getenv('PAYMENT_TEST_MYSQL_HOST') ?: '127.0.0.1',
            'port' => getenv('PAYMENT_TEST_MYSQL_PORT') ?: 3306, 'database' => null, 'username' => $username,
            'password' => getenv('PAYMENT_TEST_MYSQL_PASSWORD') ?: '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        config(['database.connections.payment_test_admin' => $configuration]);
        $name = 'smart_rental_payment_test_'.bin2hex(random_bytes(8));
        DB::connection('payment_test_admin')->statement('CREATE DATABASE `'.$name.'`');
        $this->isolatedDatabase = $name;
        config(['database.connections.payment_mysql' => array_replace($configuration, ['database' => $name]), 'database.default' => 'payment_mysql']);
        Artisan::call('migrate', ['--database' => 'payment_mysql', '--no-interaction' => true]);
        Mail::fake();
        Http::preventStrayRequests();
        config(['payment.toyyibpay.secret_key' => 'synthetic-key', 'payment.toyyibpay.category_code' => 'synthetic-category']);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedDatabase !== null && preg_match('/\Asmart_rental_payment_test_[a-f0-9]{16}\z/', $this->isolatedDatabase)) {
                DB::purge('payment_mysql');
                DB::connection('payment_test_admin')->statement('DROP DATABASE `'.$this->isolatedDatabase.'`');
                DB::purge('payment_test_admin');
            }
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('operations')]
    public function test_parallel_mysql_payment_operations_preserve_one_attempt_and_credit(string $operation): void
    {
        $payer = User::factory()->create(['phone' => '0123456789']);
        $profile = $payer->tenantProfile()->create([]);
        $property = Property::factory()->create();
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 1, 'status' => 'approved'])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'customer_id' => $payer->id, 'status' => 'active', 'start_date' => today()->subDay(), 'monthly_rent' => '180.00', 'currency' => 'MYR', 'customer_accepted_at' => now(), 'activated_at' => now()])->save();
        $bill = RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id]);
        $configuration = config('database.connections.payment_mysql');
        $payerId = $payer->id;
        $rentalId = $rental->id;
        $billId = $bill->id;
        $attempt = $operation === 'verify' ? PaymentTransaction::factory()->create(['rental_bill_id' => $billId, 'provider_bill_code' => 'racebill01', 'status' => 'pending']) : null;
        $attemptId = $attempt?->id;
        $reference = $attempt?->transaction_reference;
        $amount = $bill->amount_due;
        $worker = static function () use ($configuration, $payerId, $rentalId, $billId, $operation, $attemptId, $reference, $amount): array {
            config(['database.connections.payment_worker' => $configuration, 'database.default' => 'payment_worker',
                'payment.enabled' => true, 'payment.provider' => 'toyyibpay', 'payment.mode' => 'sandbox', 'payment.currency' => 'myr',
                'payment.toyyibpay.base_url' => 'https://dev.toyyibpay.com', 'payment.toyyibpay.secret_key' => 'synthetic-key', 'payment.toyyibpay.category_code' => 'synthetic-category',
                'payment.toyyibpay.timeout' => 30, 'payment.toyyibpay.connect_timeout' => 10, 'payment.auto_deduction_enabled' => false, 'payment.split_enabled' => false,
                'payment.toyyibpay.callback_url' => null, 'app.url' => 'http://127.0.0.1:8000']);
            DB::purge('payment_worker');
            Http::preventStrayRequests();
            Http::fake(function () use ($operation, $reference, $amount) {
                if (DB::transactionLevel() !== 0) {
                    throw new \RuntimeException('Provider dispatch must run after the claim commits.');
                }
                usleep(250000);

                return Http::response($operation === 'verify' ? [['billpaymentStatus' => '1', 'billpaymentInvoiceNo' => 'syntheticRaceInvoice', 'billpaymentAmount' => $amount, 'billExternalReferenceNo' => $reference, 'billpaymentChannel' => 'FPX B2C']] : [['BillCode' => 'racebill01']]);
            });
            PaymentTransaction::creating(static function (): void {
                usleep(250000);
            });
            Payment::creating(static function (): void {
                usleep(250000);
            });

            try {
                $result = match ($operation) {
                    'verify' => app(PaymentVerificationService::class)->verify($attemptId, true)['status'],
                    'checkout' => app(RentalPaymentCheckoutService::class)->checkout(User::findOrFail($payerId), $rentalId, $billId),
                    default => app(PaymentTransactionService::class)->initiate(User::findOrFail($payerId), $rentalId, $billId)->id,
                };

                return ['result' => $result, 'requests' => count(Http::recorded())];
            } catch (PaymentTransactionException $exception) {
                return ['result' => $exception->classification, 'requests' => count(Http::recorded())];
            }
        };
        $ids = Concurrency::driver('process')->run([$worker, $worker]);
        if ($operation === 'verify') {
            $this->assertEqualsCanonicalizing(['verified', 'already_verified'], array_column($ids, 'result'));
            $this->assertSame(1, Payment::count());
            $this->assertSame(1, ProviderPayment::count());
            $this->assertSame('paid', $bill->fresh()->status);
            $this->assertSame('successful', $attempt->fresh()->status);
            Http::assertNothingSent();

            return;
        }
        if ($operation === 'checkout') {
            $this->assertSame(1, array_sum(array_column($ids, 'requests')));
            $this->assertContains('https://dev.toyyibpay.com/racebill01', array_column($ids, 'result'));
            $this->assertSame('pending', PaymentTransaction::firstOrFail()->status);
        } else {
            $this->assertSame($ids[0], $ids[1]);
        }
        $this->assertSame(1, PaymentTransaction::unresolved()->count());
        $this->assertSame('scheduled', $bill->fresh()->status);
        Http::assertNothingSent();
    }

    public static function operations(): array
    {
        return [['initiate'], ['checkout'], ['verify']];
    }
}
