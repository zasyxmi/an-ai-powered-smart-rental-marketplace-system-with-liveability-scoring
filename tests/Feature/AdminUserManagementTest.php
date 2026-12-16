<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_active_administrators_can_open_user_management(): void
    {
        $url = route('admin.users.index');
        $this->get($url)->assertRedirectToRoute('admin.login');

        foreach (User::MARKETPLACE_ROLES as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get($url)->assertForbidden();
        }

        $this->actingAs(User::factory()->admin()->create(['account_status' => 'suspended']))
            ->get($url)->assertRedirectToRoute('admin.login');

        $tenant = User::factory()->tenant()->create(['email' => 'private-membership@example.test', 'remember_token' => 'private-synthetic-token']);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get($url)->assertOk()
            ->assertSee('<h1 class="h2 mb-1">User Management</h1>', false)
            ->assertSee('aria-current="page"', false)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee($tenant->email)
            ->assertDontSee($tenant->remember_token)
            ->assertDontSee($tenant->password);
        $this->get(route('admin.dashboard'))->assertOk();
    }

    public function test_managed_account_scope_and_target_policy_protect_other_accounts(): void
    {
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create();
        $landlord = User::factory()->landlord()->create(['account_status' => 'suspended']);
        $unsupported = User::factory()->create(['role' => 'service']);

        $this->assertSame([$tenant->id, $landlord->id], User::marketplaceAccounts()->orderBy('id')->pluck('id')->all());
        $gate = Gate::forUser($admin);
        $this->assertTrue($gate->allows('viewAny', User::class));
        foreach ([$tenant, $landlord] as $target) {
            $this->assertTrue($gate->allows('view', $target));
            $this->assertTrue($gate->allows('update', $target));
        }
        foreach ([$admin, $otherAdmin, $unsupported] as $target) {
            $this->assertFalse($gate->allows('view', $target));
            $this->assertFalse($gate->allows('update', $target));
        }
        $this->assertFalse(Gate::forUser($tenant)->allows('view', $landlord));
        $this->assertFalse(Gate::forUser($landlord)->allows('viewAny', User::class));
    }

    public function test_module_registers_only_supported_user_management_routes(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'admin/users'));
        $this->assertSame([
            'admin.users.avatar' => ['GET', 'HEAD'],
            'admin.users.edit' => ['GET', 'HEAD'],
            'admin.users.index' => ['GET', 'HEAD'],
            'admin.users.password-recovery.create' => ['GET', 'HEAD'],
            'admin.users.password-recovery.store' => ['POST'],
            'admin.users.show' => ['GET', 'HEAD'],
            'admin.users.status.edit' => ['GET', 'HEAD'],
            'admin.users.status.update' => ['PATCH'],
            'admin.users.update' => ['PATCH'],
        ], $routes->mapWithKeys(fn ($route) => [$route->getName() => $route->methods()])->sortKeys()->all());
        $this->actingAs(User::factory()->admin()->create());
        $this->post(route('admin.users.index'))->assertStatus(405);
        $this->get(route('admin.users.index').'/'.auth()->id())->assertNotFound();
    }
}
