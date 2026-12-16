<?php

namespace App\Jobs;

use App\Events\ChatMessageSent;
use App\Events\ChatUnreadChanged;
use App\Models\ChatMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

class BroadcastChatMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 15;

    /** Queue payload contains an internal ID, never private text or a model graph. */
    public function __construct(public readonly int $messageId)
    {
        $this->onQueue('chat-broadcasts');
        $this->afterCommit();
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (config('broadcasting.default') !== 'reverb') {
            return;
        }

        try {
            $message = ChatMessage::with('chatThread:id,tenant_id,landlord_id,property_id')
                ->find($this->messageId, ['id', 'chat_thread_id', 'sender_id', 'message', 'message_type', 'created_at', 'read_at']);
            $thread = $message?->chatThread;
            if ($message === null) {
                return;
            }
            if ($thread === null || ! in_array((int) $message->sender_id, [$thread->tenant_id, $thread->landlord_id], true)) {
                Log::warning('chat.broadcast_delivery_failed', ['message_id' => $this->messageId]);

                return;
            }
            if (! $thread->hasActiveBroadcastParticipants()) {
                return;
            }

            Event::dispatch(ChatMessageSent::fromMessage($message));
            Event::dispatch(new ChatUnreadChanged((int) $message->sender_id === $thread->tenant_id ? $thread->landlord_id : $thread->tenant_id));
        } catch (Throwable) {
            /** Do not forward provider exceptions, SQL bindings or private payloads to logs. */
            Log::warning('chat.broadcast_delivery_failed', ['message_id' => $this->messageId]);
        }
    }
}
