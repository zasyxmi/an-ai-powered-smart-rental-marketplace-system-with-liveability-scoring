<?php

use App\Models\ChatThread;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

Broadcast::channel('chat.user.{userId}', function (User $user, string $userId): bool {
    return request()->input('channel_name') === 'private-chat.user.'.$userId
        && filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
        && (int) $userId === (int) $user->id && Gate::forUser($user)->allows('viewAny', ChatThread::class);
}, ['guards' => ['web']]);

Broadcast::channel('chat.{threadId}', function (User $user, string $threadId): bool {
    if (request()->input('channel_name') !== 'private-chat.'.$threadId
        || filter_var($threadId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
        return false;
    }

    $thread = ChatThread::find($threadId);

    return $thread !== null && Gate::forUser($user)->allows('subscribe', $thread);
}, ['guards' => ['web']]);
