<?php

namespace Tests\Feature;

use App\Models\AdminActionAudit;
use App\Models\User;
use App\Notifications\AdminProfileUpdated;
use App\Services\AdminProfileEditService;
use App\Services\RentalApplicationNotificationService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminProfileEditingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function input(User $admin, User $target, array $overrides = []): array
    {
        return $overrides + [
            'name' => '  Nur Élia  ',
            'phone' => '+60 (12) 345-6789',
            'reason' => 'Corrected details following a verified support request.',
            'acknowledged' => '1',
            'current_password' => 'password',
            'revision' => app(AdminProfileEditService::class)->revision($admin, $target),
        ];
    }

    public function test_admin_edits_both_marketplace_roles_and_records_a_safe_durable_audit(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create();
        foreach (User::MARKETPLACE_ROLES as $role) {
            $target = User::factory()->create(['role' => $role, 'name' => 'Original name', 'phone' => null]);
            $original = $target->fresh()->getRawOriginal();
            $payload = $this->input($admin, $target, ['role' => 'admin', 'email' => 'replace@example.test', 'password' => 'replacement',
                'account_status' => 'suspended', 'email_verified_at' => null, 'created_at' => '2000-01-01', 'remember_token' => 'replacement']);
            $this->actingAs($admin)->get(route('admin.users.edit', $target))->assertOk()->assertSee('Edit User Profile')->assertSee($target->email);
            $this->assertSame($original, $target->fresh()->getRawOriginal());

            $this->patch(route('admin.users.update', $target), $payload)->assertRedirectToRoute('admin.users.show', $target->id)
                ->assertSessionHas('status', 'Profile updated successfully.');
            $fresh = $target->fresh();
            $this->assertSame('Nur Élia', $fresh->name);
            $this->assertSame('+60123456789', $fresh->phone);
            $this->assertEquals(array_diff_key($original, array_flip(['name', 'phone', 'updated_at'])),
                array_diff_key($fresh->getRawOriginal(), array_flip(['name', 'phone', 'updated_at'])));

            $audit = AdminActionAudit::where('target_id', $target->id)->sole();
            $this->assertSame($admin->id, (int) $audit->actor_id);
            $this->assertSame('user.profile.updated', $audit->action);
            $this->assertSame('user', $audit->target_type);
            $this->assertSame('succeeded', $audit->outcome);
            $this->assertSame($payload['reason'], $audit->reason);
            $this->assertSame(['name' => 'Original name', 'phone' => null], $audit->before_values);
            $this->assertSame(['name' => 'Nur Élia', 'phone' => '+60123456789'], $audit->after_values);
            $this->assertStringNotContainsString('Original name', $audit->getRawOriginal('before_values'));
            $this->assertArrayNotHasKey('reason', $audit->toArray());

            $notification = app(RentalApplicationNotificationService::class)->visible($fresh)->sole();
            $this->assertSame(AdminProfileUpdated::class, $notification->type);
            $this->assertSame(['message'], array_keys($notification->data));
            $this->assertStringNotContainsString($payload['reason'], $notification->data['message']);
            $other = User::factory()->create(['role' => $role]);
            $this->actingAs($other)->patch(route($role.'.profile.admin-update.read', $notification->id))->assertNotFound();
            $this->actingAs($fresh)->patch(route($role.'.profile.admin-update.read', $notification->id))->assertRedirectToRoute($role.'.profile.edit');
            $this->assertNotNull($notification->fresh()->read_at);
        }
        Mail::assertNothingSent();
    }

    public function test_workflow_enforces_authentication_target_policy_and_csrf(): void
    {
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create();
        $landlord = User::factory()->landlord()->create();
        $edit = route('admin.users.edit', $tenant);
        $update = route('admin.users.update', $tenant);
        $this->get($edit)->assertRedirectToRoute('admin.login');
        $this->patch($update)->assertRedirectToRoute('admin.login');
        foreach ([$tenant, $landlord] as $actor) {
            $this->actingAs($actor)->get($edit)->assertForbidden();
            $this->patch($update)->assertForbidden();
        }

        $this->actingAs($admin);
        foreach ([$admin->id, User::factory()->create(['role' => 'service'])->id, 999999] as $id) {
            $this->get(route('admin.users.edit', $id))->assertNotFound();
            $this->patch(route('admin.users.update', $id))->assertNotFound();
        }

        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->patch($update, $this->input($admin, $tenant))->assertStatus(419);
        $this->assertDatabaseCount('admin_action_audits', 0);
    }

    public function test_invalid_fields_and_password_do_not_update_or_flash_confirmation(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create();
        $original = $tenant->fresh()->getRawOriginal();
        $this->actingAs($admin);
        $route = route('admin.users.update', $tenant);
        $this->patchJson($route, $this->input($admin, $tenant, ['name' => '', 'phone' => 'bad', 'reason' => '', 'acknowledged' => '0', 'current_password' => '']))
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'phone', 'reason', 'acknowledged', 'current_password']);
        $this->from(route('admin.users.edit', $tenant))->patch($route, $this->input($admin, $tenant, ['current_password' => 'wrong-secret']))
            ->assertSessionHasErrors('current_password')->assertSessionMissing('_old_input.current_password');
        $this->assertSame($original, $tenant->fresh()->getRawOriginal());
        $this->assertDatabaseCount('admin_action_audits', 0);
        Notification::assertNothingSent();
    }

    public function test_password_confirmation_rate_limit_is_shared_across_targets(): void
    {
        $admin = User::factory()->admin()->create();
        $targets = User::factory()->tenant()->count(2)->create();
        $this->actingAs($admin);

        for ($i = 0; $i < 5; $i++) {
            $target = $targets[$i % 2];
            $this->patchJson(route('admin.users.update', $target), $this->input($admin, $target, ['current_password' => 'incorrect']))
                ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        }
        $this->patchJson(route('admin.users.update', $targets[1]), $this->input($admin, $targets[1]))->assertTooManyRequests();
        $this->assertDatabaseCount('admin_action_audits', 0);
    }

    public function test_noop_and_stale_updates_have_no_audit_or_notice(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create(['name' => 'Old name', 'phone' => '+60123456789']);
        $this->actingAs($admin);
        $url = route('admin.users.update', $tenant);
        $original = $tenant->fresh()->getRawOriginal();
        $this->patch($url, $this->input($admin, $tenant, ['name' => '  Old name  ']))->assertSessionHas('status', 'No profile changes were needed.');
        $this->assertSame($original, $tenant->fresh()->getRawOriginal());

        $stale = $this->input($admin, $tenant);
        $tenant->forceFill(['name' => 'Newer support change'])->save();
        $this->patchJson($url, $stale)->assertConflict();
        $this->assertSame('Newer support change', $tenant->fresh()->name);
        $this->assertDatabaseCount('admin_action_audits', 0);
        Notification::assertNothingSent();
    }

    public function test_audit_insert_failure_rolls_back_profile_and_suppresses_notice(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create();
        $original = $tenant->fresh()->getRawOriginal();
        DB::unprepared("CREATE TRIGGER synthetic_audit_failure BEFORE INSERT ON admin_action_audits BEGIN SELECT RAISE(ABORT, 'synthetic test failure'); END");
        $this->actingAs($admin)->patchJson(route('admin.users.update', $tenant), $this->input($admin, $tenant))
            ->assertServiceUnavailable()->assertDontSee('synthetic test failure');
        $this->assertSame($original, $tenant->fresh()->getRawOriginal());
        $this->assertDatabaseCount('admin_action_audits', 0);
        Notification::assertNothingSent();
    }

    public function test_editing_is_unavailable_without_the_audit_schema(): void
    {
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create();
        $original = $tenant->fresh()->getRawOriginal();
        Schema::rename('admin_action_audits', 'isolated_audit_fixture');
        $this->actingAs($admin)->get(route('admin.users.edit', $tenant))->assertServiceUnavailable()
            ->assertSee('administrator audit storage is ready')->assertDontSee('Save changes');
        $this->patchJson(route('admin.users.update', $tenant), $this->input($admin, $tenant))
            ->assertServiceUnavailable()->assertJsonPath('message', 'Profile editing is unavailable until administrator audit storage is ready.');
        $this->assertSame($original, $tenant->fresh()->getRawOriginal());
    }

    public function test_notification_failure_does_not_undo_the_audited_edit(): void
    {
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create();
        DB::unprepared("CREATE TRIGGER synthetic_notice_failure BEFORE INSERT ON notifications BEGIN SELECT RAISE(ABORT, 'synthetic notice failure'); END");
        $this->actingAs($admin)->patch(route('admin.users.update', $tenant), $this->input($admin, $tenant))
            ->assertRedirectToRoute('admin.users.show', $tenant->id)
            ->assertSessionHas('status', 'Profile updated and audited. The in-app notification could not be delivered.');
        $this->assertSame('Nur Élia', $tenant->fresh()->name);
        $this->assertDatabaseCount('admin_action_audits', 1);
        $this->assertDatabaseCount('notifications', 0);
    }
}
