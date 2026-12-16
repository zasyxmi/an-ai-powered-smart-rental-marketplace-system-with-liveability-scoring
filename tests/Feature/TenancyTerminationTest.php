<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCurrentAccountSession;
use App\Jobs\SendTenancyTerminationEmail;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\ProviderPayment;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\TenancyTermination;
use App\Models\User;
use App\Services\GmailApiService;
use App\Services\Payments\PaymentReconciliationService;
use App\Services\RentalBillSummaryService;
use App\Services\TenancyAgreementService;
use App\Services\TenancyTerminationService;
use App\Services\TenancyTerminationSettlement;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TenancyTerminationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Asia/Kuala_Lumpur'));
        config(['gmail.enabled' => false]);
        Mail::fake();
        Http::fake([]);
    }

    public function test_routes_scope_proposals_and_require_explicit_agreement(): void
    {
        $rental = $this->rental();
        $tenant = $rental->customer;
        $landlord = $rental->landlord;
        $endpoint = route('tenant.terminations.store', $rental);
        $details = route('tenant.terminations.index', $rental);
        $this->get($details)->assertRedirect(route('login'));
        $this->signIn(User::factory()->tenant()->create());
        $this->get($details)->assertNotFound();
        $this->postJson($endpoint, [])->assertNotFound();

        $this->signIn($tenant);
        $this->get($details)->assertOk()->assertSee('Start a termination proposal');
        $input = ['type' => 'tenant_early', 'date' => '2026-12-20', 'reason' => 'Moving to a different city'];
        $this->postJson($endpoint, $input)->assertUnprocessable();
        $this->post($endpoint, $input + ['agree' => 1])->assertRedirect();
        $record = TenancyTermination::query()->sole();
        $this->postJson($endpoint, $input + ['agree' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('tenancy_terminations', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame('active', $rental->fresh()->status);
        $this->assertSame('pending_review', $record->status);

        $this->signIn(User::factory()->landlord()->create());
        $url = route('landlord.terminations.show', [$rental, $record]);
        $this->get($url)->assertNotFound();
        $this->postJson($url, ['action' => 'accept', 'revision' => 1, 'agree' => 1])->assertNotFound();
        $this->signIn($landlord);
        $this->get($url)->assertOk()->assertSee('Accept proposed terms');
        $this->post($url, ['action' => 'reject', 'revision' => 1, 'reason' => 'Existing handover details need clarification'])->assertRedirect($url);
        $this->assertSame('rejected', $record->fresh()->status);
        $this->assertSame('active', $rental->fresh()->status);
        $this->signIn(User::factory()->admin()->create());
        $this->get(route('admin.terminations.index'))->assertOk()->assertSee('Tenancy Terminations');
        $this->get(route('admin.terminations.show', $record))->assertOk()->assertDontSee('Accept proposed terms');
        $this->postJson(route('admin.terminations.show', $record), ['action' => 'finalize'])->assertStatus(405);
        Http::assertNothingSent();
    }

    public function test_finalization_releases_exact_slots_and_retains_incurred_and_pending_bills(): void
    {
        $rental = $this->rental();
        $other = $this->rental(property: $rental->property, slots: 1);
        $this->application($rental->property, User::factory()->tenant()->create()->tenantProfile()->create([])->id, 1);
        $rental->property->forceFill(['moderation_hidden_at' => now()])->save();
        $incurred = $this->bill($rental, 1, '2026-12-01');
        $future = $this->bill($rental, 2, '2027-01-01');
        $pending = $this->bill($rental, 3, '2027-02-01');
        $attempt = $this->attempt($rental, $pending);
        $record = $this->propose($rental, '2026-12-20');
        $workflow = app(TenancyTerminationService::class);
        $workflow->transition($rental->landlord, $rental, $record->id, 'accept', ['revision' => 1]);
        try {
            $workflow->transition($rental->landlord, $rental, $record->id, 'finalize', ['revision' => 1]);
            $this->fail('A scheduled termination was finalized before handover.');
        } catch (ValidationException) {
            $this->assertSame('active', $rental->fresh()->status);
        }

        $this->handover($rental, $record);
        $this->artisan('tenancies:process-terminations')->assertSuccessful();
        $this->assertSame('active', $rental->fresh()->status);
        $workflow->finalizeScheduled($record->id);
        $workflow->transition($rental->landlord, $rental, $record->id, 'finalize', ['revision' => 1]);
        $this->assertSame('terminated', $rental->fresh()->status);
        $this->assertSame('active', $other->fresh()->status);
        $this->assertSame(1, $rental->property->fresh()->occupied_slots);
        $this->assertSame(1, $rental->property->fresh()->reserved_slots);
        $this->assertNotNull($rental->property->fresh()->moderation_hidden_at);
        $this->assertSame(2, $record->fresh()->released_slots);
        $this->assertDatabaseCount('rental_payment_schedules', 3);
        $this->assertDatabaseHas('tenancy_termination_events', ['termination_id' => $record->id, 'event' => 'finalized']);
        $this->assertSame(1, DB::table('tenancy_termination_events')->where('event', 'finalized')->count());
        $this->assertSame('cancelled', $future->fresh()->status);
        $this->assertSame('unpaid', $pending->fresh()->status);
        $this->assertSame('pending', $attempt->fresh()->status);
        $this->assertTrue(RentalPaymentSchedule::payable()->whereKey($incurred->id)->exists());
        $this->assertFalse(RentalPaymentSchedule::payable()->whereKey($pending->id)->exists());
        $this->assertSame('900.00', app(RentalBillSummaryService::class)->summarize($rental->fresh())['outstanding']);
        $this->assertSame(90000, $record->fresh()->settlement['remaining_minor']);

        $this->signIn($rental->customer);
        $this->get(route('tenant.terminations.statement', [$rental, $record]))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
        Http::assertNothingSent();
    }

    public function test_penalty_uses_immutable_total_rent_and_changes_invalidate_acceptance(): void
    {
        $rental = $this->rental(clause: true);
        $rental->property->forceFill(['monthly_rent' => '9999.00'])->save();
        $calculator = app(TenancyTerminationSettlement::class);
        $this->assertSame(90000, $calculator->maximum($rental, 'tenant_early'));
        $this->assertSame(0, $calculator->maximum($rental, 'expiry'));
        $this->assertSame(0, $calculator->maximum($this->rental(), 'tenant_early'));
        $record = $this->propose($rental, '2026-12-15');
        $workflow = app(TenancyTerminationService::class);
        $this->signIn($rental->landlord);
        $url = route('landlord.terminations.show', [$rental, $record]);
        $details = ['action' => 'revise', 'revision' => 1, 'date' => '2026-12-15', 'agree' => 1, 'reason' => 'Agreed reduced fee and held deposit'];
        $this->postJson($url, $details + ['fee' => '901.00'])->assertUnprocessable();
        $this->postJson($url, $details + ['fee' => '300.00', 'held' => '100.00', 'deduction' => '101.00'])->assertUnprocessable();
        $this->post($url, $details + ['fee' => '300.00', 'held' => '500.00', 'deduction' => '100.00', 'deposit_evidence' => 'Both parties can confirm a recorded external deposit.'])->assertRedirect();
        $this->assertNull($record->fresh()->tenant_accepted_at);
        $this->signIn($rental->customer);
        $tenantUrl = route('tenant.terminations.show', [$rental, $record]);
        $this->postJson($tenantUrl, ['action' => 'accept', 'revision' => 1, 'agree' => 1])->assertUnprocessable();
        $workflow->transition($rental->customer, $rental, $record->id, 'accept', ['revision' => 2]);
        $this->handover($rental, $record->fresh());
        $workflow->finalizeScheduled($record->id);
        $this->assertSame(20000, $record->fresh()->settlement['remaining_minor']);
        $this->assertSame(40000, $record->fresh()->settlement['deposit_refund_due_minor']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('payment_transactions', 0);
        $workflow->transition($rental->landlord, $rental, $record->id, 'refund_report', ['revision' => 2]);
        $workflow->transition($rental->customer, $rental, $record->id, 'refund_acknowledge', ['revision' => 2]);
        $this->assertSame('refund_acknowledge', $record->fresh()->refundState());
    }

    public function test_late_verified_evidence_is_preserved_without_reopening_a_future_bill(): void
    {
        $rental = $this->rental();
        $bill = $this->bill($rental, 1, '2027-01-01');
        $attempt = $this->attempt($rental, $bill);
        $record = $this->propose($rental, '2026-12-15');
        $workflow = app(TenancyTerminationService::class);
        $workflow->transition($rental->landlord, $rental, $record->id, 'accept', ['revision' => 1]);
        $this->handover($rental, $record);
        $workflow->finalizeScheduled($record->id);
        $entries = [['provider_reference' => 'synthetic-evidence', 'provider_status' => '1', 'amount_minor' => 90000,
            'reference_matches' => true, 'channel' => 'FPX B2C']];
        $reconciliation = app(PaymentReconciliationService::class);
        $this->assertSame('termination_credit_review', $reconciliation->apply($attempt, $entries, 'verified'));
        $this->assertSame('termination_credit_review', $reconciliation->apply($attempt->fresh(), $entries, 'verified'));
        $this->assertSame('unpaid', $bill->fresh()->status);
        $this->assertSame('terminated', $rental->fresh()->status);
        $this->assertSame('successful', $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->allocation_recognized_at);
        $this->assertSame(1, ProviderPayment::count());
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(90000, app(TenancyTerminationSettlement::class)->calculate($rental->fresh(), $record->fresh())['late_verified_credit_minor']);
        $otherBill = $this->bill($rental, 2, '2027-02-01');
        $other = PaymentTransaction::factory()->create(['rental_bill_id' => $otherBill->id, 'payer_id' => $rental->customer_id,
            'status' => 'pending', 'provider_bill_code' => 'DifferentSyntheticBill', 'provider_dispatched_at' => now()]);
        $this->assertSame('mismatched', $reconciliation->apply($other, $entries, 'verified'));
        $this->assertSame('provider_reference_reuse', $other->fresh()->failure_code);
        $this->assertSame(90000, app(TenancyTerminationSettlement::class)->calculate($rental->fresh(), $record->fresh())['late_verified_credit_minor']);
    }

    public function test_prepaid_future_rent_and_historical_agreement_remain_intact(): void
    {
        $rental = $this->rental(clause: true);
        $bill = $this->bill($rental, 1, '2027-01-01');
        $attempt = $this->attempt($rental, $bill);
        $entries = [['provider_reference' => 'prepaid-synthetic', 'provider_status' => '1', 'amount_minor' => 90000,
            'reference_matches' => true, 'channel' => 'FPX B2C']];
        $this->assertSame('verified', app(PaymentReconciliationService::class)->apply($attempt, $entries, 'verified'));
        $accepted = $rental->accepted_agreement_hash;
        $verified = $attempt->fresh()->getAttributes();
        $record = $this->propose($rental, '2026-12-15');
        $workflow = app(TenancyTerminationService::class);
        $workflow->transition($rental->landlord, $rental, $record->id, 'accept', ['revision' => 1]);
        $this->handover($rental, $record);
        $workflow->finalizeScheduled($record->id);
        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertSame($verified, $attempt->fresh()->getAttributes());
        $this->assertSame($accepted, $rental->fresh()->accepted_agreement_hash);
        $this->assertSame(90000, $record->fresh()->settlement['prepaid_credit_minor']);
        $this->assertSame(0, $record->fresh()->settlement['remaining_minor']);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_reported_abandonment_stays_on_hold_and_expiry_requires_handover(): void
    {
        $rental = $this->rental(end: '2026-12-14');
        $workflow = app(TenancyTerminationService::class);
        $record = $workflow->propose($rental->landlord, $rental, ['type' => 'abandonment', 'date' => '2026-12-13',
            'reason' => 'Landlord reported that the tenant may have left.', 'notice' => 'Asked tenant to confirm.']);
        $this->assertSame('on_hold', $record->status);
        $workflow->finalizeScheduled($record->id);
        $this->assertSame('active', $rental->fresh()->status);
        $workflow->transition($rental->landlord, $rental, $record->id, 'cancel', ['revision' => 1, 'reason' => 'Both parties have made contact.']);
        $expiry = $workflow->propose($rental->landlord, $rental, ['type' => 'expiry', 'date' => '2026-12-14', 'reason' => 'The recorded contract has expired.']);
        $workflow->transition($rental->customer, $rental, $expiry->id, 'accept', ['revision' => 1]);
        $workflow->finalizeScheduled($expiry->id);
        $this->assertSame('active', $rental->fresh()->status);
        $this->handover($rental, $expiry, '2026-12-15');
        $workflow->finalizeScheduled($expiry->id);
        $this->assertSame('completed', $rental->fresh()->status);
        $this->assertSame(0, $expiry->fresh()->settlement['penalty_minor']);
    }

    public function test_gmail_notification_reuses_sanitized_api_monitoring_after_commit(): void
    {
        $rental = $this->rental();
        config(['gmail' => ['enabled' => true, 'sender_email' => 'sender@example.test', 'client_id' => 'synthetic-client',
            'client_secret' => 'synthetic-secret', 'refresh_token' => 'synthetic-refresh', 'timeout' => 15]]);
        Bus::fake([SendTenancyTerminationEmail::class]);
        Http::fake([
            GmailApiService::TOKEN_ENDPOINT => Http::response(['access_token' => 'synthetic-access-token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            GmailApiService::SEND_ENDPOINT => Http::response(['id' => 'synthetic-message-id']),
        ]);
        DB::transaction(function () use ($rental): void {
            $this->propose($rental, '2026-12-15');
            Bus::assertNotDispatched(SendTenancyTerminationEmail::class);
        });
        Bus::assertDispatchedTimes(SendTenancyTerminationEmail::class, 1);
        $job = Bus::dispatched(SendTenancyTerminationEmail::class)->sole();
        app()->call([$job, 'handle']);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('api_usage_logs', ['operation' => 'send_tenancy_termination', 'outcome' => 'success']);
        $this->assertStringNotContainsString($rental->landlord->email, json_encode(DB::table('api_usage_logs')->get()));
        $this->assertStringNotContainsString('synthetic-', json_encode(DB::table('api_usage_logs')->get()));
    }

    public function test_inconsistent_capacity_blocks_release_and_suspended_participant_cannot_act(): void
    {
        $rental = $this->rental();
        $record = $this->propose($rental, '2026-12-15');
        $workflow = app(TenancyTerminationService::class);
        $workflow->transition($rental->landlord, $rental, $record->id, 'accept', ['revision' => 1]);
        $this->handover($rental, $record);
        $rental->property->forceFill(['total_slots' => 1])->save();
        try {
            $workflow->finalizeScheduled($record->id);
            $this->fail('Capacity below recorded occupancy cannot be finalized.');
        } catch (ValidationException) {
            $this->assertSame('active', $rental->fresh()->status);
            $this->assertNull($record->fresh()->released_slots);
        }
        $tenant = $rental->customer;
        $tenant->forceFill(['account_status' => 'suspended'])->save();
        $this->signIn($tenant);
        $this->post(route('tenant.terminations.update', [$rental, $record]), ['action' => 'finalize', 'revision' => 1])
            ->assertRedirect(route('login'));
        $this->assertSame('active', $rental->fresh()->status);
    }

    public function test_failed_completion_rolls_back_bills_occupancy_and_notifications(): void
    {
        $rental = $this->rental();
        $bill = $this->bill($rental, 1, '2027-01-01');
        $record = $this->propose($rental, '2026-12-15');
        $workflow = app(TenancyTerminationService::class);
        $workflow->transition($rental->landlord, $rental, $record->id, 'accept', ['revision' => 1]);
        $this->handover($rental, $record);
        $count = DB::table('notifications')->count();
        DB::unprepared("CREATE TRIGGER reject_finalization BEFORE INSERT ON tenancy_termination_events WHEN NEW.event = 'finalized' BEGIN SELECT RAISE(ABORT, 'Test failure'); END");
        try {
            $workflow->finalizeScheduled($record->id);
            $this->fail('The mandatory lifecycle history write failed.');
        } catch (QueryException) {
            $this->assertSame('active', $rental->fresh()->status);
            $this->assertSame('unpaid', $bill->fresh()->status);
            $this->assertNull($record->fresh()->finalized_at);
            $this->assertDatabaseCount('notifications', $count);
        }
    }

    private function rental(?Property $property = null, int $slots = 2, bool $clause = false, string $end = '2027-10-31'): Rental
    {
        $property ??= Property::factory()->create(['pricing_type' => 'per_pax', 'monthly_rent' => '450.00', 'total_slots' => 4]);
        $profile = User::factory()->tenant()->create()->tenantProfile()->create([]);
        $application = $this->application($property, $profile->id, $slots);
        $data = ['property_id' => $property->id, 'landlord_id' => $property->landlordProfile->user_id, 'customer_id' => $profile->user_id,
            'rental_application_id' => $application->id, 'status' => 'active', 'monthly_rent' => '900.00', 'start_date' => '2026-11-01',
            'end_date' => $end, 'occupied_slots' => $slots, 'customer_accepted_at' => now(), 'activated_at' => now()];
        if ($clause) {
            $snapshot = ['version' => TenancyAgreementService::VERSION, 'terms' => ['monthly_rent' => '900.00'],
                'termination' => ['tenant_departure_cap_months' => 1, 'clause' => TenancyTerminationSettlement::CLAUSE]];
            $hash = app(TenancyAgreementService::class)->hash($snapshot);
            $data += ['agreement_snapshot' => $snapshot, 'agreement_hash' => $hash, 'accepted_agreement_hash' => $hash, 'accepted_agreement_version' => TenancyAgreementService::VERSION];
        }

        $rental = Rental::factory()->make($data);
        $rental->offsetUnset('deposit_amount');
        $rental->offsetUnset('service_fee');
        $rental->save();

        return $rental;
    }

    private function application(Property $property, int $profileId, int $slots): RentalApplication
    {
        $application = RentalApplication::factory()->approved()->make(['property_id' => $property->id, 'tenant_profile_id' => $profileId, 'requested_slots' => $slots]);
        $application->offsetUnset('preferences');
        $application->save();

        return $application;
    }

    private function bill(Rental $rental, int $sequence, string $date): RentalPaymentSchedule
    {
        return RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'billing_sequence' => $sequence, 'period_start' => $date,
            'period_end' => CarbonImmutable::parse($date)->endOfMonth()->toDateString(), 'due_date' => $date, 'status' => 'unpaid', 'amount_due' => '900.00']);
    }

    private function attempt(Rental $rental, RentalPaymentSchedule $bill): PaymentTransaction
    {
        return PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'payer_id' => $rental->customer_id, 'amount_minor' => 90000,
            'status' => 'pending', 'provider_bill_code' => 'SyntheticBill', 'provider_dispatched_at' => now()]);
    }

    private function propose(Rental $rental, string $date): TenancyTermination
    {
        return app(TenancyTerminationService::class)->propose($rental->customer, $rental, ['type' => 'tenant_early', 'date' => $date, 'reason' => 'Moving to a different city.']);
    }

    private function handover(Rental $rental, TenancyTermination $record, ?string $date = null): void
    {
        $date ??= $record->effective_date->toDateString();
        $this->travelTo(CarbonImmutable::parse($date.' 12:00', 'Asia/Kuala_Lumpur'));
        foreach ([$rental->customer, $rental->landlord] as $actor) {
            app(TenancyTerminationService::class)->transition($actor, $rental, $record->id, 'handover', ['revision' => $record->revision, 'date' => $date]);
        }
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession([EnsureCurrentAccountSession::SESSION_KEY => (string) $user->session_epoch]);
    }
}
