<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ApplicationConversationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\BuildsChatTestSchema;
use Tests\TestCase;

class ChatRealtimeHttpTest extends TestCase
{
    use BuildsChatTestSchema;

    /** @return array{User, User, ChatThread, RentalApplication} */
    private function conversation(): array
    {
        $tenant = User::factory()->create();
        $property = Property::factory()->create();
        $application = new RentalApplication;
        $thread = DB::transaction(function () use ($tenant, $property, $application): ChatThread {
            $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $tenant->tenantProfile()->firstOrCreate()->id,
                'status' => 'pending', 'move_in_date' => today(), 'duration_months' => 6, 'requested_slots' => 1])->save();

            return app(ApplicationConversationService::class)->openForSubmission($application, $property);
        });

        return [$tenant, $property->landlordProfile->user, $thread, $application];
    }

    public function test_async_post_returns_only_persisted_safe_message_fields_for_both_participants(): void
    {
        [$tenant, $landlord, $thread] = $this->conversation();
        foreach ([$tenant, $landlord] as $actor) {
            $response = $this->actingAs($actor)->postJson(route($actor->role.'.conversations.messages.store', $thread), [
                'message' => "Salam 😊\n<script>untrusted</script>", 'sender_id' => 999, 'read_at' => now(),
            ])->assertCreated()->assertJsonPath('success', true)->assertJsonPath('message.sender_id', $actor->id);
            $data = $response->json('message');
            $this->assertSame(['id', 'chat_thread_id', 'sender_id', 'message', 'message_type', 'created_at', 'read_at'], array_keys($data));
            $this->assertDatabaseHas('chat_messages', ['id' => $data['id'], 'sender_id' => $actor->id, 'message' => $data['message']]);
        }
        Http::assertNothingSent();
    }

    public function test_validation_and_closed_conversation_json_is_safe_even_when_debug_is_enabled(): void
    {
        config(['app.debug' => true]);
        [$tenant, , $thread, $application] = $this->conversation();
        $this->actingAs($tenant)->postJson(route('tenant.conversations.messages.store', $thread), ['message' => ' '])->assertUnprocessable()->assertJsonValidationErrors('message')->assertJsonMissingPath('trace');
        $application->status = 'rejected';
        $application->save();
        $this->postJson(route('tenant.conversations.messages.store', $thread), ['message' => 'Too late'])->assertStatus(409)->assertJsonMissingPath('trace')->assertJsonMissingPath('exception');
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_cross_conversation_json_access_and_guest_access_are_rejected(): void
    {
        [, , $thread] = $this->conversation();
        $url = route('tenant.conversations.show', [$thread, 'after_id' => 0]);
        $this->getJson($url)->assertUnauthorized()->assertJsonMissingPath('trace');
        $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound()->assertJsonMissingPath('trace');
        $this->postJson(route('tenant.conversations.messages.store', $thread), ['message' => 'Intrusion'])->assertNotFound()->assertJsonMissingPath('trace');
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_history_sync_walks_all_bounded_pages_with_a_fixed_ceiling_and_excludes_other_threads(): void
    {
        [$tenant, , $thread] = $this->conversation();
        [$other, , $otherThread] = $this->conversation();
        ChatMessage::factory()->create(['chat_thread_id' => $otherThread->id, 'sender_id' => $other->id, 'message' => 'OTHER THREAD SECRET']);
        $ids = [];
        for ($index = 0; $index < 75; $index++) {
            $ids[] = ChatMessage::factory()->create(['chat_thread_id' => $thread->id, 'sender_id' => $tenant->id])->id;
        }
        $this->actingAs($tenant);
        $after = 0;
        $until = null;
        $found = [];
        do {
            $response = $this->getJson(route('tenant.conversations.show', [$thread, 'after_id' => $after] + ($until === null ? [] : ['until_id' => $until])))
                ->assertOk()->assertJsonPath('can_send', true)->assertDontSee('OTHER THREAD SECRET');
            $data = $response->json();
            $this->assertLessThanOrEqual(30, count($data['messages']));
            $found = array_merge($found, array_column($data['messages'], 'id'));
            $after = $data['next_after_id'];
            $until = $data['until_id'];
            if (count($found) === 30) {
                ChatMessage::factory()->create(['chat_thread_id' => $thread->id, 'sender_id' => $tenant->id, 'message' => 'New after snapshot']);
            }
        } while ($data['has_more']);
        $this->assertSame($ids, $found);
        $this->getJson(route('tenant.conversations.show', [$thread, 'after_id' => $after]))->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.message', 'New after snapshot');
        $this->assertSame(0, ChatMessage::whereNotNull('read_at')->count());
    }

    public function test_sync_reports_closure_and_rejects_invalid_cursors(): void
    {
        [$tenant, , $thread, $application] = $this->conversation();
        $application->status = 'withdrawn';
        $application->save();
        $this->actingAs($tenant)->getJson(route('tenant.conversations.show', [$thread, 'after_id' => 0]))->assertOk()->assertJsonPath('status', 'closed')->assertJsonPath('can_send', false);
        $this->getJson(route('tenant.conversations.show', [$thread, 'after_id' => -1]))->assertUnprocessable();
        $this->getJson(route('tenant.conversations.show', [$thread, 'after_id' => 4, 'until_id' => 3]))->assertUnprocessable();
    }

    public function test_existing_form_submission_and_safe_blade_rendering_remain_functional(): void
    {
        [$tenant, , $thread] = $this->conversation();
        $html = '<script>alert("xss")</script>';
        $this->actingAs($tenant)->post(route('tenant.conversations.messages.store', $thread), ['message' => $html])->assertRedirect()->assertSessionHas('status', 'Message sent.');
        $this->get(route('tenant.conversations.show', $thread))->assertOk()->assertSee($html)->assertDontSee($html, false)
            ->assertSee('data-chat-root', false)->assertSee('data-chat-sync', false);

    }

    public function test_database_failure_json_never_claims_persistence_or_exposes_private_details(): void
    {
        config(['app.debug' => true]);
        [$tenant, , $thread] = $this->conversation();
        DB::statement("CREATE TRIGGER fail_realtime_insert BEFORE INSERT ON chat_messages BEGIN SELECT RAISE(ABORT, 'synthetic private failure'); END");
        $this->actingAs($tenant)->postJson(route('tenant.conversations.messages.store', $thread), ['message' => 'PRIVATE UNSENT CANARY'])
            ->assertStatus(503)->assertJsonPath('success', false)->assertJsonMissingPath('trace')->assertJsonMissingPath('exception')
            ->assertDontSee('PRIVATE UNSENT CANARY')->assertDontSee('synthetic private failure');
        $this->assertDatabaseCount('chat_messages', 0);
    }
}
