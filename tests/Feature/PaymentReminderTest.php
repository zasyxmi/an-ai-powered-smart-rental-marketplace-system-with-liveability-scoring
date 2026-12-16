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
use App\Notifications\RentalPaymentDueReminder;
use App\Services\GmailApiService;
use App\Services\PaymentReminderEligibility;
use App\Services\PaymentReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentReminderTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-26T10:00:00+08:00'));
        config(['app.url' => 'http://127.0.0.1:8000', 'payment_reminders.enabled' => true, 'payment_reminders.in_app_enabled' => true,
            'payment_reminders.email_enabled' => false, 'gmail.enabled' => false, 'queue.connections.database.connection' => null]);
    }

    private function bill(string $due = '2026-11-26', string $amount = '460.00'): RentalPaymentSchedule
    {
        $tenant = User::factory()->create(['email' => 'tenant'.fake()->unique()->numberBetween(1, 999999).'@example.test']);
        $profile = $tenant->tenantProfile()->create([]);
        $property = Property::factory()->create(['title' => 'Bilik Selesa', 'total_slots' => 4, 'pricing_type' => 'per_pax', 'monthly_rent' => '230.00']);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved',
            'move_in_date' => '2026-01-01', 'duration_months' => 12, 'requested_slots' => 2])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id, 'landlord_id' => $property->landlordProfile->user_id,
            'customer_id' => $tenant->id, 'status' => 'active', 'customer_accepted_at' => now(), 'activated_at' => now(), 'currency' => 'MYR',
            'monthly_rent' => $amount, 'start_date' => '2026-01-01', 'occupied_slots' => 2])->save();

        return RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => $amount, 'due_date' => $due, 'status' => 'scheduled'])->fresh();
    }

    private function gmail(): void
    {
        config(['payment_reminders.email_enabled' => true, 'gmail' => ['enabled' => true, 'sender_email' => 'sender@example.test',
            'client_id' => 'synthetic-client', 'client_secret' => 'synthetic-secret', 'refresh_token' => 'synthetic-refresh', 'timeout' => 20]]);
    }

    private function queued(RentalPaymentSchedule $bill): PaymentReminderDelivery
    {
        $this->gmail();
        app(PaymentReminderService::class)->dispatch(false, $bill->id, 'gmail');

        return PaymentReminderDelivery::where('channel', 'gmail')->where('rental_payment_schedule_id', $bill->id)->firstOrFail();
    }

    private function token(): array
    {
        return ['access_token' => 'synthetic-access', 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => GmailApiService::SCOPE];
    }

    #[DataProvider('stages')]
    public function test_calendar_stages_and_authoritative_amount_are_used(string $now, string $due, ?string $stage): void
    {
        $this->travelTo(CarbonImmutable::parse($now));
        $bill = $this->bill($due);
        $this->assertSame($stage, app(PaymentReminderEligibility::class)->stage($due));
        app(PaymentReminderService::class)->dispatch(false, $bill->id);
        $this->assertDatabaseCount('notifications', $stage ? 1 : 0);
        if ($stage) {
            $data = $bill->rental->customer->notifications()->firstOrFail()->data;
            $this->assertSame($stage, $data['stage']);
            $this->assertSame('MYR 460.00', $data['amount']);
        }
        Http::assertNothingSent();
    }

    public static function stages(): array
    {
        return [['2026-11-26T10:00:00+08:00', '2026-11-29', 'upcoming_3_days'], ['2026-11-26T10:00:00+08:00', '2026-11-26', 'due_today'],
            ['2026-11-26T10:00:00+08:00', '2026-11-25', 'overdue_1_day'], ['2026-11-26T10:00:00+08:00', '2026-11-27', null],
            ['2028-02-26T16:00:00Z', '2028-03-01', 'upcoming_3_days'], ['2028-02-28T16:00:00Z', '2028-02-29', 'due_today'],
            ['2028-02-29T16:00:00Z', '2028-02-29', 'overdue_1_day'], ['2026-12-29T09:00:00+08:00', '2027-01-01', 'upcoming_3_days'],
            ['2026-11-25T15:59:59Z', '2026-11-26', null], ['2026-11-25T16:00:00Z', '2026-11-26', 'due_today']];
    }

    public function test_repeated_dispatch_commits_one_database_notification_and_one_atomic_email_job_per_channel(): void
    {
        $bill = $this->bill();
        $this->gmail();
        $before = $bill->getAttributes();
        $rentalBefore = $bill->rental->getAttributes();
        $propertyBefore = $bill->rental->property->fresh()->getAttributes();
        $service = app(PaymentReminderService::class);
        $first = $service->dispatch();
        $second = $service->dispatch();
        $this->assertSame(1, $first['in_app_committed']);
        $this->assertSame(2, $first['eligible']);
        $this->assertSame(1, $first['gmail_queued']);
        $this->assertSame(2, $second['duplicates']);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('payment_reminder_deliveries', 2);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('rental_payment_schedules', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertSame($rentalBefore, $bill->rental->fresh()->getAttributes());
        $this->assertSame($propertyBefore, $bill->rental->property->fresh()->getAttributes());
        $data = $bill->rental->customer->notifications()->firstOrFail()->data;
        $this->assertSame(['notification_type', 'bill_id', 'stage', 'due_date', 'amount', 'message', 'url', 'created_at'], array_keys($data));
        $job = DB::table('jobs')->first()->payload;
        $this->assertStringNotContainsString($bill->rental->customer->email, $job);
        $this->assertStringNotContainsString('synthetic-refresh', $job);
        Http::assertNothingSent();
    }

    public function test_ledger_unique_key_prevents_an_overlapping_duplicate_insert(): void
    {
        $bill = $this->bill();
        app(PaymentReminderService::class)->dispatch();
        $row = PaymentReminderDelivery::firstOrFail()->getAttributes();
        unset($row['id']);
        $row['notification_id'] = (string) Str::uuid();
        $this->expectException(QueryException::class);
        DB::table('payment_reminder_deliveries')->insert($row);
    }

    #[DataProvider('ineligible')]
    public function test_invalid_or_paid_obligations_are_suppressed_without_financial_changes(string $kind): void
    {
        $bill = $this->bill($kind === 'outside' ? '2026-12-10' : '2026-11-26', $kind === 'zero' ? '0.00' : '460.00');
        if ($kind === 'paid') {
            $bill->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        }
        if ($kind === 'cancelled') {
            $bill->forceFill(['status' => 'cancelled'])->save();
        }
        if ($kind === 'invalid_currency') {
            $bill->forceFill(['currency' => 'USD'])->save();
        }
        if ($kind === 'invalid_period') {
            $bill->forceFill(['period_end' => '2025-01-01'])->save();
        }
        if ($kind === 'inactive') {
            $bill->rental->forceFill(['status' => 'declined'])->save();
        }
        if ($kind === 'missing_tenant') {
            Rental::whereKey($bill->rental_id)->update(['customer_id' => null]);
        }
        if ($kind === 'suspended_tenant') {
            $bill->rental->customer->forceFill(['account_status' => 'suspended'])->save();
        }
        if ($kind === 'verified_attempt') {
            PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'successful', 'verified_at' => now()]);
        }
        $before = $bill->fresh()->getAttributes();
        app(PaymentReminderService::class)->dispatch();
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('payment_reminder_deliveries', 0);
        $this->assertSame($before, $bill->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    public static function ineligible(): array
    {
        return [['paid'], ['cancelled'], ['inactive'], ['missing_tenant'], ['suspended_tenant'], ['zero'], ['outside'], ['verified_attempt'], ['invalid_currency'], ['invalid_period']];
    }

    public function test_pending_provider_payment_uses_unconfirmed_wording_and_no_new_payment_operation(): void
    {
        $bill = $this->bill();
        PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'verification_required']);
        app(PaymentReminderService::class)->dispatch();
        $message = $bill->rental->customer->notifications()->firstOrFail()->data['message'];
        $this->assertStringContainsString('not yet confirmed', $message);
        $this->assertStringNotContainsString('failed', $message);
        $this->assertDatabaseCount('payment_transactions', 1);
        Http::assertNothingSent();
    }

    public function test_dry_run_and_feature_flags_have_no_side_effects(): void
    {
        $bill = $this->bill();
        $this->gmail();
        $this->artisan('payment-reminders:dispatch', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('payment_reminder_deliveries', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
        config(['payment_reminders.enabled' => false]);
        $this->artisan('payment-reminders:dispatch')->assertSuccessful();
        $this->assertDatabaseCount('payment_reminder_deliveries', 0);
        Http::assertNothingSent();
    }

    public function test_dry_run_with_missing_ledger_reports_provisional_eligibility_without_writes(): void
    {
        $bill = $this->bill();
        $before = $bill->getAttributes();
        Schema::shouldReceive('hasTable')->with('payment_reminder_deliveries')->once()->andReturn(false);
        Bus::fake();
        Notification::fake();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->artisan('payment-reminders:dispatch', ['--dry-run' => true])
            ->expectsOutputToContain('"eligible":1,"in_app_committed":0,"gmail_queued":0,"duplicates":0,"ineligible":0,"errors":0,"gmail_disabled":true,"ledger_available":false,"deduplication_checked":false')
            ->expectsOutputToContain('duplicates cannot be checked')->assertSuccessful();

        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete|create|alter|drop|replace)\b/i', $sql);
            $this->assertStringNotContainsString('payment_reminder_deliveries', $sql);
        }
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
        Bus::assertNothingDispatched();
        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_write_dispatch_fails_closed_without_a_ledger(): void
    {
        $this->bill();
        Schema::shouldReceive('hasTable')->with('payment_reminder_deliveries')->once()->andReturn(false);

        $result = app(PaymentReminderService::class)->dispatch();

        $this->assertSame(1, $result['errors']);
        $this->assertSame(['reminder_ledger_missing' => 1], $result['error_reasons']);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('payment_reminder_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    #[DataProvider('dryRunDates')]
    public function test_dry_run_preserves_the_three_calendar_windows(string $due, int $scanned): void
    {
        $this->bill($due);

        $result = app(PaymentReminderService::class)->dispatch(true);

        $this->assertSame($scanned, $result['scanned']);
        $this->assertSame($scanned, $result['eligible']);
        $this->assertSame(0, $result['errors']);
        $this->assertTrue($result['gmail_disabled']);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('payment_reminder_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public static function dryRunDates(): array
    {
        return [['2026-11-29', 1], ['2026-11-26', 1], ['2026-11-25', 1], ['2026-11-27', 0], ['2026-11-24', 0]];
    }

    #[DataProvider('invalidDryRunData')]
    public function test_dry_run_reports_invalid_data_as_ineligible_not_an_exception(string $field, string $value, string $reason): void
    {
        $bill = $this->bill();
        $bill->forceFill([$field => $value])->save();

        $result = app(PaymentReminderService::class)->dispatch(true);

        $this->assertSame(1, $result['ineligible']);
        $this->assertSame([$reason => 1], $result['ineligible_reasons']);
        $this->assertSame(0, $result['errors']);
        $this->assertDatabaseCount('notifications', 0);
        Http::assertNothingSent();
    }

    public static function invalidDryRunData(): array
    {
        return [['currency', 'USD', 'invalid_currency'], ['amount_due', '-1.00', 'invalid_bill_amount'], ['period_end', '2000-01-01', 'invalid_bill_period']];
    }

    public function test_window_expiring_after_candidate_selection_is_ineligible_not_a_type_error(): void
    {
        $this->bill();
        $this->partialMock(PaymentReminderEligibility::class, function ($mock): void {
            $mock->shouldReceive('stage')->once()->andReturn(null);
        });

        $result = app(PaymentReminderService::class)->dispatch(true);

        $this->assertSame(1, $result['ineligible']);
        $this->assertSame(['outside_reminder_window' => 1], $result['ineligible_reasons']);
        $this->assertSame(0, $result['errors']);
        $this->assertDatabaseCount('payment_reminder_deliveries', 0);
        Http::assertNothingSent();
    }

    public function test_actual_dry_run_exception_has_privacy_safe_diagnostics(): void
    {
        $this->bill();
        $this->mock(PaymentReminderEligibility::class, function ($mock): void {
            $mock->shouldReceive('today')->andReturn(CarbonImmutable::parse('2026-11-26', 'Asia/Kuala_Lumpur'));
            $mock->shouldReceive('stage')->andReturn('due_today');
            $mock->shouldReceive('inspect')->once()->andThrow(new \RuntimeException('SECRET synthetic payload tenant@example.test'));
        });
        Log::shouldReceive('warning')->once()->with('payment_reminders.dispatch_failed',
            ['dry_run' => true, 'channel' => 'in_app', 'stage' => 'due_today', 'reason' => 'unexpected_exception']);

        $result = app(PaymentReminderService::class)->dispatch(true);

        $this->assertSame(1, $result['errors']);
        $this->assertSame(['unexpected_exception' => 1], $result['error_reasons']);
        $this->assertStringNotContainsString('SECRET', json_encode($result));
        $this->assertStringNotContainsString('tenant@example.test', json_encode($result));
        $this->assertDatabaseCount('payment_reminder_deliveries', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public function test_invalid_email_only_blocks_email_and_keeps_in_app_channel_independent(): void
    {
        $bill = $this->bill();
        $this->gmail();
        $bill->rental->customer->forceFill(['email' => 'invalid-address'])->save();
        $result = app(PaymentReminderService::class)->dispatch();
        $this->assertSame(1, $result['in_app_committed']);
        $this->assertSame(0, $result['gmail_queued']);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public function test_queued_gmail_is_suppressed_if_bill_is_settled_before_processing(): void
    {
        $bill = $this->bill();
        $delivery = $this->queued($bill);
        // Synthetic paid-state fixture; only reconciliation changes production financial records.
        $bill->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        $this->assertSame('suppressed', app(PaymentReminderService::class)->deliver($delivery->id));
        $this->assertSame('bill_settled', $delivery->fresh()->reason_code);
        Http::assertNothingSent();
    }

    public function test_final_recheck_after_oauth_suppresses_email_if_payment_was_verified(): void
    {
        $bill = $this->bill();
        $delivery = $this->queued($bill);
        Http::fake([GmailApiService::TOKEN_ENDPOINT => function () use ($bill) {
            $bill->forceFill(['status' => 'paid', 'paid_at' => now()])->save();

            return Http::response($this->token());
        }]);
        $this->assertSame('suppressed', app(PaymentReminderService::class)->deliver($delivery->id));
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => $request->url() === GmailApiService::SEND_ENDPOINT);
    }

    public function test_gmail_acceptance_is_recorded_once_and_does_not_change_bill_or_in_app_notification(): void
    {
        $bill = $this->bill();
        $this->gmail();
        app(PaymentReminderService::class)->dispatch();
        $delivery = PaymentReminderDelivery::where('channel', 'gmail')->firstOrFail();
        $before = $bill->getAttributes();
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::response($this->token()), GmailApiService::SEND_ENDPOINT => Http::response(['id' => 'syntheticAccepted01'])]);
        $service = app(PaymentReminderService::class);
        $this->assertSame('gmail_accepted', $service->deliver($delivery->id));
        $this->assertSame('gmail_accepted', $service->deliver($delivery->id));
        $this->assertNotNull($delivery->fresh()->accepted_at);
        $this->assertSame(1, $delivery->fresh()->attempts);
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_transactions', 0);
        Http::assertSentCount(2);
    }

    public function test_ambiguous_send_timeout_is_not_retried_by_a_second_worker_or_scheduler(): void
    {
        $bill = $this->bill();
        $delivery = $this->queued($bill);
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::response($this->token()), GmailApiService::SEND_ENDPOINT => Http::failedConnection('Synthetic timeout')]);
        $service = app(PaymentReminderService::class);
        $this->assertSame('uncertain', $service->deliver($delivery->id));
        $this->assertSame('uncertain', $service->deliver($delivery->id));
        $this->assertSame(1, $service->dispatch(false, $bill->id, 'gmail')['duplicates']);
        Http::assertSentCount(2);
    }

    public function test_rejected_rate_limit_retries_are_bounded_and_recheck_payment_each_time(): void
    {
        $bill = $this->bill();
        $delivery = $this->queued($bill);
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::response($this->token()), GmailApiService::SEND_ENDPOINT => Http::response('', 429)]);
        $service = app(PaymentReminderService::class);
        $this->assertSame('retryable', $service->deliver($delivery->id));
        $this->assertSame('retryable', $service->deliver($delivery->id));
        $this->assertSame('failed', $service->deliver($delivery->id));
        $this->assertSame('failed', $service->deliver($delivery->id));
        $this->assertSame(3, $delivery->fresh()->attempts);
        Http::assertSentCount(6);
    }

    public function test_overlapping_worker_cannot_claim_processing_delivery(): void
    {
        $bill = $this->bill();
        $delivery = $this->queued($bill);
        Http::fake([GmailApiService::TOKEN_ENDPOINT => function () use ($delivery) {
            $this->assertSame('processing', app(PaymentReminderService::class)->deliver($delivery->id));

            return Http::response($this->token());
        }, GmailApiService::SEND_ENDPOINT => Http::response(['id' => 'syntheticOverlap'])]);
        $this->assertSame('gmail_accepted', app(PaymentReminderService::class)->deliver($delivery->id));
        $this->assertSame(1, $delivery->fresh()->attempts);
        Http::assertSentCount(2);
    }

    public function test_expired_stage_and_stale_interrupted_send_are_not_resent(): void
    {
        $bill = $this->bill();
        $delivery = $this->queued($bill);
        $this->travel(1)->days();
        $this->assertSame('suppressed', app(PaymentReminderService::class)->deliver($delivery->id));
        $bill2 = $this->bill('2026-11-27');
        $stale = PaymentReminderDelivery::factory()->create(['rental_payment_schedule_id' => $bill2->id, 'status' => 'processing',
            'processing_started_at' => now()->subMinutes(3), 'send_started_at' => now()->subMinutes(3)]);
        $this->assertSame('uncertain', app(PaymentReminderService::class)->deliver($stale->id));
        Http::assertNothingSent();
    }

    public function test_tenant_notification_bell_list_read_and_server_authorized_bill_navigation(): void
    {
        $bill = $this->bill();
        app(PaymentReminderService::class)->dispatch();
        $tenant = $bill->rental->customer;
        $notification = $tenant->notifications()->firstOrFail();
        $notification->data = array_replace($notification->data, ['url' => 'https://evil.test']);
        $notification->save();
        $this->actingAs($tenant)->get(route('tenant.payment-notifications.index'))->assertOk()->assertSee('Payment reminders')->assertSee('Unread')->assertSee('MYR 460.00');
        $this->patch(route('tenant.payment-notifications.read', $notification->id), ['open' => '1', 'url' => 'https://evil.test'])->assertRedirect(route('tenant.bills.show', ['tenancy' => $bill->rental_id, 'bill' => $bill->id], false));
        $this->assertNotNull($notification->fresh()->read_at);
        $this->patchJson(route('tenant.payment-notifications.read', $notification->id))->assertOk()->assertJson(['read' => true]);
        Http::assertNothingSent();
    }

    public function test_notification_access_is_isolated_by_role_owner_and_csrf(): void
    {
        $bill = $this->bill();
        app(PaymentReminderService::class)->dispatch();
        $notification = $bill->rental->customer->notifications()->firstOrFail();
        $this->get(route('tenant.payment-notifications.index'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->patch(route('tenant.payment-notifications.read', $notification->id))->assertNotFound();
        $this->actingAs($bill->rental->landlord)->get(route('tenant.payment-notifications.index'))->assertForbidden();
        $this->actingAs($bill->rental->customer);
        $this->app['env'] = 'local';
        $this->patch(route('tenant.payment-notifications.read', $notification->id))->assertStatus(419);
        $this->assertNull($notification->fresh()->read_at);
        Http::assertNothingSent();
    }

    public function test_empty_state_pagination_and_no_cross_tenant_notification_content(): void
    {
        $bill = $this->bill();
        $this->actingAs($bill->rental->customer)->get(route('tenant.payment-notifications.index'))->assertOk()->assertSee('You have no payment reminders.');
        $other = $this->bill();
        app(PaymentReminderService::class)->dispatch(false, $other->id);
        $this->get(route('tenant.payment-notifications.index'))->assertDontSee('MYR 460.00');
        $this->assertSame(1, $other->rental->customer->notifications()->count());
    }

    public function test_delivery_diagnostic_is_read_only_and_does_not_resend_uncertain_records(): void
    {
        $bill = $this->bill();
        $delivery = $this->queued($bill);
        app()->detectEnvironment(fn () => 'local');
        $before = $delivery->getAttributes();
        $this->artisan('payment-reminders:delivery', ['id' => $delivery->id])->assertSuccessful();
        $this->assertSame($before, $delivery->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    public function test_scheduler_registers_only_the_existing_bill_reminder_command_at_kl_daily_time(): void
    {
        $events = collect(Schedule::events())->filter(fn ($event) => str_contains($event->command ?? '', 'payment-reminders:dispatch'));
        $this->assertCount(1, $events);
        $this->assertSame('0 9 * * *', $events->first()->expression);
        $this->assertSame('Asia/Kuala_Lumpur', $events->first()->timezone);
        $this->assertTrue($events->first()->withoutOverlapping);
        Http::assertNothingSent();
    }

    public function test_notification_list_paginates_and_navbar_is_bounded_to_recent_five(): void
    {
        $bill = $this->bill();
        $tenant = $bill->rental->customer;
        for ($i = 0; $i < 16; $i++) {
            $tenant->notifyNow(new RentalPaymentDueReminder(['bill_id' => $bill->id, 'stage' => 'due_today', 'due_date' => '2026-11-26',
                'currency' => 'MYR', 'amount' => '460.00', 'message' => 'Synthetic reminder '.$i, 'url' => '/ignored', 'created_at' => now()->toIso8601String()]));
        }
        $response = $this->actingAs($tenant)->get(route('tenant.payment-notifications.index'))->assertOk();
        $this->assertCount(15, $response->viewData('notifications'));
        $response->assertSee('16<span class="visually-hidden"> unread', false);
        $this->assertSame(5, substr_count($response->getContent(), 'View rental bill</button>'));
        $this->get(route('tenant.payment-notifications.index', ['page' => 2]))->assertOk()->assertViewHas('notifications', fn ($items) => $items->count() === 1);
        Http::assertNothingSent();
    }

    public function test_gmail_missing_credentials_does_not_destroy_in_app_success_or_use_smtp(): void
    {
        $bill = $this->bill();
        $this->gmail();
        config(['gmail.refresh_token' => null]);
        app(PaymentReminderService::class)->dispatch();
        $delivery = PaymentReminderDelivery::where('channel', 'gmail')->firstOrFail();
        $this->assertSame('failed', app(PaymentReminderService::class)->deliver($delivery->id));
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame('in_app_committed', PaymentReminderDelivery::where('channel', 'in_app')->firstOrFail()->status);
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_queue_job_releases_explicit_rate_limit_with_bounded_backoff(): void
    {
        $bill = $this->bill();
        $delivery = $this->queued($bill);
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::response($this->token()), GmailApiService::SEND_ENDPOINT => Http::response('', 429)]);
        $job = (new SendRentalPaymentReminder($delivery->id))->withFakeQueueInteractions();
        $job->handle(app(PaymentReminderService::class));
        $job->assertReleased(60);
        $this->assertSame(3, $job->tries);
        $this->assertSame(60, $job->timeout);
        $this->assertSame('retryable', $delivery->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_manual_single_delivery_requires_confirmation_and_never_retries_uncertain_state(): void
    {
        $bill = $this->bill();
        $delivery = $this->queued($bill);
        app()->detectEnvironment(fn () => 'local');
        $this->artisan('payment-reminders:delivery', ['id' => $delivery->id, '--send' => true])
            ->expectsConfirmation('Process this one Gmail reminder? This may send a real email to its authorized tenant.', 'no')->assertFailed();
        $delivery->forceFill(['status' => 'uncertain', 'send_started_at' => now()])->save();
        $this->artisan('payment-reminders:delivery', ['id' => $delivery->id, '--send' => true])
            ->expectsConfirmation('Process this one Gmail reminder? This may send a real email to its authorized tenant.', 'yes')->assertSuccessful();
        $this->assertSame('uncertain', $delivery->fresh()->status);
        Http::assertNothingSent();
    }
}
