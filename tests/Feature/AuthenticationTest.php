<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationOtp;
use App\Models\TenantProfile;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Authentication write tests require SQLite :memory:, never smart_rental.');
        }
        Notification::fake();
        Mail::fake();
    }

    public static function publicRoles(): array
    {
        return ['tenant' => ['tenant'], 'landlord' => ['landlord']];
    }

    private function registration(string $role = 'tenant'): array
    {
        return [
            'name' => 'Nur Aisyah Rahman', 'email' => 'new.user@example.test',
            'phone' => '+60 12-345 6789', 'role' => $role,
            'password' => 'SecurePassword123', 'password_confirmation' => 'SecurePassword123',
        ];
    }

    #[DataProvider('publicRoles')]
    public function test_registration_creates_an_unverified_user_and_correct_profile(string $role): void
    {
        $response = $this->post('/register', $this->registration($role));

        $response->assertRedirectToRoute('verification.notice')->assertSessionHasNoErrors();
        $user = User::where('email', 'new.user@example.test')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame($role, $user->role);
        $this->assertSame('active', $user->account_status);
        $this->assertSame('+60123456789', $user->phone);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue(Hash::check('SecurePassword123', $user->password));
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('tenant_profiles', $role === 'tenant' ? 1 : 0);
        $this->assertDatabaseCount('landlord_profiles', $role === 'landlord' ? 1 : 0);
        $this->assertDatabaseHas($role.'_profiles', ['user_id' => $user->id]);
        Notification::assertNothingSent();
        Mail::assertSent(EmailVerificationOtp::class, fn (EmailVerificationOtp $mail): bool => $mail->hasTo($user->email));
        Mail::assertSentCount(1);
        $this->get('/'.$role.'/dashboard')->assertRedirectToRoute('verification.notice');
        $this->get('/email/verify')->assertOk()->assertSeeText('Email verification required')->assertSeeText($user->email);
    }

    public function test_public_admin_registration_is_rejected(): void
    {
        $this->post('/register', $this->registration('admin'))
            ->assertSessionHasErrors(['role' => 'Please select Tenant or Landlord. Admin accounts cannot be registered here.']);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('tenant_profiles', 0);
        $this->assertDatabaseCount('landlord_profiles', 0);
    }

    public function test_registration_ignores_privileged_fields_and_normalizes_email(): void
    {
        $payload = [...$this->registration(), 'email' => ' NEW.USER@EXAMPLE.TEST ',
            'email_verified_at' => '2026-01-01', 'account_status' => 'suspended', 'id' => 999];

        $this->post('/register', $payload)->assertRedirectToRoute('verification.notice');

        $user = User::where('email', 'new.user@example.test')->sole();
        $this->assertNull($user->email_verified_at);
        $this->assertSame('active', $user->account_status);
        $this->assertSame('tenant', $user->role);
        $this->assertNotSame(999, $user->id);
    }

    public function test_duplicate_email_is_rejected_case_insensitively(): void
    {
        User::factory()->create(['email' => 'new.user@example.test']);

        $this->post('/register', [...$this->registration(), 'email' => 'NEW.USER@EXAMPLE.TEST'])
            ->assertSessionHasErrors(['email' => 'An account with this email address already exists.']);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
    }

    public static function invalidRegistrations(): array
    {
        return [
            'invalid email' => ['email', 'not-an-email'],
            'invalid phone' => ['phone', 'call-me'],
            'password mismatch' => ['password_confirmation', 'Different123'],
            'short password' => ['password', 'Abc1'],
            'password without number' => ['password', 'PasswordOnly'],
            'password without mixed case' => ['password', 'lowercase123'],
            'password beyond bcrypt byte limit' => ['password', 'Secure123'.str_repeat('密', 24)],
            'password containing null byte' => ['password', "Secure123\0invalid"],
            'invalid role' => ['role', 'owner'],
            'name too long' => ['name', str_repeat('A', 256)],
        ];
    }

    #[DataProvider('invalidRegistrations')]
    public function test_invalid_registration_fields_are_rejected(string $field, string $value): void
    {
        $payload = [...$this->registration(), $field => $value];
        if ($field === 'password') {
            $payload['password_confirmation'] = $value;
        }
        $errorField = $field === 'password_confirmation' ? 'password' : $field;

        $this->post('/register', $payload)->assertSessionHasErrors($errorField);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_registration_requires_all_fields(): void
    {
        $this->post('/register', [])->assertSessionHasErrors(['name', 'email', 'phone', 'role', 'password']);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_profile_failure_rolls_back_registration(): void
    {
        Exceptions::fake();
        TenantProfile::creating(function (): void {
            throw new RuntimeException('Simulated profile creation failure');
        });

        try {
            $this->post('/register', $this->registration())->assertServerError();
        } finally {
            TenantProfile::flushEventListeners();
        }

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('tenant_profiles', 0);
        Exceptions::assertReported(RuntimeException::class);
    }

    public static function roles(): array
    {
        return ['tenant' => ['tenant'], 'landlord' => ['landlord'], 'admin' => ['admin']];
    }

    #[DataProvider('roles')]
    public function test_verified_users_log_in_and_reach_their_own_dashboard(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);
        $this->withSession(['marker' => 'before-login']);
        $before = session()->getId();

        $this->post($role === 'admin' ? '/admin/login' : '/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirectToRoute($role === 'admin' ? 'admin.dashboard' : 'dashboard');

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($before, session()->getId());
        if ($role !== 'admin') {
            $this->get('/dashboard')->assertRedirectToRoute($role.'.dashboard');
        }
        $this->get('/'.$role.'/dashboard')->assertOk()->assertSeeText(ucfirst($role).' dashboard')
            ->assertSeeText($user->name)->assertSeeText('Log out');
    }

    #[DataProvider('roles')]
    public function test_suspended_accounts_cannot_log_in(string $role): void
    {
        $user = User::factory()->create(['role' => $role, 'account_status' => 'suspended']);

        $this->post($role === 'admin' ? '/admin/login' : '/login', ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    #[DataProvider('roles')]
    public function test_accounts_suspended_after_login_lose_dashboard_access(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user);
        $user->account_status = 'suspended';
        $user->save();

        $this->get('/'.$role.'/dashboard')->assertRedirectToRoute($role === 'admin' ? 'admin.login' : 'login')
            ->assertSessionHasErrors(['email' => 'This account is not active. Please contact the administrator.']);

        $this->assertGuest();
    }

    public function test_wrong_password_does_not_create_a_session(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => 'The email or password is incorrect, or this account cannot sign in here.']);

        $this->assertGuest();
    }

    public function test_longer_password_cannot_authenticate_using_a_truncated_bcrypt_prefix(): void
    {
        $password = 'Secure123'.str_repeat('a', 63);
        $user = User::factory()->create(['password' => $password]);

        $this->post('/login', ['email' => $user->email, 'password' => $password.'extra'])
            ->assertSessionHasErrors('password');

        $this->assertGuest();
    }

    #[DataProvider('publicRoles')]
    public function test_normal_accounts_cannot_use_admin_login(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);

        $this->post('/admin/login', ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->actingAs($user)->get('/admin/login')->assertRedirectToRoute('dashboard');
    }

    public function test_admin_accounts_cannot_use_the_regular_login(): void
    {
        $user = User::factory()->admin()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public static function dashboardMatrix(): array
    {
        $cases = [];
        foreach (['tenant', 'landlord', 'admin'] as $role) {
            foreach (['tenant', 'landlord', 'admin'] as $target) {
                $cases[$role.' visits '.$target] = [$role, $target];
            }
        }

        return $cases;
    }

    #[DataProvider('dashboardMatrix')]
    public function test_dashboard_access_is_limited_to_the_correct_role(string $role, string $target): void
    {
        $user = User::factory()->create(['role' => $role]);

        $response = $this->actingAs($user)->get('/'.$target.'/dashboard');

        if ($role === $target) {
            $response->assertOk();
        } else {
            $response->assertForbidden();
        }
    }

    public static function guestRoutes(): array
    {
        return [
            'tenant' => ['/tenant/dashboard', 'login'],
            'landlord' => ['/landlord/dashboard', 'login'],
            'admin' => ['/admin/dashboard', 'admin.login'],
            'redirect' => ['/dashboard', 'login'],
            'verification' => ['/email/verify', 'login'],
        ];
    }

    #[DataProvider('guestRoutes')]
    public function test_guests_are_redirected_to_the_appropriate_login(string $path, string $route): void
    {
        $this->get($path)->assertRedirectToRoute($route);
    }

    #[DataProvider('publicRoles')]
    public function test_unverified_users_are_restricted_after_login(string $role): void
    {
        $user = User::factory()->unverified()->create(['role' => $role]);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirectToRoute('dashboard');
        $this->get('/dashboard')->assertRedirectToRoute('verification.notice');
        $this->get('/'.$role.'/dashboard')->assertRedirectToRoute('verification.notice');
        $this->get('/admin/dashboard')->assertForbidden();

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_remember_me_issues_a_cookie_and_stores_a_token(): void
    {
        $user = User::factory()->create(['remember_token' => null]);

        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => '1'])
            ->assertRedirectToRoute('dashboard')->assertCookie(Auth::guard()->getRecallerName());

        $this->assertNotNull($user->fresh()->remember_token);
        $this->assertAuthenticatedAs($user);
    }

    public function test_logout_invalidates_session_and_rotates_csrf_token(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['private-marker' => 'secret', '_token' => 'old-csrf-token']);
        $beforeId = session()->getId();

        $this->post('/logout')->assertRedirectToRoute('login')->assertSessionMissing('private-marker');

        $this->assertGuest();
        $this->assertNotSame($beforeId, session()->getId());
        $this->assertNotSame('old-csrf-token', session()->token());
        $this->get('/tenant/dashboard')->assertRedirectToRoute('login');
        $this->get('/logout')->assertMethodNotAllowed();
    }

    public function test_repeated_failed_login_attempts_are_limited_across_both_portals(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        }

        $this->post('/admin/login', ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'Too many sign-in attempts. Please try again in 60 seconds.']);
        $this->assertGuest();

        $this->travel(61)->seconds();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_ip_rate_limit_blocks_email_rotation(): void
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->post('/login', ['email' => 'missing'.$attempt.'@example.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        }

        $this->post('/admin/login', ['email' => 'different@example.test', 'password' => 'wrong'])->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_untrusted_intended_url_cannot_redirect_login_to_another_role_or_site(): void
    {
        $user = User::factory()->create();
        $this->withSession(['url.intended' => 'https://example.test/admin']);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirectToRoute('dashboard');
        $this->get('/dashboard')->assertRedirectToRoute('tenant.dashboard');
    }

    public function test_seeded_development_accounts_can_log_in(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);

        foreach (['tenant1' => 'tenant', 'landlord1' => 'landlord', 'admin' => 'admin'] as $account => $role) {
            $user = User::where('email', $account.'@smart-rental.test')->sole();
            $this->post($role === 'admin' ? '/admin/login' : '/login', [
                'email' => $user->email, 'password' => 'SmartRentalDev!2026',
            ])->assertSessionHasNoErrors();
            $this->assertAuthenticatedAs($user);
            $this->get('/'.$role.'/dashboard')->assertOk();
            $this->post('/logout')->assertRedirectToRoute($role === 'admin' ? 'admin.login' : 'login');
            $this->assertGuest();
        }
    }

    public function test_dashboard_escapes_user_names(): void
    {
        $user = User::factory()->create(['name' => '<script>alert(1)</script>']);

        $this->actingAs($user)->get('/tenant/dashboard')->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_forms_render_local_bootstrap_and_csrf_tokens(): void
    {
        foreach (['/register', '/login', '/admin/login'] as $path) {
            $this->get($path)->assertOk()->assertSee('vendor/bootstrap/bootstrap.min.css', false)
                ->assertSee('name="_token"', false);
        }
    }

    public function test_logout_requires_csrf_protection_outside_test_mode(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        app()->instance('env', 'local');

        try {
            $this->post('/logout')->assertStatus(419);
        } finally {
            app()->instance('env', 'testing');
        }
    }
}
