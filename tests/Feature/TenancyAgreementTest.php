<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TenancyAgreementTest extends TestCase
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

    private function proposal(): Rental
    {
        $p = Property::factory()->create();
        $customer = User::factory()->create();
        $this->actingAs($customer)->post(route('properties.apply.store', $p), ['move_in_date' => '2026-12-01', 'duration_months' => 12, 'requested_slots' => 1])->assertSessionHas('success');
        $a = RentalApplication::latest('id')->firstOrFail();
        $this->actingAs($p->landlordProfile->user)->patch(route('landlord.applications.update', $a), ['decision' => 'approve'])->assertRedirect();
        $this->post(route('landlord.tenancies.store', $a), ['start_date' => '2026-12-01', 'duration_months' => 12, 'monthly_rent' => '850.00', 'payment_due_day' => 1, 'first_payment_due_date' => '2026-12-01'])->assertRedirect();

        return Rental::latest('id')->firstOrFail();
    }

    private function decision(Rental $r, string $choice = 'accept'): array
    {
        return ['decision' => $choice, 'agreement_hash' => $r->agreement_hash, 'agreement_version' => $r->agreement_version] + ($choice === 'accept' ? ['acknowledged' => 1] : []);
    }

    public function test_snapshot_listing_acceptance_activation_and_monthly_payments_remain_separate(): void
    {
        $r = $this->proposal();
        $this->assertNotNull($r->agreement_reference);
        $this->assertCount(12, $r->agreement_snapshot['terms']['schedule']);
        $snapshot = $r->agreement_snapshot;
        $r->property->forceFill(['title' => 'Edited title'])->save();
        $this->actingAs($r->customer)->get(route('agreements.index'))->assertOk()->assertSee($r->agreement_reference);
        $this->get(route('agreements.show', $r))->assertOk()->assertSee('not payable upfront')->assertDontSee('Edited title');
        $this->patch(route('agreements.update', $r), $this->decision($r) + ['status' => 'declined', 'monthly_rent' => 1])->assertRedirect();
        $r->refresh();
        $this->assertSame('active', $r->status);
        $this->assertSame('full', $r->property->status);
        $this->assertNotNull($r->activated_at);
        $this->assertNotNull($r->customer_accepted_at);
        $this->assertSame($r->agreement_hash, $r->accepted_agreement_hash);
        $this->assertSame($snapshot, $r->agreement_snapshot);
        $this->assertDatabaseCount('rental_payment_schedules', 12);
        $this->assertSame(0, RentalPaymentSchedule::whereNotNull('paid_at')->count());
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(0, RentalPaymentSchedule::payable()->count());
        $this->patch(route('agreements.update', $r), $this->decision($r, 'decline'))->assertSessionHasErrors('agreement');
        $this->post(route('properties.apply.store', $r->property), ['move_in_date' => '2026-12-01', 'duration_months' => 12, 'requested_slots' => 1])->assertSessionHasErrors('application');
        $this->actingAs($r->landlord)->patch(route('landlord.properties.status', $r->property), ['status' => 'active'])->assertRedirect();
        Http::assertNothingSent();
    }

    public function test_decline_cancels_schedules_preserves_application_and_property_and_blocks_acceptance(): void
    {
        $r = $this->proposal();
        $before = $r->property->getAttributes();
        $this->actingAs($r->customer)->patch(route('agreements.update', $r), $this->decision($r, 'decline') + ['reason' => 'Dates unsuitable'])->assertRedirect();
        $r->refresh();
        $this->assertSame('declined', $r->status);
        $this->assertNotNull($r->declined_at);
        $this->assertNull($r->activated_at);
        $this->assertSame('approved', $r->rentalApplication->status);
        $before['reserved_slots'] = 0;
        $before['status'] = 'active';
        $this->assertSame($before, $r->property->getAttributes());
        $this->assertSame(['cancelled'], $r->paymentSchedules->pluck('status')->unique()->all());
        $this->assertSame(0, RentalPaymentSchedule::payable()->count());
        $this->patch(route('agreements.update', $r), $this->decision($r))->assertSessionHasErrors('agreement');
        $this->actingAs($r->landlord)->get(route('agreements.show', $r))->assertOk()->assertSee('Declined')->assertSee('Dates unsuitable')->assertDontSee('Accept Agreement');
    }

    public function test_acknowledgement_stale_versions_ownership_and_dates_are_checked(): void
    {
        $r = $this->proposal();
        $url = route('agreements.update', $r);
        $this->actingAs($r->landlord)->patch($url, $this->decision($r))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('agreements.show', $r))->assertNotFound();
        $this->patch($url, $this->decision($r))->assertNotFound();
        $this->actingAs(Property::factory()->create()->landlordProfile->user)->get(route('agreements.show', $r))->assertNotFound();
        $this->actingAs($r->customer);
        $data = $this->decision($r);
        unset($data['acknowledged']);
        $this->patch($url, $data)->assertSessionHasErrors('acknowledged');
        $this->patch($url, array_replace($this->decision($r), ['agreement_hash' => str_repeat('a', 64)]))->assertSessionHasErrors('agreement');
        $this->travelTo(CarbonImmutable::parse('2026-12-02'));
        $this->patch($url, $this->decision($r))->assertSessionHasErrors('start_date');
        $this->assertSame('awaiting_acceptance', $r->fresh()->status);
    }

    public function test_modified_schedule_and_unavailable_property_prevent_activation(): void
    {
        $r = $this->proposal();
        $this->actingAs($r->customer);
        $row = $r->paymentSchedules->first();
        $row->amount_due = '1.00';
        $row->save();
        $this->patch(route('agreements.update', $r), $this->decision($r))->assertSessionHasErrors('agreement');
        $this->assertSame('full', $r->property->status);
        $row->amount_due = '850.00';
        $row->save();
        $r->property->forceFill(['status' => 'inactive'])->save();
        $this->patch(route('agreements.update', $r), $this->decision($r))->assertSessionHasErrors('agreement');
    }

    public function test_activation_failure_rolls_back_acceptance_and_schedule_changes(): void
    {
        $r = $this->proposal();
        Property::updating(function (Property $property): void {
            if ($property->occupied_slots > 0) {
                throw new \RuntimeException('Activation failure');
            }
        });
        try {
            $this->actingAs($r->customer)->patch(route('agreements.update', $r), $this->decision($r))->assertStatus(500);
            $r->refresh();
            $this->assertSame('awaiting_acceptance', $r->status);
            $this->assertNull($r->customer_accepted_at);
            $this->assertSame('full', $r->property->status);
            $this->assertSame(['scheduled'], $r->paymentSchedules->pluck('status')->unique()->all());
        } finally {
            Property::flushEventListeners();
            Property::clearBootedModels();
        }
    }

    public function test_conflicting_activation_and_accepted_term_mutation_are_blocked(): void
    {
        $first = $this->proposal();
        $other = $this->proposal();
        $other->rentalApplication->forceFill(['property_id' => $first->property_id])->save();
        $other->forceFill(['status' => 'active'])->save();
        $this->actingAs($first->customer)->patch(route('agreements.update', $first), $this->decision($first))->assertSessionHasErrors('capacity');
        $this->assertSame('awaiting_acceptance', $first->fresh()->status);
        $other->status = 'completed';
        $other->save();
        $this->patch(route('agreements.update', $first), $this->decision($first))->assertRedirect();
        $first->refresh();
        $snapshot = $first->agreement_snapshot;
        $first->property->forceFill(['title' => 'Changed after acceptance'])->save();
        $this->assertSame($snapshot, $first->fresh()->agreement_snapshot);
        $this->expectException(\LogicException::class);
        $first->monthly_rent = '1.00';
        $first->save();
    }

    public function test_acceptance_on_start_date_marks_only_current_charge_unpaid(): void
    {
        $rental = $this->proposal();
        $this->travelTo(CarbonImmutable::parse('2026-12-01'));
        $this->actingAs($rental->customer)->patch(route('agreements.update', $rental), $this->decision($rental))->assertRedirect();
        $this->assertSame(1, RentalPaymentSchedule::payable()->count());
        $this->assertSame(11, $rental->paymentSchedules()->where('status', 'scheduled')->count());
        $this->assertSame(0, $rental->paymentSchedules()->whereNotNull('paid_at')->count());
        $this->assertDatabaseCount('payments', 0);
    }
}
