<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\LandlordPropertyService;
use App\Services\SlotAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SlotBasedRentalTest extends TestCase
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
        Schema::table('property_images', function (Blueprint $table): void {
            if (! Schema::hasColumn('property_images', 'is_cover')) {
                $table->boolean('is_cover')->default(false);
            }
        });
    }

    private function apply(Property $p, int $slots = 1): RentalApplication
    {
        $this->actingAs(User::factory()->create())->post(route('properties.apply.store', $p), ['move_in_date' => '2026-12-01', 'duration_months' => 12, 'requested_slots' => $slots])->assertSessionHas('success');

        return RentalApplication::latest('id')->firstOrFail();
    }

    private function approve(RentalApplication $a): void
    {
        $this->actingAs($a->property->landlordProfile->user)->patch(route('landlord.applications.update', $a), ['decision' => 'approve'])->assertRedirect();
    }

    private function proposal(RentalApplication $a): Rental
    {
        $this->actingAs($a->property->landlordProfile->user)->post(route('landlord.tenancies.store', $a), ['start_date' => '2026-12-01', 'duration_months' => 12, 'monthly_rent' => '850.00', 'payment_due_day' => 1, 'first_payment_due_date' => '2026-12-01'])->assertRedirect();

        return Rental::latest('id')->firstOrFail();
    }

    private function decide(Rental $r, string $decision): void
    {
        $this->actingAs($r->customer)->patch(route('agreements.update', $r), ['decision' => $decision, 'agreement_version' => $r->agreement_version, 'agreement_hash' => $r->agreement_hash] + ($decision === 'accept' ? ['acknowledged' => 1] : []))->assertRedirect();
    }

    public function test_multiple_reservations_and_active_tenancies_never_double_count_and_full_acceptance_works(): void
    {
        $p = Property::factory()->create(['total_slots' => 4]);
        $a = $this->apply($p, 2);
        $b = $this->apply($p, 2);
        $extra = $this->apply($p, 1);
        $this->assertSame(0, $p->fresh()->reserved_slots);
        $this->approve($a);
        $this->assertSame(2, $p->fresh()->reserved_slots);
        $this->approve($b);
        $this->assertSame('full', $p->fresh()->status);
        $this->actingAs($p->landlordProfile->user)->patch(route('landlord.applications.update', $extra), ['decision' => 'approve'])->assertConflict();
        $this->assertSame('pending', $extra->fresh()->status);
        $first = $this->proposal($a);
        $second = $this->proposal($b);
        $this->assertSame(4, $p->fresh()->reserved_slots);
        $this->decide($first, 'accept');
        $this->assertSame(2, $p->fresh()->occupied_slots);
        $this->assertSame(2, $p->fresh()->reserved_slots);
        $this->decide($second, 'accept');
        $p->refresh();
        $this->assertSame(4, $p->occupied_slots);
        $this->assertSame(0, $p->reserved_slots);
        $this->assertSame('full', $p->status);
        $this->assertDatabaseCount('rentals', 2);
        $this->assertDatabaseCount('rental_payment_schedules', 24);
        $this->assertSame(0, $first->payments()->count());
        $this->assertSame('10200.00', $first->fresh()->total_contractual_rent);
        $this->actingAs(User::factory()->create())->post(route('properties.apply.store', $p), ['move_in_date' => '2026-12-01', 'duration_months' => 12, 'requested_slots' => 1])->assertNotFound();
    }

    public function test_partial_occupation_stays_available_and_decline_releases_exactly_once_and_allows_reapplication(): void
    {
        $p = Property::factory()->create(['total_slots' => 4]);
        $a = $this->apply($p, 2);
        $this->approve($a);
        $first = $this->proposal($a);
        $this->decide($first, 'accept');
        $this->assertSame('active', $p->fresh()->status);
        $this->assertTrue(Property::publiclyListed()->whereKey($p->id)->exists());
        $b = $this->apply($p, 2);
        $customer = $b->tenantProfile->user;
        $this->approve($b);
        $r = $this->proposal($b);
        $this->decide($r, 'decline');
        $p->refresh();
        $this->assertSame('active', $p->status);
        $this->assertSame(2, $p->occupied_slots);
        $this->assertSame(0, $p->reserved_slots);
        $this->assertNotNull($b->fresh()->reservation_released_at);
        $this->assertSame('approved', $b->fresh()->status);
        $this->actingAs($customer)->patch(route('agreements.update', $r), ['decision' => 'decline', 'agreement_hash' => $r->agreement_hash, 'agreement_version' => $r->agreement_version])->assertSessionHasErrors('agreement');
        $this->assertSame(0, $p->fresh()->reserved_slots);
        $this->post(route('properties.apply.store', $p), ['move_in_date' => '2026-12-01', 'duration_months' => 12, 'requested_slots' => 2])->assertSessionHas('success');
        $this->assertSame(0, $p->fresh()->reserved_slots);
        $this->actingAs(User::factory()->create())->post(route('properties.apply.store', $p), ['move_in_date' => '2026-12-01', 'duration_months' => 12, 'requested_slots' => 3])->assertSessionHasErrors('requested_slots');
    }

    public function test_capacity_changes_preserve_publication_and_reject_reduction_below_reservations(): void
    {
        $p = Property::factory()->create(['total_slots' => 2]);
        $a = $this->apply($p, 2);
        $this->approve($a);
        $owner = $p->landlordProfile->user;
        $this->actingAs($owner)->patch(route('landlord.properties.status', $p), ['status' => 'inactive'])->assertRedirect();
        $this->assertSame('inactive', $p->fresh()->status);
        try {
            app(LandlordPropertyService::class)->save($owner, ['total_slots' => 1, 'platform_fee' => 0, 'rules' => []], $p->fresh());
            $this->fail('Capacity reduction should fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('total_slots', $e->errors());
        }
        app(LandlordPropertyService::class)->save($owner, ['total_slots' => 4, 'platform_fee' => 0, 'rules' => []], $p->fresh());
        $this->assertSame('inactive', $p->fresh()->status);
        $this->patch(route('landlord.properties.status', $p), ['status' => 'active'])->assertRedirect();
        $this->assertSame('active', $p->fresh()->status);
        $this->assertSame(2, $p->fresh()->reserved_slots);
        app(LandlordPropertyService::class)->save($owner, ['total_slots' => 2, 'platform_fee' => 0, 'rules' => []], $p->fresh());
        $this->assertSame('full', $p->fresh()->status);
        app(LandlordPropertyService::class)->save($owner, ['total_slots' => 3, 'platform_fee' => 0, 'rules' => []], $p->fresh());
        $this->assertSame('active', $p->fresh()->status);
    }

    public function test_overcapacity_is_reported_and_terminal_tenancy_does_not_consume_slots(): void
    {
        $p = Property::factory()->create(['total_slots' => 1]);
        $a = $this->apply($p, 1);
        $this->approve($a);
        $r = $this->proposal($a);
        $this->decide($r, 'accept');
        $r->status = 'completed';
        $r->save();
        DB::transaction(fn () => app(SlotAvailabilityService::class)->sync($p->fresh()));
        $this->assertSame(0, $p->fresh()->occupied_slots);
        $this->assertSame('active', $p->fresh()->status);
        $a->reservation_released_at = null;
        $a->save();
        $r->status = 'active';
        $r->save();
        $p->total_slots = 0;
        $p->save();
        $this->expectException(ValidationException::class);
        app(SlotAvailabilityService::class)->calculate($p);
    }

    public function test_legacy_rented_reconciliation_uses_actual_rows_and_preserves_private_states(): void
    {
        $p = Property::factory()->create(['total_slots' => 4]);
        $a = $this->apply($p, 2);
        $this->approve($a);
        $r = $this->proposal($a);
        $this->decide($r, 'accept');
        $snapshot = $r->agreement_snapshot;
        $p->forceFill(['status' => 'rented', 'occupied_slots' => 0, 'reserved_slots' => 0])->save();
        $hidden = Property::factory()->create(['status' => 'inactive', 'total_slots' => 2]);
        $migration = require database_path('migrations/2026_11_19_085437_reconcile_slot_based_property_capacity.php');
        $migration->up();
        $this->assertSame('active', $p->fresh()->status);
        $this->assertSame(2, $p->fresh()->occupied_slots);
        $this->assertSame('inactive', $hidden->fresh()->status);
        $this->assertSame($snapshot, $r->fresh()->agreement_snapshot);
        $this->assertSame(12, $r->paymentSchedules()->count());
    }
}
