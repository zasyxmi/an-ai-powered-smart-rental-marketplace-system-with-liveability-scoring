<?php

namespace App\Services;

use App\Jobs\BroadcastChatRead;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ChatReadService
{
    public function __construct(private ApplicationConversationService $conversations) {}

    /** @param list<int> $ids */
    public function mark(User $actor, int $threadId, array $ids): array
    {
        $this->conversations->forParticipant($actor)->findOrFail($threadId);

        return DB::transaction(function () use ($actor, $threadId, $ids): array {
            $thread = ChatThread::whereKey($threadId)->lockForUpdate()->firstOrFail();
            $actor = User::findOrFail($actor->id);
            Gate::forUser($actor)->authorize('view', $thread);
            $messages = $thread->messages()->whereKey($ids)->lockForUpdate()->get(['id', 'chat_thread_id', 'sender_id', 'read_at']);
            abort_unless($messages->count() === count($ids), 404);
            foreach ($messages as $message) {
                $message->setRelation('chatThread', $thread);
                Gate::forUser($actor)->authorize('markRead', $message);
            }
            $changed = $messages->whereNull('read_at')->modelKeys();
            if ($changed !== []) {
                DB::table('chat_messages')->where('chat_thread_id', $thread->id)->whereIn('id', $changed)
                    ->whereNull('read_at')->update(['read_at' => now()->startOfSecond()]);
                DB::afterCommit(function () use ($threadId, $actor, $changed): void {
                    if (config('broadcasting.default') !== 'reverb') {
                        return;
                    }
                    try {
                        Bus::dispatch(new BroadcastChatRead($threadId, (int) $actor->id, $changed));
                    } catch (\Throwable) {
                        Log::warning('chat.read_broadcast_enqueue_failed', ['thread_id' => $threadId]);
                    }
                });
            }

            return $thread->messages()->whereKey($ids)->get(['id', 'read_at'])->map(fn (ChatMessage $message): array => ['id' => $message->id, 'read_at' => $message->read_at?->toIso8601String()])->all();
        }, 3);
    }

    /** Read-only reconciliation for displayed outgoing messages. @param list<int> $ids */
    public function states(User $actor, int $threadId, array $ids): array
    {
        $thread = $this->conversations->forParticipant($actor)->findOrFail($threadId);
        Gate::forUser($actor)->authorize('view', $thread);
        $messages = $thread->messages()->whereKey($ids)->where('sender_id', $actor->id)->get(['id', 'read_at']);
        abort_unless($messages->count() === count($ids), 404);

        return $messages->map(fn (ChatMessage $message): array => ['id' => $message->id, 'read_at' => $message->read_at?->toIso8601String()])->all();
    }

    public function total(User $actor): int
    {
        Gate::forUser($actor)->authorize('viewAny', ChatThread::class);
        if (! $this->conversations->ready()) {
            return 0;
        }
        $other = $actor->role === 'tenant' ? 'landlord_id' : 'tenant_id';
        $authorized = $this->conversations->forParticipant($actor)->withoutEagerLoads()->select('chat_threads.id');

        return ChatMessage::join('chat_threads', 'chat_threads.id', '=', 'chat_messages.chat_thread_id')
            ->whereIn('chat_threads.id', $authorized)->whereNull('chat_messages.read_at')
            ->whereColumn('chat_messages.sender_id', 'chat_threads.'.$other)->count();
    }

    /** @param list<int> $ids */
    public function summary(User $actor, array $ids): array
    {
        $threads = $ids === [] ? collect() : $this->conversations->forParticipant($actor)->withoutEagerLoads()
            ->with('latestMessage:id,chat_thread_id,sender_id,message,created_at')->whereKey($ids)->get();

        return ['user_id' => (int) $actor->id, 'total' => $this->total($actor), 'conversations' => $threads->map(fn (ChatThread $thread): array => [
            'id' => $thread->id, 'unread_count' => (int) $thread->unread_count,
            'preview' => $thread->latestMessage && in_array($thread->latestMessage->sender_id, [$thread->tenant_id, $thread->landlord_id], true)
                ? ($thread->latestMessage->sender_id === $actor->id ? 'You: ' : '').Str::limit($thread->latestMessage->message, 120) : 'No messages yet',
            'activity_label' => ($thread->last_message_at ?? $thread->opened_at ?? $thread->created_at)?->format('d M, H:i'),
        ])->values()->all()];
    }
}
