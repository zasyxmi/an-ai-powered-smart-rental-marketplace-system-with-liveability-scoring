<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\AdminDashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminDashboardChartsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_registration_series_are_role_scoped_zero_filled_and_follow_malaysia_days(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00', 'Asia/Kuala_Lumpur'));
        User::factory()->admin()->create();
        User::factory()->tenant()->create(['created_at' => CarbonImmutable::parse('2026-11-23 00:00', 'Asia/Kuala_Lumpur')->timezone(config('app.timezone'))]);
        User::factory()->landlord()->create(['created_at' => now()]);
        User::factory()->tenant()->create(['created_at' => now()->subYears(2)]);
        $data = app(AdminDashboardService::class)->build('7d');
        $chart = $data['charts']['registrations'];
        $this->assertSame(['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27', '2026-11-28', '2026-11-29'], $chart['keys']);
        $this->assertSame([1, 0, 0, 0, 0, 0, 0], $chart['datasets'][0]['data']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 1], $chart['datasets'][1]['data']);
        $this->assertSame($data['newUsers'], array_sum($chart['datasets'][0]['data']) + array_sum($chart['datasets'][1]['data']));
        $all = app(AdminDashboardService::class)->build('all');
        $this->assertSame('2024-11', $all['charts']['registrations']['keys'][0]);
        $this->assertSame([2, 1], $data['charts']['users']['values']);
        $this->assertSame($data['charts']['users'], $all['charts']['users']);
        $this->assertSame(3, array_sum($all['charts']['registrations']['datasets'][0]['data']) + array_sum($all['charts']['registrations']['datasets'][1]['data']));
    }

    public function test_reservations_and_applications_match_kpis_without_treating_approval_as_occupation(): void
    {
        $property = Property::factory()->create(['total_slots' => 5, 'status' => 'active']);
        $tenant = User::factory()->tenant()->create();
        foreach (['pending', 'approved', 'rejected'] as $status) {
            $application = RentalApplication::factory()->make(['property_id' => $property->id, 'tenant_profile_id' => $tenant->tenantProfile()->firstOrCreate()->id, 'requested_slots' => 2, 'status' => $status]);
            unset($application['preferences']);
            $application->save();
        }
        $before = $property->fresh()->getRawOriginal();
        $data = app(AdminDashboardService::class)->build('7d');
        $this->assertSame([0, 2, 3], $data['charts']['occupancy']['values']);
        $this->assertSame($data['slots']['total'], array_sum($data['charts']['occupancy']['values']));
        $this->assertSame(['Approved' => 1, 'Pending' => 1, 'Rejected' => 1], array_combine($data['charts']['applications']['labels'], $data['charts']['applications']['values']));
        $this->assertSame(0, $data['activeTenancies']);
        $this->assertSame($before, $property->fresh()->getRawOriginal());
        $this->assertSame($data['charts']['occupancy'], app(AdminDashboardService::class)->build('all')['charts']['occupancy']);
    }

    public function test_empty_datasets_have_honest_states_and_only_safe_aggregates_are_serialized(): void
    {
        Http::fake([]);
        $admin = User::factory()->admin()->create();
        $response = $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('No user registrations during this period.')->assertSee('No marketplace users yet.')
            ->assertSee('No rental slots available for analysis.')->assertSee('No rental applications yet.')
            ->assertSee('Financial activity details');
        preg_match('/<script type="application\/json" id="admin-chart-data">(.*?)<\/script>/s', $response->getContent(), $matches);
        $charts = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['registrations', 'users', 'occupancy', 'applications'], array_keys($charts));
        $this->assertSame([0, 0], $charts['users']['values']);
        $this->assertSame([0, 0, 0], $charts['occupancy']['values']);
        $this->assertStringNotContainsString($admin->email, $matches[1]);
        $this->assertStringNotContainsString('password', $matches[1]);
        $this->assertStringNotContainsString('sender_id', $matches[1]);
        Http::assertNothingSent();
    }

    public function test_invalid_capacity_is_not_serialized_as_a_misleading_doughnut(): void
    {
        Property::factory()->create(['total_slots' => 0, 'status' => 'active']);
        $data = app(AdminDashboardService::class)->build('all');
        $this->assertFalse($data['charts']['occupancy']['available']);
        $this->assertSame([], $data['charts']['occupancy']['values']);
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.dashboard'))->assertOk()->assertSee('Capacity statistics unavailable');
    }
}
