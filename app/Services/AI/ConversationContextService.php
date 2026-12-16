<?php

namespace App\Services\AI;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ConversationContextService
{
    /** @return array<string, mixed> */
    public function load(Request $request, int $property, ?string $id): array
    {
        if (config('session.driver') === 'cookie') {
            throw new \LogicException('Server-side sessions are required for conversation memory.');
        }
        $identity = $request->user()?->id ?? 'guest';
        $all = $request->session()->get('ask_ai_context', []);
        $all = array_filter($all, fn ($entry) => ($entry['identity'] ?? null) === $identity && ($entry['last_activity'] ?? 0) >= now()->timestamp - (int) config('ask-ai.conversation_idle_minutes', 30) * 60);
        $request->session()->put('ask_ai_context', $all);
        if ($id !== null) {
            if (! isset($all[$id]) || $all[$id]['property_id'] !== $property) {
                throw ValidationException::withMessages(['conversation_id' => 'This conversation expired or is unavailable. Start a new chat.']);
            }

            return $all[$id];
        }

        return ['id' => (string) Str::uuid(), 'identity' => $identity, 'property_id' => $property, 'last_activity' => now()->timestamp, 'turns' => []];
    }

    public function save(Request $request, array $conversation, array $state): void
    {
        $conversation['turns'][] = array_intersect_key($state, array_flip(['topic', 'occupants', 'duration', 'categories', 'fields', 'language', 'pending']));
        $conversation['turns'] = array_slice($conversation['turns'], -max(1, min(5, (int) config('ask-ai.conversation_turns', 5))));
        $conversation['last_activity'] = now()->timestamp;
        if (strlen(json_encode($conversation)) > max(512, min(8192, (int) config('ask-ai.conversation_max_bytes', 4096)))) {
            $conversation['turns'] = array_slice($conversation['turns'], -1);
            if (strlen(json_encode($conversation)) > max(512, min(8192, (int) config('ask-ai.conversation_max_bytes', 4096)))) {
                $conversation['turns'] = [];
            }
        }
        $all = $request->session()->get('ask_ai_context', []);
        $all[$conversation['id']] = $conversation;
        $request->session()->put('ask_ai_context', array_slice($all, -5, null, true));
    }

    public function reset(Request $request, int $property, string $id): void
    {
        $this->load($request, $property, $id);
        $request->session()->forget('ask_ai_context.'.$id);
    }
}
