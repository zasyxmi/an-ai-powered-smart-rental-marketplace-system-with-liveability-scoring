<?php

namespace App\Policies;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ChatMessagePolicy
{
    public function __construct(private ChatThreadPolicy $threads) {}

    public function view(User $user, ChatMessage $message): Response
    {
        $raw = $message->getAttributes();
        if (! $message->exists || ! isset($raw['chat_thread_id'], $raw['sender_id'])) {
            return Response::denyAsNotFound();
        }
        $thread = $message->chatThread;
        if (! $thread instanceof ChatThread || (int) $thread->id !== (int) $raw['chat_thread_id'] || ! $this->threads->view($user, $thread)->allowed()) {
            return Response::denyAsNotFound();
        }
        $participants = $thread->getAttributes();
        $sender = filter_var($raw['sender_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $sender !== false && in_array($sender, [(int) ($participants['tenant_id'] ?? 0), (int) ($participants['landlord_id'] ?? 0)], true)
            ? Response::allow() : Response::denyAsNotFound();
    }

    public function markRead(User $user, ChatMessage $message): bool
    {
        return $this->view($user, $message)->allowed() && (int) $message->sender_id !== (int) $user->id;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ChatMessage $message): bool
    {
        return false;
    }

    public function delete(User $user, ChatMessage $message): bool
    {
        return false;
    }
}
