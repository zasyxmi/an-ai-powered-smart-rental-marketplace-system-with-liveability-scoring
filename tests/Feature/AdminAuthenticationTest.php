<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AdminDashboardService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([]);
        Mail::fake();
    }

    public function test_admin_login_rotates_session_discards_untrusted_intended_url_and_uses_server_role(): void
    {
        $admin = User::factory()->admin()->create();
        $this->withSession(['marker' => 'keep', 'url.intended' => 'https://attacker.example/tenant/dashboard']);
        $before = session()->getId();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'password', 'role' => 'tenant'])->assertRedirectToRoute('admin.dashboard');
        $this->assertAuthenticatedAs($admin);
        $this->assertNotSame($before, session()->getId());
        $this->assertNull(session('url.intended'));
        $this->get('/login')->assertRedirectToRoute('dashboard');
        $this->get('/dashboard')->assertRedirectToRoute('admin.dashboard');
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_admin_json_denials_are_safe_and_occur_before_dashboard_queries(): void
    {
        config(['app.debug' => true]);
        $this->mock(AdminDashboardService::class)->shouldNotReceive('build');
        $this->getJson('/admin/dashboard')->assertUnauthorized()->assertJsonPath('message', 'Please sign in to continue.')->assertJsonMissingPath('trace');
        foreach (['tenant', 'landlord'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/admin/dashboard')->assertForbidden()
                ->assertExactJson(['message' => 'Access denied.'])->assertJsonMissingPath('exception');
        }
    }

    public function test_unexpected_admin_errors_do_not_expose_debug_details(): void
    {
        config(['app.debug' => true]);
        $this->mock(AdminDashboardService::class)->shouldReceive('build')->once()->andThrow(new \RuntimeException('Synthetic database diagnostic'));
        $this->actingAs(User::factory()->admin()->create())->getJson('/admin/dashboard')->assertStatus(503)
            ->assertExactJson(['message' => 'The admin portal is temporarily unavailable.'])->assertDontSee('Synthetic database diagnostic');
    }

    public function test_logout_invalidates_admin_session_and_regenerates_csrf_token(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->withSession(['marker' => 'remove']);
        $before = session()->token();
        $this->post('/logout')->assertRedirectToRoute('admin.login');
        $this->assertGuest();
        $this->assertNull(session('marker'));
        $this->assertNotSame($before, session()->token());
        $this->get('/admin/dashboard')->assertRedirectToRoute('admin.login');
        $this->get('/logout')->assertMethodNotAllowed();
    }

    public function test_existing_admin_otp_exemption_does_not_disable_marketplace_verification(): void
    {
        $admin = User::factory()->admin()->unverified()->create();
        $this->actingAs($admin)->get('/admin/dashboard')->assertOk();
        foreach (['tenant', 'landlord'] as $role) {
            $this->actingAs(User::factory()->unverified()->create(['role' => $role]))->get('/'.$role.'/dashboard')->assertRedirectToRoute('verification.notice');
        }
        Mail::assertNothingSent();
    }

    public function test_admin_browser_errors_do_not_expose_internal_exception_details(): void
    {
        config(['app.debug' => true]);
        $this->actingAs(User::factory()->tenant()->create())->get('/admin/dashboard')->assertForbidden()->assertSee('Access denied.')->assertDontSee('Stack trace');
        $this->mock(AdminDashboardService::class)->shouldReceive('build')->once()->andThrow(new \RuntimeException('Synthetic internal SQL diagnostic'));
        $this->actingAs(User::factory()->admin()->create())->get('/admin/dashboard')->assertStatus(503)
            ->assertSee('The admin portal is temporarily unavailable.')->assertDontSee('Synthetic internal SQL diagnostic')->assertDontSee('RuntimeException');
    }

    public function test_admin_login_and_logout_remain_csrf_protected(): void
    {
        $this->app->bind(PreventRequestForgery::class, function ($app) {
            return new class($app, $app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });
        $this->post('/admin/login', ['email' => 'synthetic@example.test', 'password' => 'synthetic'])->assertStatus(419);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post('/logout')->assertStatus(419);
        $this->assertAuthenticatedAs($admin);
    }
}
