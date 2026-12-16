<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class ChatUnreadChanged implements ShouldBroadcastNow, ShouldDispatchAfterCommit
{
    public const EVENT_NAME = 'chat.unread.changed.v1';

    public function __construct(private readonly int $userId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('chat.user.'.$this->userId)];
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
        return ['user_id' => $this->userId];
    }
}
