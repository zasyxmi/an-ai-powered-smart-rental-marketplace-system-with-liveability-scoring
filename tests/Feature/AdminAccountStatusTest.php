<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCurrentAccountSession;
use App\Models\AdminActionAudit;
use App\Models\Property;
use App\Models\User;
use App\Notifications\AdminAccountStatusChanged;
use App\Services\AdminAccountStatusService;
use App\Services\AdminAuditService;
use App\Services\AI\PropertyRetrievalService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class AdminAccountStatusTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([]);
        config(['session.driver' => 'database']);
    }

    public function test_suspend_and_reactivate_are_audited_and_revoke_only_target_credentials(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->tenant()->create();
        $other = User::factory()->tenant()->create();
        $token = Password::broker('users')->createToken($user);
        $otherToken = Password::broker('users')->createToken($other);
        $this->sessionRow('old-tenant', $user);
        $this->sessionRow('other-tenant', $other);
        $this->actingAs($admin);
        $this->get(route('admin.users.status.edit', [$user, 'suspend']))->assertOk()->assertSee('Suspend Account');
        $this->assertSame('active', $user->fresh()->account_status);

        $stale = $this->version($user);
        $this->change($user, 'suspend')->assertRedirect(route('admin.users.show', $user));
        $suspended = $user->fresh();
        $this->assertSame('suspended', $suspended->account_status);
        $this->assertSame($user->password, $suspended->password);
        $this->assertSame($user->email, $suspended->email);
        $this->assertNotSame($user->remember_token, $suspended->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-tenant']);
        $this->assertDatabaseHas('sessions', ['id' => 'other-tenant']);
        $this->assertFalse(Password::broker('users')->tokenExists($suspended, $token));
        $this->assertTrue(Password::broker('users')->tokenExists($other, $otherToken));
        $this->assertNull(Auth::guard('web')->getProvider()->retrieveByToken($user->id, $user->remember_token));
        $audit = AdminActionAudit::query()->sole();
        $this->assertSame('user.account.suspended', $audit->action);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame($user->id, $audit->target_id);
        $this->assertSame(['account_status' => 'active'], $audit->before_values);
        $this->assertSame(['account_status' => 'suspended'], $audit->after_values);
        $this->assertSame(AdminAccountStatusChanged::class, $suspended->notifications()->sole()->type);
        $this->get(route('admin.users.index', ['status' => 'suspended']))->assertOk()
            ->assertSee($user->email)->assertDontSee($other->email);
        $this->change($suspended, 'suspend')->assertConflict();
        $this->change($suspended, 'reactivate')->assertRedirect();
        $this->change($user->fresh(), 'suspend', ['version' => $stale])->assertConflict();
        $this->assertSame('active', $user->fresh()->account_status);
        $this->assertNotSame($suspended->session_epoch, $user->fresh()->session_epoch);
        $this->assertDatabaseHas('admin_action_audits', ['action' => 'user.account.reactivated', 'target_id' => $user->id]);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-tenant']);
        $this->assertDatabaseCount('notifications', 2);
        Http::assertNothingSent();
    }

    public function test_old_session_generation_is_rejected_and_fresh_login_works_after_reactivation(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->tenant()->create();
        $this->actingAs($admin)->change($user, 'suspend')->assertRedirect();

        Auth::forgetGuards();
        $this->withSession([Auth::guard('web')->getName() => $user->id])
            ->getJson(route('tenant.dashboard'))->assertUnauthorized();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($admin)->change($user->fresh(), 'reactivate')->assertRedirect();
        Auth::forgetGuards();
        $this->withSession([Auth::guard('web')->getName() => $user->id, EnsureCurrentAccountSession::SESSION_KEY => ''])
            ->postJson('/broadcasting/auth', ['channel_name' => 'private-chat.user.'.$user->id, 'socket_id' => '123.456'])
            ->assertUnauthorized();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard'))->assertSessionHas(EnsureCurrentAccountSession::SESSION_KEY, $user->fresh()->session_epoch);
        $this->get(route('tenant.dashboard'))->assertOk();
        Http::assertNothingSent();
    }

    public function test_suspension_hides_landlord_from_public_discovery_and_rag_without_editing_listings(): void
    {
        $landlord = User::factory()->landlord()->create();
        $profile = $landlord->landlordProfile()->firstOrCreate();
        $public = Property::factory()->for($profile)->create(['status' => 'active', 'title' => 'Public Recovery Canary']);
        $unpublished = Property::factory()->for($profile)->create(['status' => 'inactive']);
        $before = $public->fresh()->getAttributes();
        $this->get(route('properties.index'))->assertOk()->assertSee($public->title);
        $this->actingAs(User::factory()->admin()->create())->change($landlord, 'suspend')->assertRedirect();
        $this->get(route('properties.index'))->assertOk()->assertDontSee($public->title);
        $this->get(route('properties.show', $public))->assertNotFound();
        try {
            app(PropertyRetrievalService::class)->assertPublicAccess($public->id);
            $this->fail('Suspended landlord listing was accessible to RAG.');
        } catch (ModelNotFoundException) {
            $this->assertSame($before, $public->fresh()->getAttributes());
        }

        $this->change($landlord->fresh(), 'reactivate')->assertRedirect();
        $this->assertSame($before, $public->fresh()->getAttributes());
        $this->assertTrue(Property::publiclyListed()->whereKey($public)->exists());
        $this->assertFalse(Property::publiclyListed()->whereKey($unpublished)->exists());
        Http::assertNothingSent();
    }

    public function test_status_actions_require_admin_marketplace_target_reason_and_password(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->tenant()->create();
        $this->change($user, 'suspend')->assertRedirect(route('admin.login'));
        $this->actingAs($user)->change($user, 'suspend')->assertForbidden();
        $this->actingAs($admin)->change($admin, 'suspend')->assertForbidden();
        $this->change($user, 'suspend', ['reason' => ''])->assertSessionHasErrors('reason');
        $this->change($user, 'suspend', ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->assertSame('active', $user->fresh()->account_status);
        $this->assertDatabaseCount('admin_action_audits', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_failed_audit_rolls_back_account_sessions_and_token_invalidation(): void
    {
        $user = User::factory()->tenant()->create();
        $token = Password::broker('users')->createToken($user);
        $this->sessionRow('preserved-session', $user);
        $this->mock(AdminAuditService::class, function ($audit): void {
            $audit->shouldReceive('available')->once()->andReturn(true);
            $audit->shouldReceive('accountStatusChanged')->once()->andThrow(new RuntimeException('synthetic audit failure'));
        });

        $this->actingAs(User::factory()->admin()->create())->change($user, 'suspend')->assertServiceUnavailable();
        $this->assertSame('active', $user->fresh()->account_status);
        $this->assertSame($user->remember_token, $user->fresh()->remember_token);
        $this->assertTrue(Password::broker('users')->tokenExists($user, $token));
        $this->assertDatabaseHas('sessions', ['id' => 'preserved-session']);
        $this->assertDatabaseCount('notifications', 0);
    }

    private function version(User $user): string
    {
        return app(AdminAccountStatusService::class)->version($user);
    }

    private function change(User $user, string $action, array $overrides = []): TestResponse
    {
        return $this->patch(route('admin.users.status.update', [$user, $action]), array_replace([
            'reason' => 'Account access requires administrative review.',
            'current_password' => 'password',
            'version' => $this->version($user),
        ], $overrides));
    }

    private function sessionRow(string $id, User $user): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
    }
}
