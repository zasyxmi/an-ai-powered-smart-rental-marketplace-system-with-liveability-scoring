<?php

namespace Tests\Feature;

use App\Exceptions\PaymentTransactionException;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\PaymentTransactionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentTransactionTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['payment.enabled' => true, 'payment.provider' => 'toyyibpay', 'payment.mode' => 'sandbox', 'payment.currency' => 'myr',
            'payment.toyyibpay.base_url' => 'https://dev.toyyibpay.com', 'payment.toyyibpay.secret_key' => 'fake-key', 'payment.toyyibpay.category_code' => 'fake-category',
            'payment.toyyibpay.timeout' => 30, 'payment.toyyibpay.connect_timeout' => 10, 'payment.auto_deduction_enabled' => false, 'payment.split_enabled' => false]);
    }

    private function bill(): RentalPaymentSchedule
    {
        $payer = User::factory()->create();
        $property = Property::factory()->create();
        $profile = $payer->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved', 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 1])->save();
        $rental = Rental::factory()->make(['rental_application_id' => $application->id, 'customer_id' => $payer->id, 'status' => 'active', 'customer_accepted_at' => now(), 'activated_at' => now(), 'currency' => 'MYR']);
        $rental->setRawAttributes(array_intersect_key($rental->getAttributes(), array_flip(Schema::getColumnListing('rentals'))));
        $rental->save();

        return RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '360.50', 'status' => 'unpaid'])->fresh();
    }

    private function initiate(RentalPaymentSchedule $bill): PaymentTransaction
    {
        return app(PaymentTransactionService::class)->initiate($bill->rental->customer, $bill->rental_id, $bill->id);
    }

    public function test_authoritative_bill_amount_is_snapshotted_without_financial_or_occupancy_changes(): void
    {
        $bill = $this->bill();
        $before = $bill->getAttributes();
        $rentalBefore = $bill->rental->getAttributes();
        $property = $bill->rental->property;
        $property->update(['monthly_rent' => '999.00', 'status' => 'inactive']);
        $propertyBefore = $property->fresh()->getAttributes();
        $transaction = $this->initiate($bill);
        $this->assertSame(36050, $transaction->amount_minor);
        $this->assertSame('initiated', $transaction->status);
        $this->assertSame('sandbox', $transaction->environment);
        $this->assertSame('manual', $transaction->payment_source);
        $this->assertTrue(Str::isUlid($transaction->transaction_reference));
        $this->assertTrue($transaction->rentalBill->is($bill));
        $this->assertTrue($transaction->payer->is($bill->rental->customer));
        $this->assertCount(1, $bill->paymentTransactions);
        $this->assertCount(1, $bill->rental->customer->paymentTransactions);
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertSame($rentalBefore, $bill->rental->fresh()->getAttributes());
        $this->assertSame($propertyBefore, $property->fresh()->getAttributes());
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('rental_payment_schedules', 1);
        $this->assertNull($transaction->paid_at);
        $this->assertNull($transaction->verified_at);
        $this->assertNull($transaction->provider_bill_code);
        $metadata = app(PaymentTransactionService::class)->transactionsForBill($transaction->payer, $bill->rental_id, $bill->id)->first();
        $this->assertSame(['reference', 'status', 'amount_minor', 'currency'], array_keys($metadata));
        $this->assertStringNotContainsString('fake-key', json_encode($transaction->getAttributes()));
        Http::assertNothingSent();
    }

    #[DataProvider('unresolvedStatuses')]
    public function test_unresolved_attempts_are_returned_instead_of_retried(string $status): void
    {
        $bill = $this->bill();
        $first = $this->initiate($bill);
        $first->status = $status;
        $first->save();
        $this->assertSame($first->id, $this->initiate($bill)->id);
        $this->assertDatabaseCount('payment_transactions', 1);
        Http::assertNothingSent();
    }

    public static function unresolvedStatuses(): array
    {
        return [['initiated'], ['pending'], ['verification_required']];
    }

    #[DataProvider('terminalStatuses')]
    public function test_confirmed_terminal_attempts_allow_new_attempts_without_losing_history(string $status): void
    {
        $bill = $this->bill();
        $first = $this->initiate($bill);
        $first->status = $status;
        $first->save();
        $next = $this->initiate($bill);
        $this->assertNotSame($first->id, $next->id);
        $this->assertSame($status, $first->fresh()->status);
        $this->assertSame('unpaid', $bill->fresh()->status);
        $this->assertDatabaseCount('payment_transactions', 2);
    }

    public static function terminalStatuses(): array
    {
        return [['failed'], ['cancelled']];
    }

    #[DataProvider('invalidBills')]
    public function test_ineligible_bills_are_rejected_without_attempts(string $field, mixed $value): void
    {
        $bill = $this->bill();
        $bill->forceFill([$field => $value])->save();
        try {
            $this->initiate($bill);
            $this->fail('An ineligible bill was accepted.');
        } catch (PaymentTransactionException) {
            $this->assertDatabaseCount('payment_transactions', 0);
            Http::assertNothingSent();
        }
    }

    public static function invalidBills(): array
    {
        return [['status', 'paid'], ['status', 'cancelled'], ['amount_due', '0.00'], ['amount_due', '-1.00'], ['currency', 'USD'], ['due_date', '2000-01-01']];
    }

    public function test_cross_customer_wrong_tenancy_and_missing_bill_are_rejected(): void
    {
        $bill = $this->bill();
        $this->expectException(ModelNotFoundException::class);
        app(PaymentTransactionService::class)->initiate(User::factory()->create(), $bill->rental_id, $bill->id);
    }

    public function test_wrong_bill_scope_does_not_leak_another_tenancy(): void
    {
        $bill = $this->bill();
        $this->expectException(ModelNotFoundException::class);
        app(PaymentTransactionService::class)->initiate($bill->rental->customer, $bill->rental_id, 999999);
    }

    public function test_disabled_payment_configuration_creates_no_attempt(): void
    {
        $bill = $this->bill();
        config(['payment.enabled' => false]);
        $this->expectException(PaymentTransactionException::class);
        $this->initiate($bill);
    }

    public function test_database_unique_constraint_rejects_duplicate_unresolved_attempt_even_without_service(): void
    {
        $bill = $this->bill();
        $this->initiate($bill);
        $this->expectException(QueryException::class);
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'payer_id' => $bill->rental->customer_id]);
    }

    public function test_amount_and_ownership_cannot_be_reassigned(): void
    {
        $transaction = $this->initiate($this->bill());
        $transaction->amount_minor = 1;
        $this->expectException(\LogicException::class);
        $transaction->save();
    }

    public function test_foreign_keys_restrict_deleting_bill_with_audit_history(): void
    {
        $bill = $this->bill();
        $this->initiate($bill);
        $this->expectException(QueryException::class);
        DB::table('rental_payment_schedules')->where('id', $bill->id)->delete();
    }

    public function test_scoped_provider_bill_codes_allow_overlap_between_environments(): void
    {
        $bill = $this->bill();
        $first = $this->initiate($bill);
        $first->forceFill(['status' => 'failed', 'provider_bill_code' => 'synthetic-bill'])->save();
        $second = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'payer_id' => $first->payer_id, 'status' => 'failed', 'environment' => 'production', 'provider_bill_code' => 'synthetic-bill']);
        $this->assertNotSame($first->id, $second->id);
        $this->expectException(QueryException::class);
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'payer_id' => $first->payer_id, 'status' => 'failed', 'provider_bill_code' => 'synthetic-bill']);
    }

    public function test_reference_collision_is_retried_with_a_new_server_reference(): void
    {
        $first = $this->initiate($this->bill());
        $bill = $this->bill();
        $next = (string) Str::ulid();
        Str::createUlidsUsingSequence([$first->transaction_reference, $next]);
        try {
            $this->assertSame($next, $this->initiate($bill)->transaction_reference);
        } finally {
            Str::createUlidsUsing(null);
        }
        $this->assertDatabaseCount('payment_transactions', 2);
    }

    public function test_unique_reference_and_payer_foreign_key_are_database_enforced(): void
    {
        $bill = $this->bill();
        $transaction = $this->initiate($bill);
        $transaction->status = 'failed';
        $transaction->save();
        $this->expectException(QueryException::class);
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'transaction_reference' => $transaction->transaction_reference, 'status' => 'failed']);
    }

    public function test_payer_deletion_is_restricted_by_financial_history(): void
    {
        $transaction = $this->initiate($this->bill());
        $this->expectException(QueryException::class);
        DB::table('users')->where('id', $transaction->payer_id)->delete();
    }

    public function test_bill_identity_and_amount_cannot_change_after_initiation(): void
    {
        $bill = $this->bill();
        $this->initiate($bill);
        $bill->amount_due = '1.00';
        $this->expectException(\LogicException::class);
        $bill->save();
    }

    public function test_pending_successful_evidence_blocks_new_normal_attempt_and_raw_provider_fields_are_hidden(): void
    {
        $bill = $this->bill();
        $transaction = $this->initiate($bill);
        $transaction->forceFill(['status' => 'successful', 'provider_bill_code' => 'hidden-bill', 'provider_transaction_id' => 'hidden-provider-reference'])->save();
        $this->assertArrayNotHasKey('provider_bill_code', $transaction->toArray());
        $this->assertArrayNotHasKey('provider_transaction_id', $transaction->toArray());
        $this->assertSame('unpaid', $bill->fresh()->status);
        $this->expectException(PaymentTransactionException::class);
        $this->initiate($bill);
    }

    public function test_unaccepted_tenancy_is_not_a_payable_obligation(): void
    {
        $bill = $this->bill();
        DB::table('rentals')->where('id', $bill->rental_id)->update(['status' => 'awaiting_acceptance', 'customer_accepted_at' => null, 'activated_at' => null]);
        $this->expectException(PaymentTransactionException::class);
        $this->initiate($bill);
    }

    public function test_invalid_bill_foreign_key_is_rejected(): void
    {
        $payer = User::factory()->create();
        $this->expectException(QueryException::class);
        DB::table('payment_transactions')->insert(['rental_bill_id' => 999999, 'payer_id' => $payer->id, 'amount_minor' => 18000, 'transaction_reference' => (string) Str::ulid(), 'initiated_at' => now()]);
    }

    public function test_financial_records_cannot_be_mass_assigned(): void
    {
        $transaction = new PaymentTransaction;
        $this->expectException(MassAssignmentException::class);
        $transaction->fill(['amount_minor' => 1, 'payer_id' => 999, 'status' => 'successful']);
    }

    public function test_mysql_migration_compiles_without_connecting_to_any_mysql_server(): void
    {
        $connection = new MySqlConnection(static fn () => throw new \LogicException('No MySQL connection is permitted in this compilation test.'), 'payment_schema_test_only', '', ['driver' => 'mysql', 'version' => '8.0.36', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']);
        $original = Schema::getFacadeRoot();
        Schema::swap($connection->getSchemaBuilder());
        try {
            $queries = $connection->pretend(static fn () => (require database_path('migrations/2026_11_20_164044_create_payment_transactions_table.php'))->up());
        } finally {
            Schema::swap($original);
        }
        $sql = strtolower(implode("\n", array_column($queries, 'query')));
        $this->assertStringContainsString('stored', $sql);
        $this->assertStringContainsString('case when status in', $sql);
        $this->assertStringContainsString('pt_unresolved_bill_unique', $sql);
        $this->assertStringContainsString('on delete restrict', $sql);
        $this->assertStringContainsString('bigint unsigned', $sql);
        $this->assertStringContainsString('innodb', $sql);
    }

    public function test_failure_after_insert_rolls_back_the_whole_attempt(): void
    {
        $bill = $this->bill();
        Event::listen('eloquent.created: '.PaymentTransaction::class, static function (): void {
            throw new \RuntimeException('Synthetic insert failure');
        });
        try {
            $this->initiate($bill);
            $this->fail('Creation should have failed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic insert failure', $exception->getMessage());
            $this->assertDatabaseCount('payment_transactions', 0);
            $this->assertSame('unpaid', $bill->fresh()->status);
        } finally {
            Event::forget('eloquent.created: '.PaymentTransaction::class);
        }
    }

    public function test_history_cannot_be_read_by_another_customer(): void
    {
        $bill = $this->bill();
        $this->initiate($bill);
        $this->expectException(ModelNotFoundException::class);
        app(PaymentTransactionService::class)->transactionsForBill(User::factory()->create(), $bill->rental_id, $bill->id);
    }

    public function test_landlord_cannot_initiate_an_attempt(): void
    {
        $bill = $this->bill();
        $this->expectException(AuthorizationException::class);
        app(PaymentTransactionService::class)->initiate(User::factory()->landlord()->create(), $bill->rental_id, $bill->id);
    }

    #[DataProvider('invalidMinorAmounts')]
    public function test_model_rejects_non_integer_or_overflowing_minor_snapshots(mixed $amount): void
    {
        $bill = $this->bill();
        $this->expectException(\LogicException::class);
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'amount_minor' => $amount]);
    }

    public static function invalidMinorAmounts(): array
    {
        return [[1.5], [0], [-1], ['99999999999999999999999']];
    }
}
