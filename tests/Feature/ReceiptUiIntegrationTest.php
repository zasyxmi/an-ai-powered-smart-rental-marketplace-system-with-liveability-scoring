<?php

namespace Tests\Feature;

use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\PaymentReconciliationService;
use App\Services\Payments\ReceiptAccessService;
use App\Services\Payments\RentalReceiptService;
use App\Services\TenancyAgreementService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ReceiptUiIntegrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_pending_demo_disclosure_is_shown_once_without_enabling_a_receipt(): void
    {
        $attempt = $this->attempt();
        $response = $this->actingAs($attempt->payer)->get(route('tenant.payment-history.show', $attempt));
        $response->assertOk()->assertSee('Pending')->assertSee('Receipt available after payment verification.')
            ->assertDontSee(route('tenant.payments.receipt', $attempt), false)->assertDontSee('Sandbox · Test payment');
        $this->assertSame(1, substr_count($response->getContent(), 'Demo payment (Sandbox)'));
        $this->assertSame('pending', $attempt->fresh()->status);
        Http::assertNothingSent();
    }

    private function attempt(?User $payer = null, ?User $owner = null): PaymentTransaction
    {
        $payer ??= User::factory()->tenant()->create();
        $owner ??= User::factory()->landlord()->create();
        $property = Property::factory()->create(['landlord_profile_id' => $owner->landlordProfile()->firstOrCreate([])->id,
            'title' => 'Synthetic SmartRental Residence']);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $payer->tenantProfile()->firstOrCreate([])->id,
            'status' => 'approved', 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 2])->save();
        $snapshot = ['property' => ['title' => $property->title, 'address' => '12 Jalan Ujian'],
            'customer' => ['id' => $payer->id, 'name' => 'Synthetic Tenant'], 'landlord' => ['id' => $owner->id, 'name' => 'Synthetic Landlord'],
            'terms' => ['monthly_rent' => '360.50']];
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id, 'customer_id' => $payer->id,
            'landlord_id' => $owner->id, 'status' => 'active', 'customer_accepted_at' => now(), 'activated_at' => now(),
            'currency' => 'MYR', 'monthly_rent' => '360.50', 'start_date' => today()->subDay(), 'occupied_slots' => 2,
            'agreement_snapshot' => $snapshot, 'agreement_hash' => app(TenancyAgreementService::class)->hash($snapshot)])->save();
        $bill = RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '360.50']);

        return PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => 'pending', 'provider_bill_code' => 'synthetic'.$bill->id]);
    }

    private function verify(PaymentTransaction $attempt): void
    {
        $this->assertSame('verified', app(PaymentReconciliationService::class)->apply($attempt, [[
            'provider_reference' => 'SYNTHETIC'.$attempt->id, 'provider_status' => '1', 'amount_minor' => 36050,
            'reference_matches' => true, 'channel' => 'FPX B2C',
        ]], 'verified'));
    }

    private function owner(PaymentTransaction $attempt): User
    {
        return $attempt->rentalBill->rental->property->landlordProfile->user;
    }

    public function test_tenant_list_and_detail_offer_only_eligible_authorized_receipts(): void
    {
        $paid = $this->attempt();
        $this->verify($paid);
        $pending = $this->attempt($paid->payer, $this->owner($paid));
        $other = $this->attempt();
        $this->verify($other);
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->actingAs($paid->payer)->get(route('tenant.payment-history.index'))->assertOk()->assertSee('Download Receipt')
            ->assertSee(route('tenant.payments.receipt', $paid), false)->assertDontSee(route('tenant.payments.receipt', $pending), false)
            ->assertDontSee($other->transaction_reference)->assertSee('Receipt available after payment verification.');
        $this->get(route('tenant.payment-history.show', $paid))->assertOk()->assertSee('Download PDF Receipt')
            ->assertSee('RCP-'.$paid->transaction_reference)->assertSee('does not confirm an actual transfer of funds');
        $this->get(route('tenant.payment-history.show', $other))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_landlord_list_and_detail_use_landlord_routes_and_do_not_claim_settlement(): void
    {
        $paid = $this->attempt();
        $this->verify($paid);
        $owner = $this->owner($paid);
        $pending = $this->attempt(owner: $owner);
        $other = $this->attempt();
        $this->verify($other);
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->actingAs($owner)->get(route('landlord.rent-collection.index'))->assertOk()
            ->assertSee(route('landlord.payments.receipt', $paid), false)->assertDontSee(route('landlord.payments.receipt', $pending), false)
            ->assertDontSee(route('tenant.payments.receipt', $paid), false)->assertDontSee($other->transaction_reference);
        $this->get(route('landlord.rent-collection.show', $paid))->assertOk()->assertSee('Download Payment Receipt')
            ->assertSee('It does not confirm a bank settlement to the landlord.')->assertSee('RCP-'.$paid->transaction_reference);
        $this->get(route('landlord.rent-collection.show', $other))->assertNotFound();
    }

    public function test_pending_browser_success_never_enables_receipt_but_verified_records_do(): void
    {
        $attempt = $this->attempt();
        $url = route('tenant.payments.return', ['order_id' => $attempt->transaction_reference, 'billcode' => $attempt->provider_bill_code, 'status_id' => '1']);
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        $this->actingAs($attempt->payer)->get($url)->assertOk()->assertDontSee(route('tenant.payments.receipt', $attempt), false)
            ->assertSee('Receipt available after payment verification.');
        $this->verify($attempt);
        $this->get($url)->assertOk()->assertSee(route('tenant.payments.receipt', $attempt), false)->assertSee('Download PDF Receipt');
        Http::assertNothingSent();
    }

    public function test_batch_checks_have_constant_query_count_and_match_download_eligibility(): void
    {
        $first = $this->attempt();
        $payer = $first->payer;
        $owner = $this->owner($first);
        $this->verify($first);
        $ids = [$first->id];
        for ($index = 0; $index < 9; $index++) {
            $attempt = $this->attempt($payer, $owner);
            $this->verify($attempt);
            $ids[] = $attempt->id;
        }
        $service = app(ReceiptAccessService::class);
        foreach ([$payer, $owner] as $actor) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $one = $service->availableReferences($actor, [$first->id]);
            $oneCount = count(DB::getQueryLog());
            DB::flushQueryLog();
            $many = $service->availableReferences($actor, $ids);
            $manyCount = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertCount(1, $one);
            $this->assertCount(10, $many);
            $this->assertLessThanOrEqual($oneCount + 2, $manyCount, 'Receipt availability must not query per transaction.');
        }
        DB::table('provider_payments')->where('payment_transaction_id', $first->id)->update(['review_reason' => 'duplicate_payment_review']);
        $this->assertArrayNotHasKey($first->id, $service->availableReferences($payer, $ids));
        $this->actingAs($payer)->get(route('tenant.payments.receipt', $first))->assertStatus(409);
    }

    public function test_new_property_owner_cannot_see_or_use_historical_receipt_actions(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $newOwner = User::factory()->landlord()->create();
        $profile = $newOwner->landlordProfile()->create([]);
        $attempt->rentalBill->rental->property->forceFill(['landlord_profile_id' => $profile->id])->save();
        $this->actingAs($newOwner)->get(route('landlord.rent-collection.index'))->assertOk()->assertDontSee(route('landlord.payments.receipt', $attempt), false);
        $this->get(route('landlord.rent-collection.show', $attempt))->assertOk()->assertDontSee('Download Payment Receipt');
        $this->get(route('landlord.payments.receipt', $attempt))->assertNotFound();
    }

    public function test_all_ui_pages_are_read_only_and_do_not_render_pdfs_or_call_external_services(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $this->mock(RentalReceiptService::class)->shouldNotReceive('generate');
        Http::fake(['https://dev.toyyibpay.com/*' => Http::response([], 500)]);
        Mail::fake();
        Notification::fake();
        $before = [];
        foreach (['payments', 'payment_transactions', 'provider_payments', 'rentals', 'rental_payment_schedules', 'users'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $this->actingAs($attempt->payer);
        foreach (['tenant.payment-history.index' => [], 'tenant.payment-history.show' => [$attempt->id]] as $route => $parameters) {
            $response = $this->get(route($route, $parameters))->assertOk();
            $this->preview(str_replace('.', '-', $route), $response->getContent());
        }
        $this->get(route('tenant.payments.return', ['order_id' => $attempt->transaction_reference, 'billcode' => $attempt->provider_bill_code]))->assertOk();
        $this->actingAs($this->owner($attempt));
        foreach (['landlord.rent-collection.index' => [], 'landlord.rent-collection.show' => [$attempt->id]] as $route => $parameters) {
            $response = $this->get(route($route, $parameters))->assertOk();
            $this->preview(str_replace('.', '-', $route), $response->getContent());
        }
        foreach ($before as $table => $records) {
            $this->assertSame($records, DB::table($table)->orderBy('id')->get()->toJson());
        }
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }

    /** Optional offline visual fixtures containing isolated synthetic data only. */
    private function preview(string $name, string $html): void
    {
        if (getenv('RECEIPT_UI_PREVIEW') !== '1') {
            return;
        }
        $html = preg_replace('~<script\b[^>]*>.*?</script>~si', '', $html);
        $html = preg_replace_callback('~href="https?://[^" ]+/(vendor/bootstrap/bootstrap.min.css|css/smart-rental.css)"~',
            fn ($match) => 'href="file:///'.str_replace('\\', '/', public_path($match[1])).'"', $html);
        $html = str_replace('<head>', '<head><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\' file:; img-src data: file:; font-src data: file:">', $html);
        $directory = storage_path('app/private/receipt-ui-preview');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/'.$name.'.html', $html);
    }
}
