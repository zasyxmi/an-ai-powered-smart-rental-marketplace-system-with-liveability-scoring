<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\AdminDashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminKpiStatisticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function application(Property $property, int $slots, string $status = 'approved'): RentalApplication
    {
        $tenant = User::factory()->tenant()->create();
        $application = RentalApplication::factory()->make(['property_id' => $property->id, 'tenant_profile_id' => $tenant->tenantProfile()->firstOrCreate()->id, 'requested_slots' => $slots, 'status' => $status]);
        unset($application['preferences']);
        $application->save();

        return $application;
    }

    private function occupy(RentalApplication $application, int $slots, bool $accepted = true): Rental
    {
        $rental = Rental::factory()->make(['rental_application_id' => $application->id, 'status' => 'active', 'occupied_slots' => $slots,
            'customer_id' => $application->tenantProfile->user_id, 'landlord_id' => $application->property->landlordProfile->user_id,
            'customer_accepted_at' => $accepted ? now() : null, 'activated_at' => $accepted ? now() : null]);
        unset($rental['deposit_amount'], $rental['service_fee']);
        $rental->save();

        return $rental;
    }

    public function test_marketplace_users_exclude_admin_and_split_period_roles_without_filtering_snapshot(): void
    {
        $this->freezeTime();
        User::factory()->admin()->create();
        User::factory()->tenant()->create(['created_at' => now()->subYears(2), 'account_status' => 'suspended']);
        User::factory()->tenant()->unverified()->create();
        User::factory()->landlord()->create();
        $recent = app(AdminDashboardService::class)->build('7d');
        $all = app(AdminDashboardService::class)->build('all');
        $this->assertSame(3, $recent['marketplaceUsers']);
        $this->assertArrayNotHasKey('admin', $recent['users']);
        $this->assertSame(2, $recent['newUsers']);
        $this->assertSame(1, (int) $recent['newUsersByRole']['tenant']);
        $this->assertSame(1, (int) $recent['newUsersByRole']['landlord']);
        $this->assertSame(3, $all['newUsers']);
        $this->assertSame($recent['users'], $all['users']);
        $this->assertSame(2, $recent['verifiedUsers']);
        $this->assertSame(1, $recent['unverifiedUsers']);
    }

    public function test_authoritative_slots_distinguish_reserved_from_occupied_and_do_not_double_count_conversion(): void
    {
        Http::fake([]);
        $property = Property::factory()->create(['status' => 'active', 'pricing_type' => 'per_pax', 'total_slots' => 10, 'occupied_slots' => 0, 'reserved_slots' => 0]);
        $this->occupy($this->application($property, 2), 2);
        $this->application($property, 3);
        $this->application($property, 4, 'rejected');
        $this->application($property, 4, 'pending');
        $data = app(AdminDashboardService::class)->build('30d');
        $this->assertSame(['total' => 10, 'occupied' => 2, 'reserved' => 3], $data['slots']);
        $this->assertEquals(20, $data['occupancy']);
        $this->assertSame(1, $data['capacityIssues']['projection_drift']);
        $this->assertSame(1, $data['activeTenancies']);
        $this->assertSame(1, (int) $data['applications']['pending']);
        $this->assertSame(1, $data['agreements']['accepted']);
        $this->assertSame(0, $property->fresh()->occupied_slots);
        Http::assertNothingSent();
    }

    public function test_full_reservation_is_not_fully_occupied_and_inactive_inventory_is_not_capacity(): void
    {
        $reserved = Property::factory()->create(['status' => 'full', 'total_slots' => 4, 'pricing_type' => 'fixed']);
        $this->application($reserved, 4);
        $full = Property::factory()->create(['status' => 'full', 'total_slots' => 6]);
        $this->occupy($this->application($full, 6), 6);
        Property::factory()->create(['status' => 'inactive', 'total_slots' => 100]);
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertSame(3, array_sum($data['properties']));
        $this->assertSame(1, $data['fullListings']);
        $this->assertSame(1, $data['fullyReservedListings']);
        $this->assertSame(0, $data['availableListings']);
        $this->assertSame(['total' => 10, 'occupied' => 6, 'reserved' => 4], $data['slots']);
        $this->assertEquals(60, $data['occupancy']);
    }

    public function test_inconsistent_capacity_is_unavailable_rather_than_clamped_or_repaired(): void
    {
        $property = Property::factory()->create(['status' => 'active', 'total_slots' => 1]);
        $this->application($property, 3);
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertFalse($data['capacityReliable']);
        $this->assertNull($data['occupancy']);
        $this->assertSame(1, $data['capacityIssues']['invalid']);
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.dashboard'))->assertOk()->assertSee('Capacity statistics unavailable');
        $this->assertSame(1, $property->fresh()->total_slots);
    }

    public function test_active_without_acceptance_is_reported_and_empty_capacity_remains_zero(): void
    {
        $property = Property::factory()->create(['status' => 'inactive']);
        $this->occupy($this->application($property, 1), 1, false);
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertSame(0, $data['activeTenancies']);
        $this->assertSame(1, $data['incompleteActiveTenancies']);
        $this->assertSame(0, $data['slots']['total']);
        $this->assertEquals(0, $data['occupancy']);
    }

    public function test_nonpositive_reservation_is_reported_even_when_aggregate_capacity_fits(): void
    {
        $property = Property::factory()->create(['total_slots' => 5, 'status' => 'active']);
        $this->application($property, 0);
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertFalse($data['capacityReliable']);
        $this->assertSame(1, $data['capacityIssues']['invalid']);
        $this->assertSame(0, $data['availableListings']);
    }

    public function test_period_uses_malaysia_midnight_and_excludes_future_registrations(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 00:30:00', 'Asia/Kuala_Lumpur'));
        $boundary = CarbonImmutable::parse('2026-11-23 00:00:00', 'Asia/Kuala_Lumpur')->timezone(config('app.timezone'));
        User::factory()->tenant()->create(['created_at' => $boundary->subSecond()]);
        User::factory()->tenant()->create(['created_at' => $boundary]);
        User::factory()->landlord()->create(['created_at' => now()->addDay()]);
        $data = app(AdminDashboardService::class)->build('7d');
        $this->assertSame(3, $data['marketplaceUsers']);
        $this->assertSame(1, $data['newUsers']);
    }

    public function test_available_inventory_excludes_ineligible_owner_and_keeps_valid_free_capacity(): void
    {
        Property::factory()->create(['total_slots' => 5, 'status' => 'active']);
        $blocked = Property::factory()->create(['total_slots' => 8, 'status' => 'active']);
        $blocked->landlordProfile->user->forceFill(['account_status' => 'suspended'])->save();
        Property::factory()->create(['total_slots' => 10, 'status' => 'archived']);
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertSame(3, array_sum($data['properties']));
        $this->assertSame(1, $data['availableListings']);
        $this->assertSame(['total' => 5, 'occupied' => 0, 'reserved' => 0], $data['slots']);
    }
}
