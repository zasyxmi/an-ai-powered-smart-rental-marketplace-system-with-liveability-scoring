<?php

namespace Tests\Feature;

use App\Exceptions\RentalReceiptException;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\GeneratedRentalReceipt;
use App\Services\Payments\PaymentReconciliationService;
use App\Services\Payments\ReceiptAccessService;
use App\Services\Payments\ReceiptDataService;
use App\Services\Payments\RentalReceiptService;
use App\Services\TenancyAgreementService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReceiptDownloadTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function attempt(bool $verified = true, bool $recordedOwner = true): PaymentTransaction
    {
        $payer = User::factory()->tenant()->create();
        $property = Property::factory()->create();
        $owner = $property->landlordProfile->user;
        $profile = $payer->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved',
            'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 2])->save();
        $snapshot = ['property' => ['title' => 'Synthetic Receipt Residence', 'address' => '12 Jalan Ujian'],
            'customer' => ['id' => $payer->id, 'name' => 'Synthetic Tenant'],
            'landlord' => ['id' => $owner->id, 'name' => 'Synthetic Landlord'], 'terms' => ['monthly_rent' => '360.50']];
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'customer_id' => $payer->id, 'property_id' => $property->id,
            'landlord_id' => $recordedOwner ? $owner->id : null, 'status' => 'active', 'currency' => 'MYR', 'monthly_rent' => '360.50', 'start_date' => today()->subDay(),
            'customer_accepted_at' => now(), 'activated_at' => now(), 'occupied_slots' => 2,
            'agreement_reference' => (string) Str::uuid(), 'agreement_snapshot' => $snapshot,
            'agreement_hash' => app(TenancyAgreementService::class)->hash($snapshot)])->save();
        $bill = RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '360.50']);
        $attempt = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'pending', 'provider_bill_code' => 'synthetic'.$bill->id]);
        if ($verified) {
            $this->assertSame('verified', app(PaymentReconciliationService::class)->apply($attempt, [[
                'provider_reference' => 'SYNTHETIC'.$attempt->id, 'provider_status' => '1', 'amount_minor' => 36050,
                'reference_matches' => true, 'channel' => 'FPX B2C',
            ]], 'verified'));
        }

        return $attempt->fresh();
    }

    private function owner(PaymentTransaction $attempt): User
    {
        return $attempt->rentalBill->rental->property->landlordProfile->user;
    }

    public function test_guests_and_wrong_roles_cannot_download_or_invoke_rendering(): void
    {
        $attempt = $this->attempt();
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        foreach (['tenant.payments.receipt', 'landlord.payments.receipt'] as $route) {
            $this->get(route($route, $attempt))->assertRedirect(route('login'));
        }
        $this->actingAs($attempt->payer)->get(route('landlord.payments.receipt', $attempt))->assertForbidden();
        $this->actingAs($this->owner($attempt))->get(route('tenant.payments.receipt', $attempt))->assertForbidden();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get(route('tenant.payments.receipt', $attempt))->assertForbidden();
        $this->get(route('landlord.payments.receipt', $attempt))->assertForbidden();
    }

    public static function authorizedRoles(): array
    {
        return [['tenant'], ['landlord']];
    }

    #[DataProvider('authorizedRoles')]
    public function test_authorized_download_returns_private_pdf_with_stable_filename(string $role): void
    {
        $attempt = $this->attempt();
        $actor = $role === 'tenant' ? $attempt->payer : $this->owner($attempt);
        $url = route($role.'.payments.receipt', $attempt);
        $this->assertTrue(app(ReceiptAccessService::class)->canDownload($actor, $attempt->id));
        $response = $this->actingAs($actor)->get($url.'?filename=evil&payer_id=999&landlord_id=999');
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Pragma', 'no-cache')->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('%%EOF', $response->getContent());
        $this->assertGreaterThan(1000, strlen($response->getContent()));
        $disposition = $response->headers->get('Content-Disposition');
        $this->assertSame('attachment; filename=SmartRental-Receipt-RCP-'.$attempt->transaction_reference.'.pdf', $disposition);
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get($url)->assertOk()->assertHeader('Content-Disposition', $disposition);
        Http::assertNothingSent();
    }

    public function test_cross_tenant_cross_landlord_and_unknown_ids_are_indistinguishably_rejected(): void
    {
        $attempt = $this->attempt();
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->mock(ReceiptDataService::class)->shouldNotReceive('prepare');
        foreach ([['tenant', User::factory()->tenant()->create()], ['landlord', User::factory()->landlord()->create()]] as [$role, $actor]) {
            $this->actingAs($actor)->get(route($role.'.payments.receipt', $attempt))->assertNotFound()->assertSee('Receipt not found.');
            $this->get(route($role.'.payments.receipt', 999999))->assertNotFound()->assertSee('Receipt not found.');
        }
    }

    public function test_non_primary_tenant_cannot_access_the_primary_payers_receipt(): void
    {
        $attempt = $this->attempt();
        $occupant = User::factory()->tenant()->create();
        $this->assertSame(2, $attempt->rentalBill->rental->occupied_slots);
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->actingAs($occupant)->get(route('tenant.payments.receipt', $attempt))->assertNotFound();
    }

    public function test_completed_tenancy_receipts_remain_available_to_original_authorized_parties(): void
    {
        $attempt = $this->attempt();
        $attempt->rentalBill->rental->forceFill(['status' => 'completed'])->save();
        $this->actingAs($attempt->payer)->get(route('tenant.payments.receipt', $attempt))->assertOk();
        $this->actingAs($this->owner($attempt))->get(route('landlord.payments.receipt', $attempt))->assertOk();
    }

    public function test_property_transfer_does_not_grant_historical_receipt_access_to_new_owner(): void
    {
        $attempt = $this->attempt();
        $oldOwner = $this->owner($attempt);
        $newOwner = User::factory()->landlord()->create();
        $profile = $newOwner->landlordProfile()->create([]);
        $attempt->rentalBill->rental->property->forceFill(['landlord_profile_id' => $profile->id])->save();
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->actingAs($newOwner)->get(route('landlord.payments.receipt', $attempt))->assertNotFound();
        $this->actingAs($oldOwner)->get(route('landlord.payments.receipt', $attempt))->assertNotFound();
        $this->assertFalse(app(ReceiptAccessService::class)->canDownload($newOwner, $attempt->id));
    }

    public function test_ambiguous_historical_landlord_is_denied_without_affecting_payer_access(): void
    {
        $attempt = $this->attempt(recordedOwner: false);
        $this->actingAs($this->owner($attempt))->get(route('landlord.payments.receipt', $attempt))->assertNotFound();
        $this->actingAs($attempt->payer)->get(route('tenant.payments.receipt', $attempt))->assertOk();
    }

    public static function ineligibleStates(): array
    {
        return [['pending'], ['failed'], ['cancelled'], ['verification_required'], ['successful']];
    }

    #[DataProvider('ineligibleStates')]
    public function test_non_verified_attempts_return_safe_conflict_responses(string $status): void
    {
        $attempt = $this->attempt(verified: false);
        DB::table('payment_transactions')->where('id', $attempt->id)->update(['status' => $status]);
        $this->assertFalse(app(ReceiptAccessService::class)->canDownload($attempt->payer, $attempt->id));
        $this->actingAs($attempt->payer)->get(route('tenant.payments.receipt', $attempt))->assertStatus(409)
            ->assertSee('A verified receipt is not available for this payment.')->assertDontSee('Stack trace')->assertDontSee('not_eligible');
        $this->actingAs($this->owner($attempt))->get(route('landlord.payments.receipt', $attempt))->assertStatus(409);
    }

    public function test_duplicate_and_inconsistent_records_cannot_produce_downloads(): void
    {
        $attempt = $this->attempt();
        $duplicate = PaymentTransaction::factory()->create(['rental_bill_id' => $attempt->rental_bill_id, 'status' => 'successful', 'verified_at' => now(), 'paid_at' => now()]);
        $this->actingAs($attempt->payer)->get(route('tenant.payments.receipt', $duplicate))->assertStatus(409);
        DB::table('provider_payments')->where('payment_transaction_id', $attempt->id)->update(['amount_minor' => 1]);
        $this->get(route('tenant.payments.receipt', $attempt))->assertStatus(409);
    }

    public function test_rendering_errors_are_safe_and_filenames_reject_injection(): void
    {
        $attempt = $this->attempt();
        $this->mock(RentalReceiptService::class)->shouldReceive('generate')->once()->andThrow(new RentalReceiptException('rendering_failed'));
        $this->actingAs($attempt->payer)->get(route('tenant.payments.receipt', $attempt))->assertStatus(503)
            ->assertSee('temporarily unavailable')->assertDontSee('rendering_failed')->assertDontSee(base_path());
        $this->mock(RentalReceiptService::class)->shouldReceive('generate')->once()
            ->andReturn(new GeneratedRentalReceipt("../bad\r\nHeader: yes", 'bad.pdf', '%PDF-synthetic'));
        $this->get(route('tenant.payments.receipt', $attempt))->assertStatus(503)->assertHeaderMissing('Content-Disposition');
    }

    public function test_rate_limit_blocks_before_rendering_and_is_separate_per_user(): void
    {
        $attempt = $this->attempt();
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $actor = User::factory()->tenant()->create();
        $this->actingAs($actor);
        for ($index = 0; $index < 10; $index++) {
            $this->get(route('tenant.payments.receipt', $attempt))->assertNotFound();
        }
        $this->get(route('tenant.payments.receipt', $attempt))->assertTooManyRequests()->assertHeader('Retry-After')
            ->assertSee('Too many receipt requests');
        $this->actingAs(User::factory()->tenant()->create())->get(route('tenant.payments.receipt', $attempt))->assertNotFound();
    }

    public function test_downloads_leave_financial_records_unchanged_and_make_no_external_requests(): void
    {
        $attempt = $this->attempt();
        Http::fake(['https://dev.toyyibpay.com/*' => Http::response([], 500)]);
        Mail::fake();
        Notification::fake();
        $before = [];
        foreach (['payments', 'payment_transactions', 'provider_payments', 'rentals', 'rental_payment_schedules', 'users'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $this->actingAs($attempt->payer)->get(route('tenant.payments.receipt', $attempt))->assertOk();
        $this->actingAs($this->owner($attempt))->get(route('landlord.payments.receipt', $attempt))->assertOk();
        foreach ($before as $table => $records) {
            $this->assertSame($records, DB::table($table)->orderBy('id')->get()->toJson());
        }
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }

    public function test_oversized_or_malformed_identifiers_are_rejected_safely(): void
    {
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->actingAs(User::factory()->tenant()->create())->get('/tenant/payments/99999999999999999999999999999/receipt')->assertNotFound();
        $this->get('/tenant/payments/not-an-id/receipt')->assertNotFound();
    }

    public function test_conflicting_recorded_ownership_blocks_access_before_preparation(): void
    {
        $attempt = $this->attempt();
        $actor = $this->owner($attempt);
        $snapshot = $attempt->rentalBill->rental->agreement_snapshot;
        $snapshot['landlord']['id'] = User::factory()->landlord()->create()->id;
        DB::table('rentals')->where('id', $attempt->rentalBill->rental_id)->update(['agreement_snapshot' => json_encode($snapshot)]);
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->mock(ReceiptDataService::class)->shouldNotReceive('prepare');
        $this->actingAs($actor)->get(route('landlord.payments.receipt', $attempt))->assertNotFound();
        $this->assertFalse(app(ReceiptAccessService::class)->canDownload($actor, $attempt->id));
    }

    public function test_conflicting_allocation_owner_cannot_override_tenancy_ownership(): void
    {
        $attempt = $this->attempt();
        DB::table('payment_transactions')->where('id', $attempt->id)->update(['allocation_snapshot' => json_encode(['landlord_id' => 999999])]);
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->actingAs($this->owner($attempt))->get(route('landlord.payments.receipt', $attempt))->assertNotFound();
    }

    public function test_inactive_unverified_and_admin_users_fail_the_reusable_access_check(): void
    {
        $attempt = $this->attempt();
        $access = app(ReceiptAccessService::class);
        $this->assertFalse($access->canDownload(User::factory()->tenant()->unverified()->create(), $attempt->id));
        $this->assertFalse($access->canDownload(User::factory()->tenant()->create(['account_status' => 'suspended']), $attempt->id));
        $this->assertFalse($access->canDownload(User::factory()->admin()->create(), $attempt->id));
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->actingAs(User::factory()->tenant()->unverified()->create())->get(route('tenant.payments.receipt', $attempt))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_invalid_snapshot_is_a_safe_eligibility_error_and_post_is_not_a_download_method(): void
    {
        $attempt = $this->attempt();
        DB::table('rentals')->where('id', $attempt->rentalBill->rental_id)->update(['agreement_hash' => str_repeat('0', 64)]);
        $this->actingAs($attempt->payer)->get(route('tenant.payments.receipt', $attempt))->assertStatus(409)
            ->assertDontSee('snapshot_integrity_failure');
        $this->post(route('tenant.payments.receipt', $attempt))->assertStatus(405);
    }
}
