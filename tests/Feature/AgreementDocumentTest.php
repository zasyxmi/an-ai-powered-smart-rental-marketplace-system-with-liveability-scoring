<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\MonthlyRentalScheduleService;
use App\Services\RentalPricingService;
use App\Services\TenancyAgreementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AgreementDocumentTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_profile_endpoint_preserves_recorded_agreement_names_and_hash(): void
    {
        $rental = $this->agreement();
        $snapshot = $rental->agreement_snapshot;
        $hash = $rental->agreement_hash;
        $this->actingAs($rental->customer)->patch('/tenant/profile', ['name' => 'Changed Current Name', 'phone' => '+60123456789'])->assertSessionHasNoErrors();
        $this->assertSame($snapshot, $rental->fresh()->agreement_snapshot);
        $this->assertSame($hash, $rental->fresh()->agreement_hash);
        $this->assertStringContainsString($snapshot['customer']['name'], view('agreements._document', ['rental' => $rental->fresh()])->render());
    }

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake([]);
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-19T10:00:00+08:00'));
    }

    private function agreement(string $type = 'fixed', bool $pricing = true): Rental
    {
        $property = Property::factory()->create(['title' => 'Recorded Lakeview Home', 'total_slots' => 4, 'monthly_rent' => '230.00', 'pricing_type' => $type]);
        $tenant = User::factory()->create();
        $profile = $tenant->tenantProfile()->create([]);
        $quote = app(RentalPricingService::class)->calculate($type, '230.00', 2, 4);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved', 'requested_slots' => 2, 'duration_months' => 4, 'move_in_date' => '2026-12-01'])->save();
        $terms = app(MonthlyRentalScheduleService::class)->build(['start_date' => '2026-12-01', 'duration_months' => 4, 'monthly_rent' => $quote['monthly_rent'], 'payment_due_day' => 1, 'first_payment_due_date' => '2026-12-01']);
        $schedule = $terms['schedule'];
        unset($terms['schedule']);
        $rental = new Rental;
        $rental->forceFill($terms + ['rental_application_id' => $application->id, 'property_id' => $property->id, 'landlord_id' => $property->landlordProfile->user_id, 'customer_id' => $tenant->id, 'occupied_slots' => 2, 'status' => 'awaiting_acceptance',
            'pricing_snapshot' => $pricing ? ['application_pricing' => $quote, 'final_monthly_rent' => $quote['monthly_rent'], 'negotiated' => false] : null])->save();
        foreach ($schedule as $row) {
            $bill = new RentalPaymentSchedule;
            $bill->forceFill($row + ['rental_id' => $rental->id])->save();
        }
        app(TenancyAgreementService::class)->snapshot($rental);

        return $rental->fresh();
    }

    public function test_both_roles_see_identical_recorded_document_and_only_tenant_has_decisions(): void
    {
        $rental = $this->agreement();
        $before = $rental->getAttributes();
        $tenant = $this->actingAs($rental->customer)->get(route('agreements.show', $rental))->assertOk()->assertSee('Review Tenancy Agreement')->assertSee('Accept Agreement')->assertSee('Decline Agreement')->assertSee('data-print-agreement', false);
        $landlord = $this->actingAs($rental->landlord)->get(route('agreements.show', $rental))->assertOk()->assertDontSee('Accept Agreement')->assertDontSee('Decline Agreement')->assertSee('Back to Manage Tenancy');
        preg_match('~<article class="agreement-document".*?</article>~s', $tenant->getContent(), $tenantDocument);
        preg_match('~<article class="agreement-document".*?</article>~s', $landlord->getContent(), $landlordDocument);
        $this->assertNotEmpty($tenantDocument);
        $this->assertSame($tenantDocument[0], $landlordDocument[0]);
        $this->offlineFixture($tenant->getContent(), 'agreement-tenant');
        $this->offlineFixture($landlord->getContent(), 'agreement-landlord');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]+name="acknowledged"[^>]+checked/', $tenant->getContent());
        foreach ($rental->agreement_snapshot['conditions'] as $condition) {
            $tenant->assertSee($condition);
        }
        $this->assertSame($before, $rental->fresh()->getAttributes());
        $this->assertDatabaseCount('rental_payment_schedules', 4);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    #[DataProvider('pricingTypes')]
    public function test_recorded_pricing_is_displayed_without_new_multiplication(string $type, string $monthly, string $total): void
    {
        $rental = $this->agreement($type);
        $this->actingAs($rental->customer)->get(route('agreements.show', $rental))->assertOk()->assertSee('MYR '.$monthly)->assertSee('MYR '.$total)->assertSee('230.00')->assertSee($type === 'per_pax' ? 'Per Pax pricing' : 'Fixed Price per tenancy')->assertSee('not payable upfront');
        Http::assertNothingSent();
    }

    public static function pricingTypes(): array
    {
        return [['per_pax', '460.00', '1840.00'], ['fixed', '230.00', '920.00']];
    }

    public function test_accepted_document_is_read_only_and_snapshot_survives_listing_edits(): void
    {
        $rental = $this->agreement('per_pax');
        $snapshot = $rental->agreement_snapshot;
        $this->actingAs($rental->customer)->patch(route('agreements.update', $rental), ['decision' => 'accept', 'acknowledged' => 1, 'agreement_hash' => $rental->agreement_hash, 'agreement_version' => $rental->agreement_version])->assertRedirect();
        $rental = $rental->fresh();
        $rental->property->update(['title' => 'MUTABLE NEW TITLE', 'monthly_rent' => '999.00']);
        $before = $rental->getAttributes();
        $this->get(route('agreements.show', $rental))->assertOk()->assertSee('Accepted')->assertSee('Recorded Lakeview Home')->assertSee($rental->accepted_agreement_version)->assertDontSee('MUTABLE NEW TITLE')->assertDontSee('999.00')->assertDontSee('Accept Agreement')->assertDontSee('Decline Agreement');
        $this->assertSame($snapshot, $rental->fresh()->agreement_snapshot);
        $this->assertSame($before, $rental->fresh()->getAttributes());
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_missing_optional_pricing_has_honest_unavailable_state(): void
    {
        $rental = $this->agreement('fixed', false);
        $this->actingAs($rental->customer)->get(route('agreements.show', $rental))->assertOk()->assertSee('A pricing breakdown was not recorded')->assertSee('01.')->assertSee('07.')->assertSee('01 December 2026')->assertSee('Not recorded');
        Http::assertNothingSent();
    }

    public function test_declined_document_is_read_only_and_preserves_the_recorded_reason(): void
    {
        $rental = $this->agreement();
        $this->actingAs($rental->customer)->patch(route('agreements.update', $rental), [
            'decision' => 'decline', 'agreement_hash' => $rental->agreement_hash,
            'agreement_version' => $rental->agreement_version, 'reason' => 'The proposed dates do not work for me.',
        ])->assertRedirect();
        $this->get(route('agreements.show', $rental))->assertOk()->assertSee('Declined')
            ->assertSee('The proposed dates do not work for me.')->assertDontSee('Accept Agreement')->assertDontSee('Decline Agreement');
        $this->assertSame(['cancelled'], $rental->paymentSchedules()->pluck('status')->unique()->values()->all());
        Http::assertNothingSent();
    }

    public function test_optional_reference_and_issue_metadata_are_not_fabricated(): void
    {
        $rental = clone $this->agreement('fixed', false);
        $rental->agreement_reference = null;
        $rental->agreement_created_at = null;
        $html = view('agreements._document', ['rental' => $rental])->render();
        $this->assertStringContainsString('Agreement reference: Not recorded', $html);
        $this->assertStringContainsString('Issued: Not recorded', $html);
        $this->assertStringContainsString('A pricing breakdown was not recorded', $html);
        Http::assertNothingSent();
    }

    public function test_other_users_cannot_read_or_accept_the_document(): void
    {
        $rental = $this->agreement();
        $this->get(route('agreements.show', $rental))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('agreements.show', $rental))->assertNotFound();
        $this->actingAs(User::factory()->landlord()->create())->get(route('agreements.show', $rental))->assertNotFound();
        $this->actingAs($rental->landlord)->patch(route('agreements.update', $rental), ['decision' => 'accept'])->assertForbidden();
        $this->assertSame('awaiting_acceptance', $rental->fresh()->status);
        Http::assertNothingSent();
    }

    private function offlineFixture(string $html, string $name): void
    {
        $html = preg_replace('~<script\b[^>]*>.*?</script>~s', '', $html);
        $html = preg_replace('~<link\b[^>]*>~', '', $html);
        $html = str_replace('</head>', '<style>'.file_get_contents(public_path('vendor/bootstrap/bootstrap.min.css')).file_get_contents(public_path('css/smart-rental.css')).'</style></head>', $html);
        $html = str_replace('<head>', '<head><meta http-equiv="Content-Security-Policy" content="default-src &#39;none&#39;; style-src &#39;unsafe-inline&#39;; img-src data:;">', $html);
        if (! is_dir(storage_path('framework/testing'))) {
            mkdir(storage_path('framework/testing'), 0777, true);
        }
        file_put_contents(storage_path('framework/testing/'.$name.'.html'), $html);
    }
}
