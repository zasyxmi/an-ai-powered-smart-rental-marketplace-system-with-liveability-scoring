<?php

namespace Tests\Feature;

use App\Console\Commands\ProvisionAdmin;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\AdminDashboardService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArrayInput;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_dashboard_is_admin_only_and_does_not_make_external_requests(): void
    {
        Http::fake([]);
        $this->get('/admin/dashboard')->assertRedirect(route('admin.login'));
        foreach (['tenant', 'landlord'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get('/admin/dashboard')->assertForbidden();
        }
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/admin/dashboard')->assertOk()->assertSee('Marketplace Overview')->assertSee('Admin Portal')->assertDontSee($admin->email)->assertSee('User Management');
        $this->get('/admin/dashboard?range=invalid')->assertSessionHasErrors('range');
        $this->getJson(route('admin.dashboard', ['range' => ['7d']]))->assertUnprocessable()->assertJsonValidationErrors('range');
        Http::assertNothingSent();
    }

    public function test_snapshot_occupancy_and_period_registration_counts_are_distinct(): void
    {
        Http::fake([]);
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create(['created_at' => now()->subYears(2)]);
        $property = Property::factory()->create(['total_slots' => 10, 'occupied_slots' => 2, 'reserved_slots' => 3, 'status' => 'active']);
        $profile = $tenant->tenantProfile()->firstOrCreate();
        $occupiedApplication = RentalApplication::factory()->approved()->make(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'requested_slots' => 2]);
        unset($occupiedApplication['preferences']);
        $occupiedApplication->save();
        $rental = Rental::factory()->make(['rental_application_id' => $occupiedApplication->id, 'status' => 'active', 'occupied_slots' => 2,
            'customer_id' => $tenant->id, 'landlord_id' => $property->landlordProfile->user_id, 'customer_accepted_at' => now(), 'activated_at' => now()]);
        unset($rental['deposit_amount'], $rental['service_fee']);
        $rental->save();
        $reservedApplication = RentalApplication::factory()->approved()->make(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'requested_slots' => 3]);
        unset($reservedApplication['preferences']);
        $reservedApplication->save();
        $data = app(AdminDashboardService::class)->build('7d');
        $this->assertSame(1, (int) $data['users']['tenant']);
        $this->assertSame(2, $data['slots']['occupied']);
        $this->assertSame(3, $data['slots']['reserved']);
        $this->assertEquals(20, $data['occupancy']);
        $this->assertSame(0, $data['financial']['gross']);
        $this->assertSame('0.00', $data['outstanding']);
        $all = app(AdminDashboardService::class)->build('all');
        $this->assertSame(1, $data['newUsers']);
        $this->assertSame(2, $all['newUsers']);
        $this->assertSame($data['slots'], $all['slots']);
        $before = $property->fresh()->getRawOriginal();
        $this->actingAs($admin)->get('/admin/dashboard?range=all')->assertOk()->assertSee('Demo transactions');
        $this->assertEquals($before, $property->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public function test_empty_marketplace_renders_zero_capacity_and_safe_empty_state(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/admin/dashboard')->assertOk()->assertSee('No recent activities.')->assertSee('No rental slots available for analysis.');
        $this->artisan('admin:provision')->assertExitCode(1);
    }

    public function test_provisioning_creates_only_a_new_confirmed_local_fixture_account(): void
    {
        $this->app['env'] = 'local';
        $command = \Mockery::mock(ProvisionAdmin::class)->makePartial();
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput([]));
        $command->shouldReceive('ask')->with('Full name')->once()->andReturn('Synthetic Administrator');
        $command->shouldReceive('ask')->with('Email address')->once()->andReturn('synthetic-admin@example.test');
        $command->shouldReceive('secret')->with('Password')->once()->andReturn('SyntheticPassword9');
        $command->shouldReceive('secret')->with('Confirm password')->once()->andReturn('SyntheticPassword9');
        $command->shouldReceive('confirm')->once()->andReturn(true);
        $command->shouldReceive('info')->once();
        $this->assertSame(0, $command->handle());
        $user = User::where('email', 'synthetic-admin@example.test')->firstOrFail();
        $this->assertSame('admin', $user->role);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue(Hash::check('SyntheticPassword9', $user->password));
    }

    public function test_invalid_or_existing_email_cannot_provision_or_promote_an_account(): void
    {
        $existing = User::factory()->tenant()->create(['email' => 'existing@example.test']);
        $this->app['env'] = 'local';
        foreach ([['not-an-email', 'weak', 'mismatch'], ['existing@example.test', 'SyntheticPassword9', 'SyntheticPassword9']] as [$email, $password, $confirmation]) {
            $command = \Mockery::mock(ProvisionAdmin::class)->makePartial();
            $command->setLaravel($this->app);
            $command->setInput(new ArrayInput([]));
            $command->shouldReceive('ask')->with('Full name')->andReturn('Synthetic Administrator');
            $command->shouldReceive('ask')->with('Email address')->andReturn($email);
            $command->shouldReceive('secret')->with('Password')->andReturn($password);
            $command->shouldReceive('secret')->with('Confirm password')->andReturn($confirmation);
            $command->shouldReceive('error')->atLeast()->once();
            $command->shouldNotReceive('confirm');
            $this->assertSame(1, $command->handle());
            $this->assertSame(1, User::count());
            $this->assertSame('tenant', $existing->fresh()->role);
        }
    }
}
