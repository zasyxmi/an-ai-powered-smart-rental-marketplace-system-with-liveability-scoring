<?php

namespace Tests\Feature;

use App\Events\ChatMessageSent;
use App\Events\ChatUnreadChanged;
use App\Jobs\BroadcastChatMessage;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ApplicationConversationService;
use App\Services\ChatMessageService;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\BuildsChatTestSchema;
use Tests\TestCase;

class ChatMessageBroadcastingTest extends TestCase
{
    use BuildsChatTestSchema;

    /** @return array{User, User, ChatThread, RentalApplication} */
    private function conversation(): array
    {
        config(['broadcasting.default' => 'reverb', 'queue.default' => 'sync']);
        $tenant = User::factory()->create();
        $property = Property::factory()->create();
        $application = new RentalApplication;
        $thread = DB::transaction(function () use ($tenant, $property, $application): ChatThread {
            $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $tenant->tenantProfile()->firstOrCreate()->id,
                'move_in_date' => today(), 'duration_months' => 6, 'requested_slots' => 1, 'status' => 'pending'])->save();

            return app(ApplicationConversationService::class)->openForSubmission($application, $property);
        });

        return [$tenant, $property->landlordProfile->user, $thread, $application];
    }

    public static function participants(): array
    {
        return [['tenant'], ['landlord']];
    }

    #[DataProvider('participants')]
    public function test_authorized_send_dispatches_one_event_with_explicit_private_payload(string $role): void
    {
        Event::fake([ChatMessageSent::class, ChatUnreadChanged::class]);
        [$tenant, $landlord, $thread] = $this->conversation();
        $actor = $role === 'tenant' ? $tenant : $landlord;
        $this->actingAs($actor)->post(route($role.'.conversations.messages.store', $thread), ['message' => "Hello 😊\nUntrusted <b>text</b>"])->assertSessionHas('status', 'Message sent.');
        $message = ChatMessage::sole();
        Event::assertDispatchedTimes(ChatMessageSent::class, 1);
        Event::assertDispatched(ChatMessageSent::class, function (ChatMessageSent $event) use ($message, $thread, $actor): bool {
            $payload = $event->broadcastWith();
            $this->assertSame(['id', 'chat_thread_id', 'sender_id', 'message', 'message_type', 'created_at', 'read_at'], array_keys($payload));
            $this->assertSame($message->id, $payload['id']);
            $this->assertSame($thread->id, $payload['chat_thread_id']);
            $this->assertSame($actor->id, $payload['sender_id']);
            $this->assertSame($message->message, $payload['message']);
            $this->assertSame('text', $payload['message_type']);
            $this->assertSame($message->created_at->toIso8601String(), $payload['created_at']);
            $this->assertInstanceOf(PrivateChannel::class, $event->broadcastOn()[0]);
            $this->assertSame('private-chat.'.$thread->id, $event->broadcastOn()[0]->name);
            $this->assertSame('chat.message.sent.v1', $event->broadcastAs());
            $this->assertSame(['reverb'], $event->broadcastConnections());

            return true;
        });
        Http::assertNothingSent();
    }

    public function test_suspended_participant_prevents_broadcast_of_a_persisted_message(): void
    {
        Event::fake([ChatMessageSent::class, ChatUnreadChanged::class]);
        [$tenant, $landlord, $thread] = $this->conversation();
        $landlord->forceFill(['account_status' => 'suspended'])->save();

        $this->actingAs($tenant)->post(route('tenant.conversations.messages.store', $thread), ['message' => 'Stored only'])
            ->assertSessionHas('status', 'Message sent.');
        $this->assertDatabaseCount('chat_messages', 1);
        Event::assertNotDispatched(ChatMessageSent::class);
        Event::assertNotDispatched(ChatUnreadChanged::class);
        Http::assertNothingSent();
    }

    public function test_job_is_queued_only_after_outermost_commit_and_contains_no_body_or_model_graph(): void
    {
        Queue::fake([BroadcastChatMessage::class]);
        [$tenant, , $thread] = $this->conversation();
        DB::beginTransaction();
        $message = app(ChatMessageService::class)->send($tenant, $thread->id, 'PRIVATE QUEUE CANARY');
        Queue::assertNothingPushed();
        DB::commit();
        Queue::assertPushed(BroadcastChatMessage::class, function (BroadcastChatMessage $job) use ($message): bool {
            $this->assertStringNotContainsString('PRIVATE QUEUE CANARY', serialize($job));
            $this->assertStringNotContainsString('App\\Models', serialize($job));
            $this->assertSame('chat-broadcasts', $job->queue);
            $this->assertSame(1, $job->tries);

            return $job->messageId === $message->id;
        });
        Queue::assertPushed(BroadcastChatMessage::class, 1);
    }

    public function test_outer_rollback_discards_message_and_pending_broadcast_callback(): void
    {
        Queue::fake([BroadcastChatMessage::class]);
        Event::fake([ChatMessageSent::class, ChatUnreadChanged::class]);
        [$tenant, , $thread] = $this->conversation();
        DB::beginTransaction();
        app(ChatMessageService::class)->send($tenant, $thread->id, 'Rolled back');
        Queue::assertNothingPushed();
        DB::rollBack();
        Queue::assertNothingPushed();
        Event::assertNotDispatched(ChatMessageSent::class);
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertNull($thread->fresh()->last_message_at);
    }

    public function test_invalid_and_unauthorized_submissions_do_not_queue_broadcasts(): void
    {
        Queue::fake([BroadcastChatMessage::class]);
        [$tenant, , $thread] = $this->conversation();
        $url = route('tenant.conversations.messages.store', $thread);
        $this->actingAs($tenant)->postJson($url, ['message' => '  '])->assertUnprocessable();
        $this->actingAs(User::factory()->create())->postJson($url, ['message' => 'Intrusion'])->assertNotFound();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_closed_conversation_does_not_queue_a_broadcast(): void
    {
        Queue::fake([BroadcastChatMessage::class]);
        [$tenant, , $thread, $application] = $this->conversation();
        $application->status = 'rejected';
        $application->save();
        $this->actingAs($tenant)->postJson(route('tenant.conversations.messages.store', $thread), ['message' => 'Closed'])->assertStatus(409);
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public static function persistenceFailures(): array
    {
        return [['chat_messages', 'INSERT'], ['chat_threads', 'UPDATE']];
    }

    #[DataProvider('persistenceFailures')]
    public function test_failed_persistence_does_not_queue_broadcasts(string $table, string $operation): void
    {
        Queue::fake([BroadcastChatMessage::class]);
        [$tenant, , $thread] = $this->conversation();
        DB::statement("CREATE TRIGGER synthetic_failure BEFORE {$operation} ON {$table} BEGIN SELECT RAISE(ABORT, 'synthetic persistence failure'); END");
        $this->actingAs($tenant)->post(route('tenant.conversations.messages.store', $thread), ['message' => 'Do not broadcast'])->assertSessionHasErrors('message');
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_enqueue_failure_does_not_report_a_committed_message_as_unsaved(): void
    {
        [$tenant, , $thread] = $this->conversation();
        Bus::shouldReceive('dispatch')->once()->with(Mockery::type(BroadcastChatMessage::class))->andThrow(new RuntimeException('PRIVATE EXCEPTION CANARY'));
        Log::shouldReceive('warning')->once()->with('chat.broadcast_enqueue_failed', ['message_id' => 1]);
        $this->actingAs($tenant)->post(route('tenant.conversations.messages.store', $thread), ['message' => 'Persist despite queue failure'])->assertSessionHas('status', 'Message sent.')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('chat_messages', 1);
        $this->assertNotNull($thread->fresh()->last_message_at);
        $this->get(route('tenant.conversations.show', $thread))->assertOk()->assertSee('Persist despite queue failure');
    }

    public function test_reverb_delivery_failure_is_safely_acknowledged_without_undoing_persistence(): void
    {
        [$tenant, , $thread] = $this->conversation();
        $transport = Mockery::mock(Broadcaster::class);
        $transport->shouldReceive('broadcast')->once()->andThrow(new RuntimeException('PRIVATE PROVIDER CANARY'));
        Broadcast::extend('synthetic-transport', fn () => $transport);
        config(['broadcasting.connections.reverb.driver' => 'synthetic-transport']);
        Broadcast::purge('reverb');
        Log::shouldReceive('warning')->once()->with('chat.broadcast_delivery_failed', ['message_id' => 1]);
        $this->actingAs($tenant)->post(route('tenant.conversations.messages.store', $thread), ['message' => 'Persist despite transport failure'])->assertSessionHas('status', 'Message sent.')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('chat_messages', 1);
        $this->get(route('tenant.conversations.show', $thread))->assertOk()->assertSee('Persist despite transport failure');
        Http::assertNothingSent();
    }

    public function test_actual_broadcast_pipeline_runs_after_commit_using_a_local_fake_transport(): void
    {
        [$tenant, , $thread] = $this->conversation();
        $observed = [];
        $transport = Mockery::mock(Broadcaster::class);
        $transport->shouldReceive('broadcast')->twice()->andReturnUsing(function (array $channels, string $eventName, array $payload) use ($thread, &$observed): void {
            if ($eventName === ChatUnreadChanged::EVENT_NAME) {
                return;
            }
            $observed = ['transaction_level' => DB::transactionLevel(), 'stored_message' => ChatMessage::find($payload['id'])?->message,
                'activity' => $thread->fresh()->last_message_at, 'channel' => $channels[0]->name, 'event' => $eventName, 'payload' => $payload];

        });
        Broadcast::extend('synthetic-transport', fn () => $transport);
        config(['broadcasting.connections.reverb.driver' => 'synthetic-transport']);
        Broadcast::purge('reverb');
        DB::beginTransaction();
        app(ChatMessageService::class)->send($tenant, $thread->id, 'Committed broadcast');
        $this->assertSame([], $observed);
        DB::commit();
        $this->assertSame(0, $observed['transaction_level']);
        $this->assertSame('Committed broadcast', $observed['stored_message']);
        $this->assertNotNull($observed['activity']);
        $this->assertSame('private-chat.'.$thread->id, $observed['channel']);
        $this->assertSame('chat.message.sent.v1', $observed['event']);
        $this->assertSame('Committed broadcast', $observed['payload']['message']);
        Http::assertNothingSent();
    }

    public function test_identical_intentional_messages_have_distinct_stable_event_identifiers(): void
    {
        Event::fake([ChatMessageSent::class, ChatUnreadChanged::class]);
        [$tenant, , $thread] = $this->conversation();
        $service = app(ChatMessageService::class);
        $first = $service->send($tenant, $thread->id, 'Same intentional text');
        $second = $service->send($tenant, $thread->id, 'Same intentional text');
        Event::assertDispatchedTimes(ChatMessageSent::class, 2);
        $this->assertNotSame($first->id, $second->id);
    }

    public function test_non_reverb_configuration_never_logs_or_broadcasts_private_content(): void
    {
        Queue::fake([BroadcastChatMessage::class]);
        Event::fake([ChatMessageSent::class, ChatUnreadChanged::class]);
        [$tenant, , $thread] = $this->conversation();
        config(['broadcasting.default' => 'log']);
        app(ChatMessageService::class)->send($tenant, $thread->id, 'No private body in log broadcaster');
        Queue::assertNothingPushed();
        Event::assertNotDispatched(ChatMessageSent::class);
        $this->assertDatabaseCount('chat_messages', 1);
    }

    public function test_unverified_legacy_message_sender_is_not_broadcast(): void
    {
        Event::fake([ChatMessageSent::class, ChatUnreadChanged::class]);
        [, , $thread] = $this->conversation();
        $message = ChatMessage::factory()->create(['chat_thread_id' => $thread->id,
            'sender_id' => User::factory()->create()->id, 'message' => 'Unverified legacy content']);
        Log::shouldReceive('warning')->once()->with('chat.broadcast_delivery_failed', ['message_id' => $message->id]);
        (new BroadcastChatMessage($message->id))->handle();
        Event::assertNotDispatched(ChatMessageSent::class);
        $this->assertDatabaseCount('chat_messages', 1);
        Http::assertNothingSent();
    }
}
