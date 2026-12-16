<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\MonthlyRentalScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MonthlyTenancyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Isolated SQLite required.');
        }Mail::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-19'));
    }

    private function terms(): array
    {
        return ['start_date' => '2026-12-01', 'duration_months' => 12, 'monthly_rent' => '850.00', 'payment_due_day' => 1, 'first_payment_due_date' => '2026-12-01'];
    }

    private function application(): RentalApplication
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create())->post(route('properties.apply.store', $property), ['move_in_date' => '2026-12-01', 'duration_months' => 12, 'requested_slots' => 1])->assertSessionHas('success');
        $a = RentalApplication::sole();
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $a), ['decision' => 'approve'])->assertRedirect();

        return $a->fresh();
    }

    public function test_preparation_generates_twelve_scheduled_charges_without_activating_or_changing_property(): void
    {
        $a = $this->application();
        $before = $a->property->getAttributes();
        $this->get(route('landlord.tenancies.create', $a))->assertOk();
        $this->post(route('landlord.tenancies.preview', $a), $this->terms())->assertOk()->assertSee('10200.00');
        $this->assertDatabaseCount('rentals', 0);
        $this->post(route('landlord.tenancies.store', $a), $this->terms() + ['status' => 'active', 'customer_id' => 999, 'total_contractual_rent' => 1])->assertRedirect();
        $r = Rental::sole();
        $this->assertSame('awaiting_acceptance', $r->status);
        $this->assertSame('10200.00', $r->total_contractual_rent);
        $this->assertSame('2027-11-30', $r->end_date->toDateString());
        $this->assertNull($r->activated_at);
        $this->assertNull($r->customer_accepted_at);
        $this->assertSame($a->tenantProfile->user_id, $r->customer_id);
        $this->assertSame($a->property->landlordProfile->user_id, $r->landlord_id);
        $this->assertCount(12, $r->paymentSchedules);
        $this->assertSame(1020000, $r->paymentSchedules->sum(fn ($s) => (int) str_replace('.', '', $s->amount_due)));
        $this->assertSame(['scheduled'], $r->paymentSchedules->pluck('status')->unique()->values()->all());
        $this->assertSame($before, $a->property->fresh()->getAttributes());
        $this->assertDatabaseCount('payments', 0);
        $this->post(route('landlord.tenancies.store', $a), $this->terms())->assertConflict();
        Http::assertNothingSent();
    }

    public function test_month_end_leap_year_and_mid_month_are_anchored_without_extra_charges(): void
    {
        $service = new MonthlyRentalScheduleService;
        foreach ([['2028-01-31', 31, '2028-02-29', '2028-03-30'], ['2027-01-31', 31, '2027-02-28', '2027-03-30'], ['2026-12-15', 15, '2027-01-15', '2027-02-14']] as [$start,$day,$second,$end]) {
            $result = $service->build(array_replace($this->terms(), ['start_date' => $start, 'duration_months' => 2, 'payment_due_day' => $day, 'first_payment_due_date' => $start]));
            $this->assertCount(2, $result['schedule']);
            $this->assertSame($second, $result['schedule'][1]['period_start']);
            $this->assertSame($end, $result['end_date']);
            $this->assertSame('1700.00', $result['total_contractual_rent']);
        }
    }

    public function test_validation_authorization_and_unapproved_applications(): void
    {
        $a = $this->application();
        $url = route('landlord.tenancies.store', $a);
        foreach ([['monthly_rent' => '0'], ['monthly_rent' => '1.001'], ['duration_months' => 0], ['duration_months' => 121], ['payment_due_day' => 32], ['first_payment_due_date' => '2026-11-30']] as $invalid) {
            $this->post($url, array_replace($this->terms(), $invalid))->assertSessionHasErrors(array_key_first($invalid));
        }
        $owner = $a->property->landlordProfile->user;
        $this->actingAs(User::factory()->create())->post($url, $this->terms())->assertForbidden();
        $this->actingAs(Property::factory()->create()->landlordProfile->user)->post($url, $this->terms())->assertNotFound();
        $this->actingAs($owner);
        foreach (['pending', 'rejected'] as $status) {
            $a->status = $status;
            $a->save();
            $this->post($url, $this->terms())->assertConflict();
        }$this->assertDatabaseCount('rentals', 0);
    }

    public function test_schedule_failure_rolls_back_the_entire_proposal(): void
    {
        $a = $this->application();
        RentalPaymentSchedule::creating(function (): void {
            throw new \RuntimeException('Schedule write failure');
        });
        try {
            $this->post(route('landlord.tenancies.store', $a), $this->terms())->assertStatus(500);
            $this->assertDatabaseCount('rentals', 0);
            $this->assertDatabaseCount('rental_payment_schedules', 0);
        } finally {
            RentalPaymentSchedule::flushEventListeners();
        }
    }

    public function test_billing_sequence_has_database_uniqueness(): void
    {
        $a = $this->application();
        $this->post(route('landlord.tenancies.store', $a), $this->terms())->assertRedirect();
        $copy = RentalPaymentSchedule::firstOrFail()->replicate();
        $this->expectException(QueryException::class);
        $copy->save();
    }

    public function test_due_day_after_mid_month_start_and_conflicting_proposals(): void
    {
        $schedule = (new MonthlyRentalScheduleService)->build(array_replace($this->terms(), ['start_date' => '2026-12-15', 'payment_due_day' => 1, 'first_payment_due_date' => '2027-01-01']));
        $this->assertSame('2027-01-01', $schedule['schedule'][0]['due_date']);
        $this->assertSame('2027-12-01', $schedule['schedule'][11]['due_date']);
        $this->assertSame('2027-12-14', $schedule['end_date']);
        $application = $this->application();
        $url = route('landlord.tenancies.store', $application);
        $application->property->forceFill(['status' => 'inactive'])->save();
        $this->post($url, $this->terms())->assertConflict();
        $application->property->forceFill(['status' => 'active'])->save();
        $existing = new Rental;
        $existing->forceFill(['rental_application_id' => $application->id, 'start_date' => '2026-12-01', 'monthly_rent' => '850.00', 'status' => 'active'])->save();
        $this->post($url, $this->terms())->assertConflict();
        $this->assertDatabaseCount('rentals', 1);
        $this->assertDatabaseCount('rental_payment_schedules', 0);
    }
}
