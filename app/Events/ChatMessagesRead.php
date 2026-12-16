<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class ChatMessagesRead implements ShouldBroadcastNow, ShouldDispatchAfterCommit
{
    public const EVENT_NAME = 'chat.messages.read.v1';

    /** @param list<array{id: int, read_at: string}> $messages */
    public function __construct(private readonly int $threadId, private readonly int $readerId, private readonly array $messages) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('chat.'.$this->threadId)];
    }

    public function broadcastAs(): string
    {
        return self::EVENT_NAME;
    }

    public function broadcastConnections(): array
    {
        return ['reverb'];
    }

    public function broadcastWith(): array
    {
        return ['chat_thread_id' => $this->threadId, 'reader_id' => $this->readerId, 'messages' => $this->messages];
    }
}
