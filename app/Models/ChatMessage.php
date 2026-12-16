<?php

namespace App\Models;

use Database\Factories\ChatMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['message', 'message_type', 'attachment_path'])]
class ChatMessage extends Model
{
    /** @use HasFactory<ChatMessageFactory> */
    use HasFactory;

    public function chatThread(): BelongsTo
    {
        return $this->belongsTo(ChatThread::class, 'chat_thread_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /** @return array{id: int, chat_thread_id: int, sender_id: int, message: string, message_type: string, created_at: string, read_at: ?string} */
    public function chatPayload(): array
    {
        return ['id' => (int) $this->id, 'chat_thread_id' => (int) $this->chat_thread_id,
            'sender_id' => (int) $this->sender_id, 'message' => $this->message,
            'message_type' => $this->message_type, 'created_at' => $this->created_at->toIso8601String(), 'read_at' => $this->read_at?->toIso8601String()];
    }

    protected function casts(): array
    {
        return [
            'chat_thread_id' => 'integer',
            'sender_id' => 'integer',
            'read_at' => 'datetime',
        ];
    }
}
