<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ApplicationConversationService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BuildsChatTestSchema;
use Tests\TestCase;

class ApplicationConversationTest extends TestCase
{
    use BuildsChatTestSchema;

    /** @return array{User, Property, RentalApplication, ChatThread} */
    private function submission(): array
    {
        $tenant = User::factory()->tenant()->create();
        $property = Property::factory()->create(['total_slots' => 3]);
        $this->actingAs($tenant)->post(route('properties.apply.store', $property), [
            'move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 6, 'requested_slots' => 2,
            'landlord_id' => $tenant->id, 'tenant_id' => 999, 'status' => 'closed',
        ])->assertSessionHas('success');

        return [$tenant, $property, RentalApplication::latest('id')->firstOrFail(), ChatThread::latest('id')->firstOrFail()];
    }

    public function test_pending_submission_creates_one_authoritative_thread_without_messages_or_slot_changes(): void
    {
        [$tenant, $property, $application, $thread] = $this->submission();
        $this->assertSame('pending', $application->status);
        $this->assertSame($tenant->id, $thread->tenant_id);
        $this->assertSame($property->landlordProfile->user_id, $thread->landlord_id);
        $this->assertSame($property->id, $thread->property_id);
        $this->assertSame($application->id, $thread->rental_application_id);
        $this->assertSame('active', $thread->status);
        $this->assertNotNull($thread->opened_at);
        $this->assertNull($thread->closed_at);
        $this->assertNull($thread->last_message_at);
        $this->assertSame(0, $property->fresh()->reserved_slots);
        $this->assertDatabaseCount('chat_threads', 1);
        $this->assertDatabaseCount('chat_messages', 0);
        Http::assertNothingSent();
    }

