<?php

namespace Tests\Feature;

use App\Jobs\RequestPasswordRecovery;
use App\Models\AdminActionAudit;
use App\Models\User;
use App\Services\AdminAuditService;
use App\Services\GmailApiService;
use App\Services\PasswordRecoveryService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'http://localhost',
            'gmail.enabled' => true,
            'gmail.sender_email' => 'sender@example.test',
            'gmail.client_id' => 'fake-client',
            'gmail.client_secret' => 'fake-secret',
            'gmail.refresh_token' => 'fake-refresh',
            'gmail.timeout' => 2,
            'session.driver' => 'database',
        ]);
        Http::fake([
            GmailApiService::TOKEN_ENDPOINT => Http::response(['access_token' => 'fake', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            GmailApiService::SEND_ENDPOINT => Http::response(['id' => 'test-accepted']),
        ]);
    }

    public static function marketplaceRoles(): array
    {
        return [['tenant'], ['landlord']];
    }

    #[DataProvider('marketplaceRoles')]
    public function test_marketplace_users_can_request_and_complete_recovery(string $role): void
    {
        Bus::fake([RequestPasswordRecovery::class]);
        $user = User::factory()->create(['role' => $role]);
        $other = User::factory()->create();
        $this->get(route('login'))->assertSee('Forgot Password?')->assertSee(route('password.request'));
        $this->get(route('password.request'))->assertOk();
        $this->from(route('password.request'))->post(route('password.email'), ['email' => strtoupper($user->email)])
            ->assertRedirect(route('password.request'))->assertSessionHas('status', $this->genericMessage());
        Bus::assertDispatched(RequestPasswordRecovery::class, function (RequestPasswordRecovery $job): bool {
            $job->handle(app(PasswordRecoveryService::class));

            return true;
        });

        $token = $this->issuedToken($user);
        $this->assertDatabaseMissing('password_reset_tokens', ['token' => $token]);
        $this->assertDatabaseCount('admin_action_audits', 0);
        DB::table('sessions')->insert([
            ['id' => 'previous-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp],
            ['id' => 'unrelated-session', 'user_id' => $other->id, 'payload' => '', 'last_activity' => now()->timestamp],
        ]);

        $this->reset($other, $token)->assertUnprocessable();
        $this->reset($user, $token)->assertRedirect(route('login'));
        $this->assertDatabaseMissing('sessions', ['id' => 'previous-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'unrelated-session']);
        $this->assertNotSame($user->remember_token, $user->fresh()->remember_token);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertFalse(Hash::check('password', $user->fresh()->password));
        $this->reset($user, $token)->assertUnprocessable();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'FreshPassword123'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        Http::assertSentCount(4);
    }

    public function test_ineligible_and_unknown_addresses_receive_the_same_public_response(): void
    {
        Bus::fake([RequestPasswordRecovery::class]);
        $users = [
            User::factory()->admin()->create()->email,
            User::factory()->unverified()->create()->email,
            User::factory()->create(['account_status' => 'suspended'])->email,
            'unknown@example.test',
        ];
        foreach ($users as $email) {
            $this->post(route('password.email'), ['email' => $email])->assertSessionHas('status', $this->genericMessage());
        }
        foreach (Bus::dispatched(RequestPasswordRecovery::class) as $job) {
            $job->handle(app(PasswordRecoveryService::class));
        }

        $this->assertDatabaseCount('password_reset_tokens', 0);
        Http::assertNothingSent();
    }

    public function test_address_throttle_applies_without_resolving_an_account(): void
    {
        Bus::fake([RequestPasswordRecovery::class]);
        foreach (range(1, 3) as $attempt) {
            $this->post(route('password.email'), ['email' => 'unknown@example.test'])->assertRedirect();
        }
        $this->post(route('password.email'), ['email' => 'UNKNOWN@example.test'])->assertTooManyRequests();
        Bus::assertDispatchedTimes(RequestPasswordRecovery::class, 3);
    }

    public function test_admin_assisted_recovery_requires_authority_password_and_durable_audit(): void
    {
        $tenant = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $route = route('admin.users.password-recovery.store', $tenant);
        $data = ['reason' => 'User requested assistance with account recovery.', 'current_password' => 'wrong'];

        $this->actingAs($tenant)->post($route, $data)->assertForbidden();
        $this->actingAs($admin)->post($route, $data)->assertSessionHasErrors('current_password');
        $this->assertDatabaseCount('admin_action_audits', 0);
        Http::assertNothingSent();

        $oldToken = Password::broker('users')->createToken($tenant);
        $this->post($route, array_replace($data, ['current_password' => 'password']))->assertRedirect();
        $this->assertDatabaseCount('admin_action_audits', 0);
        Http::assertNothingSent();
        $this->travel((int) config('auth.passwords.users.throttle') + 1)->seconds();
        $this->post($route, array_replace($data, ['current_password' => 'password']))->assertRedirect(route('admin.users.show', $tenant));

        $audit = AdminActionAudit::query()->sole();
        $this->assertEquals($admin->id, $audit->actor_id);
        $this->assertEquals($tenant->id, $audit->target_id);
        $this->assertSame('user.password_recovery.issued', $audit->action);
        $this->assertSame([], $audit->after_values);
        $this->assertFalse(Password::broker('users')->tokenExists($tenant, $oldToken));
        $this->assertTrue(Password::broker('users')->tokenExists($tenant, $this->issuedToken($tenant, 'administrator requested')));
        $this->assertTrue(Hash::check('password', $tenant->fresh()->password));
    }

    public function test_expired_token_cannot_change_the_password_and_reset_page_is_not_cacheable(): void
    {
        $tenant = User::factory()->create();
        $token = Password::broker('users')->createToken($tenant);
        $this->travel((int) config('auth.passwords.users.expire') + 1)->minutes();

        $this->get(route('password.reset'))->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->reset($tenant, $token)->assertUnprocessable()->assertSee('invalid or expired');
        $this->assertTrue(Hash::check('password', $tenant->fresh()->password));
        Http::assertNothingSent();
    }

    public function test_public_requests_store_an_encrypted_job_before_resolving_the_account(): void
    {
        $email = 'queue@example.test';
        $this->post(route('password.email'), ['email' => $email])->assertSessionHas('status', $this->genericMessage());

        $job = DB::table('jobs')->sole();
        $this->assertSame('password-recovery', $job->queue);
        $this->assertStringNotContainsString($email, $job->payload);
        $this->assertDatabaseCount('password_reset_tokens', 0);
        Http::assertNothingSent();
    }

    public function test_failed_admin_audit_keeps_the_previous_token_and_prevents_email(): void
    {
        $tenant = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $oldToken = Password::broker('users')->createToken($tenant);
        $this->travel((int) config('auth.passwords.users.throttle') + 1)->seconds();
        $this->mock(AdminAuditService::class, function ($audit): void {
            $audit->shouldReceive('available')->once()->andReturn(true);
            $audit->shouldReceive('passwordRecoveryRequested')->once()->andThrow(new \LogicException('Simulated audit failure.'));
        });

        $this->actingAs($admin)->post(route('admin.users.password-recovery.store', $tenant), [
            'reason' => 'User requested assistance with account recovery.',
            'current_password' => 'password',
        ])->assertServiceUnavailable();

        $this->assertTrue(Password::broker('users')->tokenExists($tenant, $oldToken));
        $this->assertDatabaseCount('admin_action_audits', 0);
        Http::assertNothingSent();
    }

    private function genericMessage(): string
    {
        return 'If an eligible account exists for this email address, a password reset link will be sent.';
    }

    private function issuedToken(User $user, string $source = 'SmartRental Forgot Password'): string
    {
        [$request] = Http::recorded(fn ($request): bool => $request->url() === GmailApiService::SEND_ENDPOINT)->sole();
        $message = quoted_printable_decode(base64_decode(strtr($request['raw'], '-_', '+/')));
        $this->assertStringContainsString('To: '.$user->email, $message);
        $this->assertStringContainsString($source, $message);
        $this->assertSame(1, preg_match('/token=([a-f0-9]{64})/', $message, $matches));

        return $matches[1];
    }

    private function reset(User $user, string $token): TestResponse
    {
        return $this->post(route('password.update'), [
            'email' => $user->email,
            'recovery_token' => $token,
            'password' => 'FreshPassword123',
            'password_confirmation' => 'FreshPassword123',
        ]);
    }
}
