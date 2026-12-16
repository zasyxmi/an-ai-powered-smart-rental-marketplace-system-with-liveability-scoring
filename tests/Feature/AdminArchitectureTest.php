<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DashboardController;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminArchitectureTest extends TestCase
{
    public function test_admin_routes_are_unique_and_keep_existing_authentication_boundaries(): void
    {
        $adminRoutes = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with($route->getName() ?? '', 'admin.'));
        $this->assertSame($adminRoutes->count(), $adminRoutes->pluck('action.as')->unique()->count());
        $dashboard = Route::getRoutes()->getByName('admin.dashboard');
        $this->assertSame('admin/dashboard', $dashboard->uri());
        $this->assertSame(DashboardController::class, $dashboard->getActionName());
        foreach ($adminRoutes as $route) {
            $required = in_array($route->getName(), ['admin.login', 'admin.login.store'], true)
                ? ['guest'] : ['auth', 'active', 'admin'];
            foreach ($required as $middleware) {
                $this->assertContains($middleware, $route->gatherMiddleware());
            }
        }
    }

    public function test_role_allowlists_do_not_make_administrative_fields_mass_assignable(): void
    {
        $this->assertSame(['tenant', 'landlord', 'admin'], User::ROLES);
        $this->assertNotContains(User::ROLE_ADMIN, User::MARKETPLACE_ROLES);
        $user = new User;
        foreach (['role', 'account_status', 'email_verified_at', 'id'] as $field) {
            $this->assertFalse($user->isFillable($field));
        }
    }
}
