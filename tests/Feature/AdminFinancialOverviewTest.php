<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentReminderDelivery;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\AdminDashboardService;
use App\Services\AdminRecentActivityService;
use App\Services\Payments\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminFinancialOverviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function bill(string $due = '2026-11-29'): RentalPaymentSchedule
    {
        $tenant = User::factory()->tenant()->create();
        $property = Property::factory()->create();
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $tenant->tenantProfile()->firstOrCreate()->id,
            'status' => 'approved', 'move_in_date' => '2026-10-01', 'duration_months' => 12, 'requested_slots' => 1])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'customer_id' => $tenant->id, 'property_id' => $property->id,
            'status' => 'active', 'currency' => 'MYR', 'monthly_rent' => '360.50', 'start_date' => '2026-10-01',
            'customer_accepted_at' => now(), 'activated_at' => now(), 'occupied_slots' => 1])->save();

        return RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '360.50', 'due_date' => $due]);
    }

    private function verified(RentalPaymentSchedule $bill, bool $allocation = true): PaymentTransaction
    {
        $attempt = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'pending', 'provider_bill_code' => 'synthetic'.$bill->id, 'initiated_at' => now()->subYear(),
            'allocation_snapshot' => $allocation ? ['commission_minor' => 123, 'landlord_minor' => 35927] : null]);
        $this->assertSame('verified', app(PaymentReconciliationService::class)->apply($attempt, [[
            'provider_reference' => 'SYNTHETIC'.$attempt->id, 'provider_status' => '1', 'amount_minor' => 36050,
            'reference_matches' => true, 'channel' => 'FPX B2C',
        ]], 'verified'));

        return $attempt->fresh();
    }

    public function test_verified_totals_use_recorded_allocations_and_payment_dates_without_duplicate_attempts(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Asia/Kuala_Lumpur'));
        $bill = $this->bill();
        $attempt = $this->verified($bill);
        $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Asia/Kuala_Lumpur'));
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'successful', 'paid_at' => now(), 'verified_at' => now()]);
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'failed']);
        $all = app(AdminDashboardService::class)->build('all');
        $recent = app(AdminDashboardService::class)->build('7d');
        $this->assertSame(36050, $all['financial']['gross']);
        $this->assertSame(123, $all['financial']['fees']);
        $this->assertSame(35927, $all['financial']['allocation']);
        $this->assertSame(1, $all['financial']['count']);
        $this->assertSame(0, $recent['financial']['gross']);
        $this->assertSame(36050, array_sum($all['financialOverview']['chart']['payments']));
        $this->assertSame(123, array_sum($all['financialOverview']['chart']['fees']));
        $this->assertSame(1, $all['financialOverview']['verified_current']);
        $this->assertSame(2, (int) $all['financialOverview']['statuses']['successful']);
        $this->assertSame($attempt->allocation_snapshot, $attempt->fresh()->allocation_snapshot);
    }

    public function test_unknown_or_live_environments_are_not_inferred_from_current_config(): void
    {
        $this->freezeTime();
        $bill = $this->bill();
        $this->verified($bill);
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'environment' => 'production', 'status' => 'successful', 'paid_at' => now(), 'verified_at' => now()]);
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'environment' => 'unknown']);
        config(['payment.environment' => 'production']);
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertSame(36050, $data['financial']['gross']);
        $this->assertSame(2, $data['financialOverview']['unsupported_environment_count']);
        $this->assertSame('sandbox', $data['financialOverview']['chart']['environment']);
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.dashboard'))->assertOk()
            ->assertSee('live totals are unavailable')->assertSee('not actual funds received or landlord bank settlements');
    }

    public function test_missing_recorded_allocation_is_unavailable_instead_of_assumed_zero(): void
    {
        $this->freezeTime();
        $this->verified($this->bill(), false);
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertSame(1, $data['financial']['missing_allocations']);
        $this->assertSame([null], $data['financialOverview']['chart']['fees']);
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Recorded service fees unavailable.')->assertSee('Unavailable');
    }

    public function test_bill_balances_keep_partial_payments_and_separate_overdue_today_and_future(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 00:30', 'Asia/Kuala_Lumpur'));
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
        $overdue = $this->bill('2026-11-28');
        $payment = new Payment;
        $payment->forceFill(['rental_id' => $overdue->rental_id, 'user_id' => $overdue->rental->customer_id,
            'payment_type' => 'monthly_rent', 'amount' => '100.25', 'rental_amount' => '100.25', 'total_amount' => '100.25', 'platform_fee' => '0.00', 'currency' => 'MYR',
            'status' => 'paid', 'gateway' => 'legacy_verified', 'gateway_transaction_id' => 'LEGACY-VERIFIED', 'paid_at' => now(),
            'billing_period_start' => $overdue->period_start, 'billing_period_end' => $overdue->period_end])->save();
        $this->bill('2026-11-29');
        $this->bill('2026-12-29');
        $this->bill('2026-11-28')->forceFill(['status' => 'cancelled'])->save();
        $this->verified($this->bill('2026-12-29'));
        $data = app(AdminDashboardService::class)->build('7d');
        $this->assertSame('620.75', $data['outstanding']);
        $this->assertSame(1, $data['overdue']);
        $this->assertSame(26025, $data['financialOverview']['obligations']['overdue_amount']);
        $this->assertSame(36050, $data['financialOverview']['obligations']['upcoming']);
        $this->assertSame($data['financialOverview']['obligations'], app(AdminDashboardService::class)->build('all')['financialOverview']['obligations']);
        $this->assertSame(5, RentalPaymentSchedule::count());

        $url = route('admin.users.show', ['user' => $overdue->rental->customer_id, 'section' => 'bills']);
        $this->actingAs(User::factory()->admin()->create())->get($url)->assertOk()
            ->assertSee('MYR 100.25')->assertSee('MYR 260.25')->assertSee('Overdue (display only)');
        $this->get(route('admin.payments.index', ['period' => 'last_month']))->assertOk()
            ->assertViewHas('d', fn ($report) => $report['financial']['count'] === 0
                && $report['financialOverview']['obligations']['overdue_amount'] === 26025);
        $this->get(route('admin.payments.bills.index', ['balance_state' => 'overdue']))->assertOk()
            ->assertSee('MYR 260.25')->assertViewHas('records', fn ($records) => $records->total() === 1);
        $this->get(route('admin.payments.bills.index', ['balance_state' => 'upcoming']))->assertOk()
            ->assertViewHas('records', fn ($records) => $records->total() === 1);
    }

    public function test_attempt_and_reminder_ledgers_remain_read_only_and_do_not_claim_inbox_delivery(): void
    {
        $this->freezeTime();
        $bill = $this->bill();
        PaymentTransaction::factory()->create(['rental_bill_id' => $this->bill()->id, 'status' => 'pending']);
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'failed']);
        $this->verified($bill);
        foreach ([['gmail', 'pending', null], ['gmail', 'gmail_accepted', now()], ['gmail', 'failed', null], ['in_app', 'in_app_committed', now()]] as $index => [$channel, $status, $at]) {
            PaymentReminderDelivery::factory()->create(['rental_payment_schedule_id' => $bill->id, 'channel' => $channel, 'stage' => 'stage'.$index, 'status' => $status, 'accepted_at' => $at]);
        }
        $before = DB::table('payment_transactions')->orderBy('id')->get();
        Http::fake([]);
        Mail::fake();
        Queue::fake();
        Notification::fake();
        $data = app(AdminDashboardService::class)->build('7d');
        $this->assertSame(1, $data['pending']);
        $this->assertSame(1, $data['financialOverview']['historical_failures']);
        $this->assertSame(['gmail' => 1, 'in_app' => 1], $data['financialOverview']['acknowledged']);
        $this->assertSame(1, $data['financialOverview']['reminders']['gmail']['pending']);
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Gmail API acceptance does not confirm inbox delivery.')
            ->assertSee('Email reminder failures across all dates</dt><dd>1</dd>', false)
            ->assertSee('Historical failures do not mean a bill is still unpaid.');
        $this->assertEquals($before, DB::table('payment_transactions')->orderBy('id')->get());
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }

    public function test_paid_bill_without_credit_requires_review_instead_of_becoming_new_debt(): void
    {
        $this->freezeTime();
        $bill = $this->bill();
        $bill->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertSame(1, $data['financialOverview']['obligations']['inconsistent']);
        $this->assertSame(0, $data['financialOverview']['obligations']['outstanding_count']);
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Complete bill balance totals are unavailable.');
        $this->assertSame('paid', $bill->fresh()->status);
    }

    public function test_recent_activity_uses_recorded_lifecycle_and_reminder_timestamps(): void
    {
        $this->freezeTime();
        $bill = $this->bill();
        $rental = $bill->rental;
        $rental->forceFill(['agreement_created_at' => now()->subHour()])->save();
        $rental->rentalApplication->forceFill(['submitted_at' => now()->subHours(3), 'reviewed_at' => now()->subHours(2)])->save();
        PaymentReminderDelivery::factory()->create(['rental_payment_schedule_id' => $bill->id, 'channel' => 'gmail', 'status' => 'pending']);
        PaymentReminderDelivery::factory()->create(['rental_payment_schedule_id' => $bill->id, 'stage' => 'upcoming_3_days', 'channel' => 'gmail',
            'status' => 'gmail_accepted', 'accepted_at' => now()]);

        $service = app(AdminRecentActivityService::class);
        $events = $service->latest(CarbonImmutable::now())->keyBy('category');
        $this->assertTrue($events['agreement']['at']->equalTo($rental->agreement_created_at));
        $this->assertTrue($events['acceptance']['at']->equalTo($rental->customer_accepted_at));
        $this->assertTrue($events['activation']['at']->equalTo($rental->activated_at));
        $this->assertSame('Payment reminder email accepted by Gmail', $events['gmail']['label']);
        $this->assertCount(1, $service->latest(CarbonImmutable::now())->where('category', 'gmail'));
        $futureEvents = $service->latest(CarbonImmutable::now()->subMinutes(90))->keyBy('category');
        $this->assertTrue($futureEvents['submission']['at']->equalTo($rental->rentalApplication->submitted_at));
        $this->assertTrue($futureEvents['approval']['at']->equalTo($rental->rentalApplication->reviewed_at));
        $this->assertArrayNotHasKey('rejection', $futureEvents);
    }

    public function test_provider_evidence_flagged_for_review_does_not_count_as_verified_volume(): void
    {
        $this->freezeTime();
        $attempt = $this->verified($this->bill());
        DB::table('provider_payments')->where('payment_transaction_id', $attempt->id)->update(['review_reason' => 'contradictory_evidence']);
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertSame(0, $data['financial']['gross']);
        $this->assertSame(0, $data['financialOverview']['verified_current']);
        $this->assertSame(1, $data['financialOverview']['uncredited_successful']);
    }
}
