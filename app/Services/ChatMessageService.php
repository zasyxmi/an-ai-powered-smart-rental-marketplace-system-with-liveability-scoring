<?php

namespace App\Services;

use App\Jobs\BroadcastChatMessage;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ChatMessageService
{
    public function __construct(private ApplicationConversationService $conversations) {}

    /** @return array{message: list<string>} */
    public static function rules(): array
    {
        return ['message' => ['required', 'string', 'max:'.self::maximumLength(), 'regex:/[^\s\p{Z}\x{200B}\x{FEFF}]/u', 'not_regex:/\x00/u']];
    }

    public static function maximumLength(): int
    {
        return max(1, min(2000, (int) config('chat.max_message_length', 2000)));
    }

    public function send(User $actor, int $threadId, string $text): ChatMessage
    {
        $reference = $this->conversations->forParticipant($actor)->findOrFail($threadId);
        Gate::forUser($actor)->authorize('view', $reference);
        Validator::make(['message' => $text], self::rules())->validate();

        return DB::transaction(function () use ($actor, $reference, $text): ChatMessage {
            Property::whereKey($reference->property_id)->lockForUpdate()->firstOrFail();
            $application = RentalApplication::whereKey($reference->rental_application_id)->lockForUpdate()->firstOrFail();
            $thread = ChatThread::whereKey($reference->id)->lockForUpdate()->firstOrFail();
            $currentActor = User::findOrFail($actor->id);
            Gate::forUser($currentActor)->authorize('view', $thread);
            abort_unless($thread->rental_application_id === $application->id && $thread->property_id === $application->property_id, 409, 'Conversation information changed. Please refresh.');
            $thread->setRelation('rentalApplication', $application);
            abort_unless(Gate::forUser($currentActor)->allows('sendMessage', $thread), 409, 'This conversation is closed or unavailable for new messages.');

            $message = new ChatMessage;
            $message->chat_thread_id = $thread->id;
            $message->sender_id = $currentActor->id;
            $message->message = $text;
            $message->message_type = 'text';
            $message->attachment_path = null;
            $message->read_at = null;
            $message->created_at = now();
            $message->updated_at = $message->created_at;
            if (! $message->saveOrFail()) {
                throw ValidationException::withMessages(['message' => 'Your message could not be saved. Please refresh before trying again.']);
            }
            $message->refresh();
            if ($thread->last_message_at === null || $thread->last_message_at->lt($message->created_at)) {
                $thread->last_message_at = $message->created_at;
            }
            if (! $thread->saveOrFail()) {
                throw ValidationException::withMessages(['message' => 'Your message could not be saved. Please refresh before trying again.']);
            }

            $messageId = (int) $message->id;
            DB::afterCommit(function () use ($messageId): void {
                if (config('broadcasting.default') !== 'reverb') {
                    return;
                }

                try {
                    Bus::dispatch(new BroadcastChatMessage($messageId));
                } catch (\Throwable) {
                    Log::warning('chat.broadcast_enqueue_failed', ['message_id' => $messageId]);
                }
            });

            return $message;
        }, 3);
    }

    public function history(User $actor, ChatThread $thread, ?string $encodedCursor): CursorPaginator
    {
        Gate::forUser($actor)->authorize('view', $thread);
        $cursor = null;
        if ($encodedCursor !== null) {
            $cursor = Cursor::fromEncoded($encodedCursor);
            $valid = Validator::make($cursor?->toArray() ?? [], ['created_at' => ['required', 'date'], 'id' => ['required', 'integer', 'min:1'], '_pointsToNextItems' => ['required', 'boolean']]);
            if ($valid->fails()) {
                throw ValidationException::withMessages(['cursor' => 'The message history link is invalid. Open the latest messages again.']);
            }
        }

        return $thread->messages()->whereIn('sender_id', [$thread->tenant_id, $thread->landlord_id])
            ->whereNotNull('created_at')->with('sender:id,name')->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(max(1, min(50, (int) config('chat.messages_per_page', 30))),
                ['id', 'chat_thread_id', 'sender_id', 'message', 'message_type', 'created_at', 'read_at'], 'cursor', $cursor);
    }

    /** @return array{messages: array, next_after_id: int, until_id: int, has_more: bool, can_send: bool, status: string} */
    public function synchronize(User $actor, ChatThread $thread, int $afterId, ?int $untilId): array
    {
        Gate::forUser($actor)->authorize('view', $thread);
        $query = $thread->messages()->whereIn('sender_id', [$thread->tenant_id, $thread->landlord_id])
            ->where('message_type', 'text')->whereNotNull('created_at');
        $latest = max($afterId, (int) (clone $query)->max('id'));
        $ceiling = $untilId === null ? $latest : min($untilId, $latest);
        $rows = $query->where('id', '>', $afterId)->where('id', '<=', $ceiling)->orderBy('id')->limit(31)
            ->get(['id', 'chat_thread_id', 'sender_id', 'message', 'message_type', 'created_at', 'read_at']);
        $more = $rows->count() > 30;
        $rows = $rows->take(30);

        return ['messages' => $rows->map(fn (ChatMessage $message): array => $message->chatPayload())->values()->all(),
            'next_after_id' => $more ? (int) $rows->last()->id : $ceiling, 'until_id' => $ceiling, 'has_more' => $more,
            'can_send' => Gate::forUser($actor)->allows('sendMessage', $thread),
            'status' => $thread->closed_at !== null ? 'closed' : $thread->status];
    }
}
