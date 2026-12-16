<?php

namespace App\Jobs;

use App\Events\ChatMessagesRead;
use App\Events\ChatUnreadChanged;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

class BroadcastChatRead implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 15;

    /** @param list<int> $messageIds */
    public function __construct(public readonly int $threadId, public readonly int $readerId, public readonly array $messageIds)
    {
        $this->onQueue('chat-broadcasts');
        $this->afterCommit();
    }

    public function handle(): void
    {
        if (config('broadcasting.default') !== 'reverb') {
            return;
        }
        try {
            $thread = ChatThread::find($this->threadId);
            if ($thread === null || ! in_array($this->readerId, [$thread->tenant_id, $thread->landlord_id], true)
                || ! $thread->hasActiveBroadcastParticipants()) {
                return;
            }
            $senderId = $thread->tenant_id === $this->readerId ? $thread->landlord_id : $thread->tenant_id;
            $messages = $thread->messages()->whereIn('id', $this->messageIds)->where('sender_id', $senderId)
                ->whereNotNull('read_at')->get(['id', 'read_at'])->map(fn (ChatMessage $message): array => ['id' => $message->id, 'read_at' => $message->read_at->toIso8601String()])->all();
            if ($messages !== []) {
                Event::dispatch(new ChatMessagesRead($this->threadId, $this->readerId, $messages));
                Event::dispatch(new ChatUnreadChanged($this->readerId));
            }
        } catch (\Throwable) {
            Log::warning('chat.read_broadcast_delivery_failed', ['thread_id' => $this->threadId]);
        }
    }
}
