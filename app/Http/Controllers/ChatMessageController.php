<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreChatMessageRequest;
use App\Services\ChatMessageService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

class ChatMessageController extends Controller
{
    public function store(StoreChatMessageRequest $request, int $thread, ChatMessageService $messages): RedirectResponse|JsonResponse
    {
        try {
            $message = $messages->send($request->user(), $thread, $request->validated('message'));
        } catch (QueryException) {
            Log::warning('chat.message_persistence_failed', ['thread_id' => $thread]);

            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'We could not confirm that your message was saved. Refresh the conversation before trying again.'], 503);
            }

            return redirect()->route($request->user()->role.'.conversations.show', $thread)
                ->withErrors(['message' => 'We could not confirm that your message was saved. Refresh the conversation before trying again.'])
                ->withInput($request->safe()->only('message'));
        }

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message->chatPayload()], 201);
        }

        return redirect()->to(route($request->user()->role.'.conversations.show', $thread).'#message-'.$message->id)
            ->with('status', 'Message sent.');
    }
}
