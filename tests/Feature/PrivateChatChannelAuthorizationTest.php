<?php

namespace Tests\Feature;

use App\Models\ChatThread;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Tests\BuildsChatTestSchema;
use Tests\TestCase;

class PrivateChatChannelAuthorizationTest extends TestCase
{
    use BuildsChatTestSchema;

    /** @return array{User, User, ChatThread, Property} */
    private function conversation(): array
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => [
            'driver' => 'reverb', 'key' => 'synthetic-key', 'secret' => 'synthetic-secret',
            'app_id' => 'synthetic-app', 'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
        ]]);
        Broadcast::purge('reverb');
        require base_path('routes/channels.php');
        $tenant = User::factory()->tenant()->create();
        $property = Property::factory()->create();
        $landlord = $property->landlordProfile->user;
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $tenant->tenantProfile()->firstOrCreate()->id,
            'status' => 'pending', 'move_in_date' => today(), 'duration_months' => 6, 'requested_slots' => 1])->save();
        $thread = new ChatThread;
        $thread->forceFill(['rental_application_id' => $application->id, 'tenant_id' => $tenant->id, 'landlord_id' => $landlord->id,
            'property_id' => $property->id, 'status' => 'active', 'opened_at' => now()])->save();

        return [$tenant, $landlord, $thread, $property];
    }

    private function payload(string $channel): array
    {
        return ['channel_name' => $channel, 'socket_id' => '123.456'];
    }

    public function test_original_participants_receive_local_private_channel_authorization(): void
    {
        [$tenant, $landlord, $thread] = $this->conversation();
        foreach ([$tenant, $landlord] as $actor) {
            $this->actingAs($actor)->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id))
                ->assertOk()->assertJsonStructure(['auth']);
        }
        Http::assertNothingSent();
    }

    public function test_unrelated_users_admins_and_guests_are_rejected(): void
    {
        [, , $thread] = $this->conversation();
        $payload = $this->payload('private-chat.'.$thread->id);
        $this->postJson('/broadcasting/auth', $payload)->assertUnauthorized();
        foreach (['tenant', 'landlord', 'admin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->postJson('/broadcasting/auth', $payload)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_invalid_and_non_private_channel_requests_are_rejected(): void
    {
        [$tenant, , $thread] = $this->conversation();
        $this->actingAs($tenant);
        foreach (['private-chat.99999', 'private-chat.-1', 'private-chat.foo', 'private-chat.999999999999999999999999999999', 'chat.'.$thread->id, 'presence-chat.'.$thread->id] as $channel) {
            $this->postJson('/broadcasting/auth', $this->payload($channel))->assertForbidden();
        }
    }

    public function test_new_property_owner_cannot_subscribe_but_original_owner_can(): void
    {
        [, $original, $thread, $property] = $this->conversation();
        $replacement = Property::factory()->create()->landlordProfile;
        $property->landlord_profile_id = $replacement->id;
        $property->save();
        $this->actingAs($replacement->user)->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id))->assertForbidden();
        $this->actingAs($original)->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id))->assertOk();
    }

    public function test_legacy_missing_participant_snapshots_fail_closed(): void
    {
        [$tenant, $landlord, $thread] = $this->conversation();
        DB::table('chat_threads')->where('id', $thread->id)->update(['landlord_id' => null]);
        foreach ([$tenant, $landlord] as $actor) {
            $this->actingAs($actor)->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id))->assertForbidden();
        }
    }

    public function test_closed_history_subscription_does_not_grant_send_permission(): void
    {
        [$tenant, , $thread] = $this->conversation();
        $thread->status = 'closed';
        $thread->closed_at = now();
        $thread->save();
        $this->actingAs($tenant)->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id))->assertOk();
        $this->assertFalse(Gate::forUser($tenant)->allows('sendMessage', $thread));
    }

    public function test_unverified_and_suspended_participants_are_rejected(): void
    {
        [$tenant, , $thread] = $this->conversation();
        $tenant->email_verified_at = null;
        $tenant->save();
        $this->actingAs($tenant)->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id))->assertForbidden();
        $tenant->account_status = 'suspended';
        $tenant->save();
        $this->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id))->assertRedirectToRoute('login');
    }

    public function test_post_authorization_requires_csrf_when_test_bypass_is_disabled(): void
    {
        [$tenant, , $thread] = $this->conversation();
        $this->app->bind(PreventRequestForgery::class, function ($app) {
            return new class($app, $app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });
        $this->actingAs($tenant)->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id))->assertStatus(419);
        $this->withSession(['_token' => 'synthetic-csrf'])->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id) + ['_token' => 'synthetic-csrf'])->assertOk();
    }

    public function test_auth_endpoint_is_registered_once(): void
    {
        $routes = array_filter(app('router')->getRoutes()->getRoutes(), fn ($route): bool => $route->uri() === 'broadcasting/auth');
        $this->assertCount(1, $routes);
    }

    public function test_csrf_is_restored_on_a_compiled_route_with_the_framework_exemption(): void
    {
        [$tenant, , $thread] = $this->conversation();
        $router = app('router');
        foreach ($router->getRoutes() as $route) {
            if ($route->uri() === 'broadcasting/auth') {
                $route->withoutMiddleware([PreventRequestForgery::class]);
            }
        }
        $router->setCompiledRoutes($router->getRoutes()->compile());
        $this->app->bind(PreventRequestForgery::class, function ($app) {
            return new class($app, $app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });
        $this->actingAs($tenant)->postJson('/broadcasting/auth', $this->payload('private-chat.'.$thread->id))->assertStatus(419);
    }
}
