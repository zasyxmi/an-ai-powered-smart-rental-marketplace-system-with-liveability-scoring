<?php

namespace App\Events;

use App\Models\ChatMessage;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class ChatMessageSent implements ShouldBroadcastNow, ShouldDispatchAfterCommit
{
    public const EVENT_NAME = 'chat.message.sent.v1';

    /** @param array{id: int, chat_thread_id: int, sender_id: int, message: string, message_type: string, created_at: string, read_at: ?string} $payload */
    private function __construct(private readonly array $payload) {}

    public static function fromMessage(ChatMessage $message): self
    {
        $thread = $message->chatThread;
        if (! $message->exists || $message->id < 1 || $message->created_at === null || $message->message_type !== 'text'
            || $thread === null || $thread->tenant_id < 1 || $thread->landlord_id < 1 || $thread->property_id < 1
            || $thread->tenant_id === $thread->landlord_id || ! in_array($message->sender_id, [$thread->tenant_id, $thread->landlord_id], true)) {
            throw new \LogicException('Message is not eligible for private broadcasting.');
        }

        return new self($message->chatPayload());
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('chat.'.$this->payload['chat_thread_id'])];
    }

    public function broadcastAs(): string
    {
        return self::EVENT_NAME;
    }

    /** @return list<string> */
    public function broadcastConnections(): array
    {
        return ['reverb'];
    }

    /** @return array{id: int, chat_thread_id: int, sender_id: int, message: string, message_type: string, created_at: string, read_at: ?string} */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
