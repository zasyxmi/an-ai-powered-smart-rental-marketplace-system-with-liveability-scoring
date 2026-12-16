<?php

namespace Tests\Feature;

use App\Events\ChatMessagesRead;
use App\Events\ChatUnreadChanged;
use App\Jobs\BroadcastChatRead;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ApplicationConversationService;
use App\Services\ChatReadService;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\BuildsChatTestSchema;
use Tests\TestCase;

class ChatReadStatusTest extends TestCase
{
    use BuildsChatTestSchema;

    /** @return array{User, User, ChatThread, ChatMessage} */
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
        $message = ChatMessage::factory()->create(['chat_thread_id' => $thread->id, 'sender_id' => $tenant->id]);

        return [$tenant, $property->landlordProfile->user, $thread, $message];
    }

    public function test_only_recipient_can_acknowledge_and_first_timestamp_is_preserved(): void
    {
        $this->freezeTime();
        [$tenant, $landlord, $thread, $message] = $this->conversation();
        $url = route('landlord.conversations.reads.store', $thread);
        $this->assertNull($message->read_at);
        $this->actingAs($tenant)->postJson(route('tenant.conversations.reads.store', $thread), ['message_ids' => [$message->id]])->assertForbidden();
        $this->assertNull($message->fresh()->read_at);
        $this->actingAs($landlord)->postJson($url, ['message_ids' => [$message->id], 'read_at' => '2099-01-01', 'reader_id' => $tenant->id])->assertOk();
        $stamp = $message->fresh()->read_at;
        $this->assertSame(now()->toDateTimeString(), $stamp->toDateTimeString());
        $this->travel(10)->minutes();
        $this->postJson($url, ['message_ids' => [$message->id]])->assertOk();
        $this->assertTrue($stamp->equalTo($message->fresh()->read_at));
        $this->assertNull($thread->fresh()->last_message_at);
        Http::assertNothingSent();
    }

    public function test_unread_counts_are_authorized_and_exclude_outgoing_and_unrelated_senders(): void
    {
        [$tenant, $landlord, $thread, $message] = $this->conversation();
        [, , $otherThread] = $this->conversation();
        ChatMessage::factory()->create(['chat_thread_id' => $thread->id, 'sender_id' => $landlord->id]);
        ChatMessage::factory()->create(['chat_thread_id' => $thread->id, 'sender_id' => User::factory()->create()->id]);
        $this->assertSame(1, app(ChatReadService::class)->total($landlord));
        $this->assertSame(1, app(ChatReadService::class)->total($tenant));
        $this->actingAs($landlord)->getJson(route('landlord.conversations.unread', ['thread_ids' => [$thread->id, $otherThread->id]]))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonCount(1, 'conversations')->assertJsonPath('conversations.0.unread_count', 1);
        $this->get(route('landlord.conversations.index'))->assertOk()->assertSee('data-chat-total-unread', false);
        $this->assertNull($message->fresh()->read_at);
        $this->postJson(route('landlord.conversations.reads.store', $thread), ['message_ids' => [$message->id]])->assertOk();
        $this->assertSame(0, app(ChatReadService::class)->total($landlord));
    }

    public function test_cross_thread_ids_are_rejected_atomically_and_unrelated_users_cannot_read(): void
    {
        [, $landlord, $thread, $message] = $this->conversation();
        [, , , $otherMessage] = $this->conversation();
        $this->actingAs($landlord)->postJson(route('landlord.conversations.reads.store', $thread), ['message_ids' => [$message->id, $otherMessage->id]])->assertNotFound();
        $this->assertNull($message->fresh()->read_at);
        $this->actingAs(User::factory()->create())->postJson(route('tenant.conversations.reads.store', $thread), ['message_ids' => [$message->id]])->assertNotFound();
        $this->getJson(route('tenant.conversations.unread'))->assertOk()->assertJsonPath('total', 0);
    }

    public function test_closed_history_can_be_read_without_reopening_or_changing_activity(): void
    {
        [, $landlord, $thread, $message] = $this->conversation();
        $thread->status = 'closed';
        $thread->closed_at = now();
        $thread->save();
        $this->actingAs($landlord)->postJson(route('landlord.conversations.reads.store', $thread), ['message_ids' => [$message->id]])->assertOk();
        $this->assertNotNull($message->fresh()->read_at);
        $this->assertSame('closed', $thread->fresh()->status);
        $this->assertNull($thread->fresh()->last_message_at);
    }

    public function test_read_broadcast_is_queued_after_outer_commit_and_rollback_discards_it(): void
    {
        Queue::fake([BroadcastChatRead::class]);
        [, $landlord, $thread, $message] = $this->conversation();
        config(['broadcasting.default' => 'reverb']);
        DB::beginTransaction();
        app(ChatReadService::class)->mark($landlord, $thread->id, [$message->id]);
        Queue::assertNothingPushed();
        DB::rollBack();
        Queue::assertNothingPushed();
        $this->assertNull($message->fresh()->read_at);
        DB::beginTransaction();
        app(ChatReadService::class)->mark($landlord, $thread->id, [$message->id]);
        Queue::assertNothingPushed();
        DB::commit();
        Queue::assertPushed(BroadcastChatRead::class, 1);
        app(ChatReadService::class)->mark($landlord, $thread->id, [$message->id]);
        Queue::assertPushed(BroadcastChatRead::class, 1);
    }

    public function test_read_receipt_event_uses_actual_timestamps_and_private_channel_without_bodies(): void
    {
        Event::fake([ChatMessagesRead::class, ChatUnreadChanged::class]);
        [, $landlord, $thread, $message] = $this->conversation();
        config(['broadcasting.default' => 'reverb', 'queue.default' => 'sync']);
        app(ChatReadService::class)->mark($landlord, $thread->id, [$message->id]);
        Event::assertDispatched(ChatMessagesRead::class, function (ChatMessagesRead $event) use ($thread, $message, $landlord): bool {
            $this->assertSame('private-chat.'.$thread->id, $event->broadcastOn()[0]->name);
            $this->assertSame(['chat_thread_id', 'reader_id', 'messages'], array_keys($event->broadcastWith()));
            $this->assertSame($message->fresh()->read_at->toIso8601String(), $event->broadcastWith()['messages'][0]['read_at']);

            return $event->broadcastWith()['reader_id'] === $landlord->id;
        });
        Event::assertDispatched(ChatUnreadChanged::class, fn ($event): bool => $event->broadcastOn()[0]->name === 'private-chat.user.'.$landlord->id && $event->broadcastWith() === ['user_id' => $landlord->id]);
    }

    public function test_read_delivery_failure_does_not_undo_committed_acknowledgement(): void
    {
        [, $landlord, $thread, $message] = $this->conversation();
        config(['broadcasting.default' => 'reverb', 'queue.default' => 'sync', 'broadcasting.connections.reverb.driver' => 'synthetic-read-failure']);
        $transport = Mockery::mock(Broadcaster::class);
        $transport->shouldReceive('broadcast')->once()->andThrow(new \RuntimeException('PRIVATE EXCEPTION'));
        Broadcast::extend('synthetic-read-failure', fn () => $transport);
        Broadcast::purge('reverb');
        Log::shouldReceive('warning')->once()->with('chat.read_broadcast_delivery_failed', ['thread_id' => $thread->id]);
        $this->actingAs($landlord)->postJson(route('landlord.conversations.reads.store', $thread), ['message_ids' => [$message->id]])->assertOk();
        $this->assertNotNull($message->fresh()->read_at);
    }

    public function test_user_count_channels_allow_only_the_same_verified_identity(): void
    {
        [$tenant, $landlord] = $this->conversation();
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => ['driver' => 'reverb', 'key' => 'synthetic-key', 'secret' => 'synthetic-secret', 'app_id' => 'synthetic-app', 'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false]]]);
        Broadcast::purge('reverb');
        require base_path('routes/channels.php');
        foreach ([$tenant, $landlord] as $actor) {
            $this->actingAs($actor)->postJson('/broadcasting/auth', ['channel_name' => 'private-chat.user.'.$actor->id, 'socket_id' => '123.456'])->assertOk();
        }
        $this->actingAs($tenant)->postJson('/broadcasting/auth', ['channel_name' => 'private-chat.user.'.$landlord->id, 'socket_id' => '123.456'])->assertForbidden();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->postJson('/broadcasting/auth', ['channel_name' => 'private-chat.user.'.$admin->id, 'socket_id' => '123.456'])->assertForbidden();
    }

    public function test_read_endpoint_keeps_csrf_protection(): void
    {
        [, $landlord, $thread, $message] = $this->conversation();
        $this->app->bind(PreventRequestForgery::class, function ($app) {
            return new class($app, $app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests(): bool
                {
                    return false;
                }
            };
        });
        $this->actingAs($landlord)->postJson(route('landlord.conversations.reads.store', $thread), ['message_ids' => [$message->id]])->assertStatus(419);
        $this->assertNull($message->fresh()->read_at);
    }

    public function test_read_state_reconciliation_is_outgoing_only_and_read_only(): void
    {
        [$tenant, $landlord, $thread, $message] = $this->conversation();
        $this->actingAs($tenant)->getJson(route('tenant.conversations.reads.index', [$thread, 'message_ids' => [$message->id]]))->assertOk()->assertJsonPath('messages.0.read_at', null);
        $this->assertNull($message->fresh()->read_at);
        app(ChatReadService::class)->mark($landlord, $thread->id, [$message->id]);
        $this->getJson(route('tenant.conversations.reads.index', [$thread, 'message_ids' => [$message->id]]))->assertOk()->assertJsonPath('messages.0.read_at', $message->fresh()->read_at->toIso8601String());

    }
}
