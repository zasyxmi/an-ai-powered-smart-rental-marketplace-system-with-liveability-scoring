<?php

namespace Tests\Feature;

use App\Exceptions\RentalReceiptException;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\AdminDashboardService;
use App\Services\AdminProfileEditService;
use App\Services\Payments\PaymentReconciliationService;
use App\Services\Payments\ReceiptDataService;
use App\Services\Payments\RentalReceiptService;
use App\Services\TenancyAgreementService;
use Barryvdh\DomPDF\PDF;
use Dompdf\Options;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RentalReceiptTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_volume_uses_verified_evidence_and_excludes_uncredited_attempts(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $this->attempt();
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertSame(36050, $data['financial']['gross']);
        $paymentEvents = $data['recent']->where('category', 'payment')->values();
        $this->assertCount(1, $paymentEvents);
        $this->assertSame('RM 360.50 · Sandbox demo payment', $paymentEvents[0]['reference']);
        $this->assertTrue($paymentEvents[0]['at']->equalTo($attempt->fresh()->verified_at));
        $this->assertSame(1, $data['financial']['count']);
        $this->assertSame(1, $data['pending']);
        Http::assertNothingSent();
    }

    public function test_profile_endpoint_does_not_rewrite_historical_receipt_details(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $before = app(ReceiptDataService::class)->prepare($attempt->id);
        $this->actingAs($attempt->payer)->patch('/tenant/profile', ['name' => 'Changed Current Name', 'phone' => '+60123456789'])->assertSessionHasNoErrors();
        $this->assertSame($before, app(ReceiptDataService::class)->prepare($attempt->id));
    }

    public function test_admin_profile_edits_preserve_receipt_agreement_payment_and_ownership(): void
    {
        Notification::fake();
        $attempt = $this->attempt();
        $this->verify($attempt);
        $target = $attempt->payer;
        $admin = User::factory()->admin()->create();
        $attemptBefore = $attempt->fresh()->getRawOriginal();
        $rental = $attempt->rentalBill->rental;
        $rentalBefore = $rental->fresh()->getRawOriginal();
        $billBefore = $attempt->rentalBill->fresh()->getRawOriginal();
        $property = $rental->property;
        $propertyBefore = $property->fresh()->getRawOriginal();
        $receiptBefore = app(ReceiptDataService::class)->prepare($attempt->id);

        $this->actingAs($admin)->patch(route('admin.users.update', $target), [
            'name' => 'Updated current tenant name', 'phone' => '', 'reason' => 'Correct spelling after verified support request.',
            'acknowledged' => '1', 'current_password' => 'password', 'revision' => app(AdminProfileEditService::class)->revision($admin, $target),
        ])->assertRedirectToRoute('admin.users.show', $target->id)->assertSessionHas('status', 'Profile updated successfully.');

        $this->assertSame($receiptBefore, app(ReceiptDataService::class)->prepare($attempt->id));
        $this->assertSame($rentalBefore, $rental->fresh()->getRawOriginal());
        $this->assertSame($billBefore, $attempt->rentalBill->fresh()->getRawOriginal());
        $this->assertSame($attemptBefore, $attempt->fresh()->getRawOriginal());
        $this->assertSame($propertyBefore, $property->fresh()->getRawOriginal());
        $this->assertNull($target->fresh()->phone);
    }

    private function attempt(bool $snapshot = true, string $pricing = 'per_pax', bool $long = false): PaymentTransaction
    {
        $payer = User::factory()->tenant()->create();
        $property = Property::factory()->create();
        $profile = $payer->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved',
            'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 2])->save();
        $recorded = ['property' => ['title' => 'Synthetic Rental Residence', 'address' => '12 Jalan Ujian', 'city' => 'Kuala Lumpur', 'state' => 'Wilayah Persekutuan', 'postcode' => '50000'],
            'customer' => ['id' => $payer->id, 'name' => 'Synthetic Tenant Nur Aisyah'], 'landlord' => ['name' => 'Synthetic Landlord Ahmad'],
            'terms' => ['monthly_rent' => '360.50'], 'pricing' => ['pricing_type' => $pricing, 'occupants' => 2]];
        if ($long) {
            $recorded['property']['title'] = str_repeat('Long synthetic residence name ', 8);
            $recorded['property']['address'] = str_repeat('Jalan Ujian Bangunan Kediaman ', 18);
            $recorded['customer']['name'] = str_repeat('Synthetic Malaysian Name ', 5);
        }
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'customer_id' => $payer->id, 'property_id' => $property->id,
            'status' => 'active', 'currency' => 'MYR', 'monthly_rent' => '360.50', 'start_date' => today()->subDay(),
            'customer_accepted_at' => now(), 'activated_at' => now(), 'occupied_slots' => 2,
            'agreement_reference' => $snapshot ? (string) Str::uuid() : null,
            'agreement_snapshot' => $snapshot ? $recorded : null,
            'agreement_hash' => $snapshot ? app(TenancyAgreementService::class)->hash($recorded) : null])->save();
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

    public function test_verified_payment_has_stable_reference_and_authoritative_amounts(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $data = app(ReceiptDataService::class)->prepare($attempt->id);
        $this->assertSame($data, app(ReceiptDataService::class)->prepare($attempt->id));
        $this->assertSame('RCP-'.$attempt->transaction_reference, $data['reference']);
        $this->assertSame('360.50', $data['verified_amount']);
        $this->assertSame('360.50', $data['bill_amount']);
        $this->assertSame('0.00', $data['remaining']);
        $this->assertSame('sandbox', $data['environment']);
        $this->assertSame('FPX B2C', $data['method']);
        $second = $this->attempt();
        $this->verify($second);
        $this->assertNotSame($data['reference'], app(ReceiptDataService::class)->prepare($second->id)['reference']);
    }

    public static function ineligibleStates(): array
    {
        return [['initiated'], ['pending'], ['failed'], ['cancelled'], ['verification_required'], ['successful']];
    }

    #[DataProvider('ineligibleStates')]
    public function test_non_credited_attempts_cannot_generate_receipts(string $status): void
    {
        $attempt = $this->attempt();
        DB::table('payment_transactions')->where('id', $attempt->id)->update(['status' => $status]);
        $this->expectException(RentalReceiptException::class);
        app(RentalReceiptService::class)->generate($attempt->id);
    }

    public function test_duplicate_successful_attempt_without_credit_is_rejected(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $duplicate = PaymentTransaction::factory()->create(['rental_bill_id' => $attempt->rental_bill_id,
            'status' => 'successful', 'verified_at' => now(), 'paid_at' => now()]);
        $this->expectException(RentalReceiptException::class);
        app(ReceiptDataService::class)->prepare($duplicate->id);
    }

    public function test_missing_transaction_is_rejected_safely(): void
    {
        $this->expectExceptionMessage('A reliable rental payment receipt could not be generated. [not_eligible]');
        app(ReceiptDataService::class)->prepare(999999);
    }

    public static function inconsistentRecords(): array
    {
        return [['provider_payments', 'amount_minor', 1], ['provider_payments', 'review_reason', 'duplicate_payment_review'],
            ['provider_payments', 'reference_matches', false], ['provider_payments', 'channel', 'unconfirmed'],
            ['payments', 'total_amount', '999.99'], ['payment_transactions', 'verified_at', null],
            ['payment_transactions', 'environment', 'unknown']];
    }

    #[DataProvider('inconsistentRecords')]
    public function test_inconsistent_evidence_cannot_generate_receipts(string $table, string $field, mixed $value): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        DB::table($table)->update([$field => $value]);
        $this->expectException(RentalReceiptException::class);
        app(ReceiptDataService::class)->prepare($attempt->id);
    }

    public function test_snapshot_contents_survive_listing_and_account_changes(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $attempt->rentalBill->rental->property->update(['title' => 'Changed listing', 'address' => 'Changed address', 'monthly_rent' => '999.99']);
        $attempt->payer->update(['name' => 'Changed account']);
        $data = app(ReceiptDataService::class)->prepare($attempt->id);
        $this->assertSame('Synthetic Tenant Nur Aisyah', $data['payer']);
        $this->assertSame('Synthetic Rental Residence', $data['property']);
        $this->assertStringContainsString('12 Jalan Ujian', $data['address']);
        $this->assertSame('360.50', $data['monthly_rent']);
    }

    public function test_missing_historical_fields_are_not_replaced_by_current_listing_data(): void
    {
        $attempt = $this->attempt(snapshot: false);
        $this->verify($attempt);
        $data = app(ReceiptDataService::class)->prepare($attempt->id);
        $this->assertNull($data['payer']);
        $this->assertNull($data['landlord']);
        $this->assertNull($data['property']);
        $this->assertNull($data['address']);
        $this->assertNotEmpty($data['limitations']);
        $this->assertStringContainsString('Not recorded in agreement snapshot', view('pdf.rental-receipt', ['receipt' => $data])->render());
    }

    public function test_tampered_snapshot_is_rejected(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        DB::table('rentals')->where('id', $attempt->rentalBill->rental_id)->update(['agreement_hash' => str_repeat('0', 64)]);
        $this->expectExceptionMessage('[snapshot_integrity_failure]');
        app(ReceiptDataService::class)->prepare($attempt->id);
    }

    public static function pricingTypes(): array
    {
        return [['per_pax'], ['fixed']];
    }

    #[DataProvider('pricingTypes')]
    public function test_final_monthly_rent_is_never_multiplied_again(string $pricing): void
    {
        $attempt = $this->attempt(pricing: $pricing);
        $this->verify($attempt);
        $data = app(ReceiptDataService::class)->prepare($attempt->id);
        $this->assertSame('360.50', $data['monthly_rent']);
        $this->assertSame('360.50', $data['verified_amount']);
        $html = view('pdf.rental-receipt', ['receipt' => $data])->render();
        $this->assertStringNotContainsString('721.00', $html);
        $this->assertSame(1, substr_count($html, 'Demo Receipt — No actual funds transferred.'));
        $this->assertStringNotContainsString('class="sandbox"', $html);
        $this->assertMatchesRegularExpression('/class="footer"[^>]*>.*Demo Receipt/s', $html);
        config(['payment.environment' => 'production']);
        $this->assertStringContainsString('Demo Receipt — No actual funds transferred.', view('pdf.rental-receipt', ['receipt' => $data])->render());
        $data['environment'] = 'production';
        $this->assertStringNotContainsString('Demo Receipt — No actual funds transferred.', view('pdf.rental-receipt', ['receipt' => $data])->render());
    }

    public function test_pdf_preview_from_isolated_synthetic_data_is_valid_and_read_only(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        Http::fake(['https://dev.toyyibpay.com/*' => Http::response([], 500)]);
        Mail::fake();
        Notification::fake();
        $before = [];
        foreach (['payment_transactions', 'payments', 'provider_payments', 'rentals', 'rental_payment_schedules', 'users'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $service = app(RentalReceiptService::class);
        $document = $service->generate($attempt->id);
        $again = $service->generate($attempt->id);
        $this->assertSame($document->reference, $again->reference);
        $this->assertMatchesRegularExpression('/\ARCP-[0-9A-HJKMNP-TV-Z]{26}\.pdf\z/', $document->filename);
        $this->assertStringStartsWith('%PDF-', $document->content);
        $this->assertGreaterThan(1000, strlen($document->content));
        $this->assertStringContainsString('%%EOF', $document->content);
        foreach ($before as $table => $records) {
            $this->assertSame($records, DB::table($table)->orderBy('id')->get()->toJson());
        }
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        $this->preview('synthetic-receipt.pdf', $document->content);
    }

    public function test_long_names_and_addresses_render_without_truncating_data(): void
    {
        $attempt = $this->attempt(long: true);
        $this->verify($attempt);
        $data = app(ReceiptDataService::class)->prepare($attempt->id);
        $this->assertSame(18, substr_count($data['address'], 'Jalan Ujian Bangunan Kediaman'));
        $document = app(RentalReceiptService::class)->generate($attempt->id);
        $this->assertStringStartsWith('%PDF-', $document->content);
        $this->preview('synthetic-long-receipt.pdf', $document->content);
    }

    public function test_renderer_ignores_unsafe_global_options_and_escapes_untrusted_text(): void
    {
        config(['dompdf.options.isRemoteEnabled' => true, 'dompdf.options.isPhpEnabled' => true, 'dompdf.options.isJavascriptEnabled' => true]);
        $options = new Options(app(RentalReceiptService::class)->renderingOptions());
        $this->assertFalse($options->getIsRemoteEnabled());
        $this->assertFalse($options->getIsPhpEnabled());
        $this->assertFalse($options->getIsJavascriptEnabled());
        $this->assertSame([], $options->getAllowedProtocols());
        $this->assertSame([resource_path('views/pdf')], $options->getChroot());
        $attempt = $this->attempt();
        $this->verify($attempt);
        $data = app(ReceiptDataService::class)->prepare($attempt->id);
        $data['property'] = '<img src="https://invalid.test/private"><script>alert(1)</script>';
        $html = view('pdf.rental-receipt', ['receipt' => $data])->render();
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&lt;img', $html);
    }

    public function test_renderer_failures_return_safe_errors_without_local_paths(): void
    {
        $attempt = $this->attempt();
        $this->verify($attempt);
        $pdf = \Mockery::mock(PDF::class);
        $pdf->shouldReceive('setOptions')->once()->withArgs(fn (array $options) => $options['isRemoteEnabled'] === false && $options['allowedProtocols'] === [])->andReturnSelf();
        $pdf->shouldReceive('setPaper')->once()->with('a4', 'portrait')->andReturnSelf();
        $pdf->shouldReceive('loadView')->once()->andReturnSelf();
        $pdf->shouldReceive('output')->once()->andThrow(new \RuntimeException('Private internal path must never escape'));
        $this->app->instance('dompdf.wrapper', $pdf);
        try {
            app(RentalReceiptService::class)->generate($attempt->id);
            $this->fail('Rendering must fail safely.');
        } catch (RentalReceiptException $exception) {
            $this->assertSame('rendering_failed', $exception->classification);
            $this->assertStringNotContainsString('Private internal path', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    /** Optional private synthetic artifact, never a development database receipt or public file. */
    private function preview(string $filename, string $content): void
    {
        if (getenv('RECEIPT_TEST_PREVIEW') === '1') {
            $directory = storage_path('app/private/receipt-preview');
            File::ensureDirectoryExists($directory);
            File::put($directory.DIRECTORY_SEPARATOR.$filename, $content);
        }
    }
}