    public function test_failed_application_does_not_create_a_thread(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create())->post(route('properties.apply.store', $property), [
            'move_in_date' => today()->toDateString(), 'duration_months' => 6, 'requested_slots' => 99,
        ])->assertSessionHasErrors('requested_slots');
        $this->assertDatabaseCount('chat_threads', 0);
        $this->assertDatabaseCount('rental_applications', 0);
        Http::assertNothingSent();
    }

    public function test_both_participants_can_access_pending_threads_and_initialize_idempotently(): void
    {
        [$tenant, $property, $application, $thread] = $this->submission();
        $before = $application->getAttributes();
        foreach ([$tenant, $property->landlordProfile->user] as $actor) {
            $prefix = $actor->role.'.conversations.';
            $this->actingAs($actor)->get(route($prefix.'index'))->assertOk()->assertSee('View Conversation');
            $this->get(route($prefix.'show', $thread))->assertOk()->assertSee('Open')->assertSee('name="message"', false);
            for ($i = 0; $i < 2; $i++) {
                $this->post(route($prefix.'store', $application), ['tenant_id' => 999, 'landlord_id' => 999])->assertRedirectToRoute($prefix.'show', $thread);
            }
        }
        $this->assertDatabaseCount('chat_threads', 1);
        $this->assertSame($before, $application->fresh()->getAttributes());
        $this->assertDatabaseCount('rentals', 0);
        Http::assertNothingSent();
    }

    public function test_guests_admins_and_unrelated_participants_cannot_access_or_initialize_threads(): void
    {
        [, $property, $application, $thread] = $this->submission();
        auth()->forgetGuards();
        $this->get(route('tenant.conversations.show', $thread))->assertRedirectToRoute('login');
        foreach (['tenant', 'landlord'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->get(route($role.'.conversations.show', $thread))->assertNotFound();
            $this->post(route($role.'.conversations.store', $application))->assertNotFound();
            $this->get(route($role.'.conversations.index'))->assertOk()->assertDontSee($property->title);
        }
        $this->actingAs(User::factory()->admin()->create())->get(route('landlord.conversations.index'))->assertForbidden();
        $this->assertDatabaseCount('chat_threads', 1);
    }

    public function test_application_approval_preserves_the_same_open_thread(): void
    {
        [, $property, $application, $thread] = $this->submission();
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => 'approve'])->assertSessionHas('success');
        $this->assertSame('approved', $application->fresh()->status);
        $this->assertSame('active', $thread->fresh()->status);
        $this->assertNull($thread->fresh()->closed_at);
        $this->assertDatabaseCount('chat_threads', 1);
    }

    public function test_rejection_closes_thread_and_preserves_history_and_participant_access(): void
    {
        [$tenant, $property, $application, $thread] = $this->submission();
        $message = new ChatMessage;
        $message->forceFill(['chat_thread_id' => $thread->id, 'sender_id' => $tenant->id, 'message' => 'Synthetic retained history'])->save();
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => 'reject'])->assertSessionHas('success');
        $this->assertSame('closed', $thread->fresh()->status);
        $closedAt = $thread->fresh()->closed_at;
        $this->travel(2)->minutes();
        app(ApplicationConversationService::class)->closeForApplication($application->fresh());
        $this->assertTrue($closedAt->equalTo($thread->fresh()->closed_at));
        foreach ([$tenant, $property->landlordProfile->user] as $actor) {
            $this->actingAs($actor)->get(route($actor->role.'.conversations.show', $thread))->assertOk()->assertSee('Closed');
        }
        $this->assertDatabaseHas('chat_messages', ['id' => $message->id, 'message' => 'Synthetic retained history']);
    }

    public static function terminalStates(): array
    {
        return [['cancelled'], ['withdrawn'], ['expired']];
    }

    #[DataProvider('terminalStates')]
    public function test_terminal_application_states_close_without_reopening(string $status): void
    {
        [, , $application, $thread] = $this->submission();
        $application->status = $status;
        $application->save();
        $this->assertSame('closed', $thread->fresh()->status);
        $application->status = 'pending';
        $application->save();
        $this->assertSame('closed', $thread->fresh()->status);
    }

    public function test_new_owner_cannot_access_history_but_original_owner_retains_access(): void
    {
        [, $property, , $thread] = $this->submission();
        $original = $property->landlordProfile->user;
        $replacement = Property::factory()->create()->landlordProfile;
        $property->landlord_profile_id = $replacement->id;
        $property->status = 'full';
        $property->save();
        $this->actingAs($replacement->user)->get(route('landlord.conversations.show', $thread))->assertNotFound();
        $this->actingAs($original)->get(route('landlord.conversations.show', $thread))->assertOk();
        $this->assertSame('active', $thread->fresh()->status);
        $this->assertSame($original->id, $thread->fresh()->landlord_id);
    }

    private function historical(User $tenant, Property $property, string $status = 'pending'): RentalApplication
    {
        $profile = $tenant->tenantProfile()->firstOrCreate();
        $application = new RentalApplication;
        $application->forceFill(['tenant_profile_id' => $profile->id, 'property_id' => $property->id,
            'status' => $status, 'duration_months' => 6, 'requested_slots' => 1, 'move_in_date' => today()])->save();

        return $application;
    }

    public function test_historical_missing_thread_is_not_created_on_get_or_from_mutable_owner_assumption(): void
    {
        $tenant = User::factory()->create();
        $property = Property::factory()->create();
        $application = $this->historical($tenant, $property);
        $this->actingAs($tenant)->get(route('tenant.applications.show', $application))->assertOk()->assertSee('Conversation unavailable');
        $this->post(route('tenant.conversations.store', $application))->assertStatus(409);
        $this->actingAs($property->landlordProfile->user)->post(route('landlord.conversations.store', $application))->assertNotFound();
        $this->assertDatabaseCount('chat_threads', 0);
    }

    public function test_historical_accepted_tenancy_identity_allows_post_initialization_only(): void
    {
        $tenant = User::factory()->create();
        $property = Property::factory()->create();
        $application = $this->historical($tenant, $property, 'approved');
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id,
            'customer_id' => $tenant->id, 'landlord_id' => $property->landlordProfile->user_id,
            'status' => 'active', 'customer_accepted_at' => now()])->save();
        $this->actingAs($tenant)->get(route('tenant.applications.show', $application))->assertOk()->assertSee('Chat Landlord');
        $this->assertDatabaseCount('chat_threads', 0);
        $this->post(route('tenant.conversations.store', $application))->assertRedirect();
        $this->post(route('tenant.conversations.store', $application))->assertRedirect();
        $this->assertSame((int) $rental->landlord_id, ChatThread::sole()->landlord_id);
        $this->assertDatabaseCount('chat_threads', 1);
    }

    public function test_rejected_historical_application_cannot_initialize_open_thread(): void
    {
        $tenant = User::factory()->create();
        $application = $this->historical($tenant, Property::factory()->create(), 'rejected');
        $this->actingAs($tenant)->post(route('tenant.conversations.store', $application))->assertStatus(409);
        $this->assertDatabaseCount('chat_threads', 0);
    }

    public function test_application_detail_entry_points_use_get_routes_without_creating_records(): void
    {
        [$tenant, $property, $application, $thread] = $this->submission();
        foreach ([$tenant, $property->landlordProfile->user] as $actor) {
            $this->actingAs($actor)->get(route($actor->role.'.applications.show', $application))
                ->assertOk()->assertSee(route($actor->role.'.conversations.show', $thread), false);
        }
        $this->assertDatabaseCount('chat_threads', 1);
    }

    public function test_application_and_thread_roll_back_together(): void
    {
        $tenant = User::factory()->create();
        $property = Property::factory()->create();
        try {
            DB::transaction(function () use ($tenant, $property): void {
                $application = $this->historical($tenant, $property);
                app(ApplicationConversationService::class)->openForSubmission($application, $property);
                throw new \RuntimeException('Synthetic rollback');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic rollback', $exception->getMessage());
        }
        $this->assertDatabaseCount('rental_applications', 0);
        $this->assertDatabaseCount('chat_threads', 0);
    }

    public function test_participant_identity_is_immutable(): void
    {
        [, , , $thread] = $this->submission();
        $thread->landlord_id = User::factory()->landlord()->create()->id;
        $this->expectException(\LogicException::class);
        $thread->save();
    }

    public function test_user_controlled_content_is_escaped_and_private_fields_and_sending_controls_are_absent(): void
    {
        [$tenant, $property, , $thread] = $this->submission();
        $property->title = '<script>alert("property")</script>';
        $property->save();
        $this->actingAs($tenant)->get(route('tenant.conversations.show', $thread))->assertOk()
            ->assertSee($property->title)->assertDontSee($property->title, false)->assertDontSee($tenant->email)
            ->assertSee('name="message"', false);
        Http::assertNothingSent();
    }

    public function test_legacy_threads_without_participant_snapshots_fail_closed(): void
    {
        $tenant = User::factory()->create();
        $application = $this->historical($tenant, Property::factory()->create());
        $thread = new ChatThread;
        $thread->rental_application_id = $application->id;
        $thread->save();
        $this->actingAs($tenant)->get(route('tenant.conversations.show', $thread))->assertNotFound();
        $this->post(route('tenant.conversations.store', $application))->assertNotFound();
        $this->assertDatabaseCount('chat_threads', 1);
    }

    public function test_missing_schema_keeps_submission_working_and_conversation_access_disabled(): void
    {
        $this->partialMock(ApplicationConversationService::class)->shouldReceive('ready')->andReturn(false);
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create())->post(route('properties.apply.store', $property), [
            'move_in_date' => today()->toDateString(), 'duration_months' => 6, 'requested_slots' => 1,
        ])->assertSessionHas('success');
        $this->assertDatabaseCount('rental_applications', 1);
        $this->assertDatabaseCount('chat_threads', 0);
        $this->get(route('tenant.conversations.index'))->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_submission_thread_creation_is_idempotent_within_the_parent_transaction(): void
    {
        $tenant = User::factory()->create();
        $property = Property::factory()->create();
        DB::transaction(function () use ($tenant, $property): void {
            $locked = Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
            $application = $this->historical($tenant, $locked);
            $service = app(ApplicationConversationService::class);
            $first = $service->openForSubmission($application, $locked);
            $second = $service->openForSubmission($application, $locked);
            $this->assertSame($first->id, $second->id);
        });
        $this->assertDatabaseCount('chat_threads', 1);
    }

    public function test_initialization_requires_csrf_when_the_framework_test_bypass_is_disabled(): void
    {
        [$tenant, , $application] = $this->submission();
        $this->app->bind(PreventRequestForgery::class, function ($app) {
            return new class($app, $app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });
        $this->actingAs($tenant)->post(route('tenant.conversations.store', $application))->assertStatus(419);
        $this->assertDatabaseCount('chat_threads', 1);
    }

    public function test_conversation_listing_paginates_with_stable_activity_order(): void
    {
        [$tenant, $property, , $first] = $this->submission();
        $ids = [];
        for ($index = 0; $index < 16; $index++) {
            DB::transaction(function () use ($tenant, $property, &$ids): void {
                $application = $this->historical($tenant, $property);
                $ids[] = app(ApplicationConversationService::class)->openForSubmission($application, $property)->id;
            });
        }
        $this->actingAs($tenant)->get(route('tenant.conversations.index'))->assertOk()->assertViewHas('threads', function ($threads) use ($ids): bool {
            return $threads->total() === 17 && $threads->count() === 15 && $threads->first()->id === end($ids);
        });
        $this->get(route('tenant.conversations.index', ['page' => 2]))->assertOk()->assertViewHas('threads', function ($threads) use ($first): bool {
            return $threads->count() === 2 && $threads->last()->id === $first->id;
        });
        $this->get(route('tenant.conversations.index', ['page' => -1]))->assertSessionHasErrors('page');
    }

    public function test_reading_conversation_pages_performs_no_database_writes_or_external_requests(): void
    {
        [$tenant, , , $thread] = $this->submission();
        $this->actingAs($tenant);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get(route('tenant.conversations.index'))->assertOk();
        $this->get(route('tenant.conversations.show', $thread))->assertOk();
        $writes = array_filter(DB::getQueryLog(), fn (array $entry): bool => preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $entry['query']) === 1);
        DB::disableQueryLog();
        $this->assertSame([], array_values($writes));
        Http::assertNothingSent();
    }
}
