<?php

namespace App\Http\Controllers;

use App\Services\AI\AskAIService;
use App\Services\AI\ConversationContextService;
use App\Services\AI\FollowUpQuestionResolver;
use App\Services\AI\PropertyRetrievalService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AskAIController extends Controller
{
    public function __invoke(Request $request, int $property, AskAIService $ai): JsonResponse
    {
        if (! config('ask-ai.enabled', true)) {
            return response()->json(['success' => false, 'message' => 'The AI assistant is temporarily unavailable.'], 503);
        }
        $input = $request->validate(['question' => ['required', 'string', 'max:'.config('ask-ai.max_question_characters', 1000)], 'conversation_id' => ['nullable', 'uuid']]);
        $identity = $request->user() ? 'user:'.$request->user()->id : 'guest:'.hash('sha256', $request->ip());
        $lock = Cache::lock('ask-ai:'.$identity, 200);
        if (! $lock->get()) {
            return response()->json(['success' => false, 'message' => 'A question is already being processed. Please wait.'], 409);
        }
        try {
            app(PropertyRetrievalService::class)->assertPublicAccess($property, $request->user());
            $memory = app(ConversationContextService::class);
            $conversation = $memory->load($request, $property, $input['conversation_id'] ?? null);
            $resolved = app(FollowUpQuestionResolver::class)->resolve($input['question'], end($conversation['turns']) ?: []);
            $result = ($resolved['state']['pending'] ?? false)
                ? ['success' => true, 'strategy' => 'clarification_required', 'message' => 'Berapa orang yang akan menyewa?', 'marketplace_answer' => null, 'marketplace_sources' => [], 'google_grounding' => [], 'errors' => []]
                : $ai->answer($property, $resolved['question'], $request->user());
            if ($result['success']) {
                $memory->save($request, $conversation, $resolved['state']);
                $result['conversation_id'] = $conversation['id'];
            }

            return response()->json($result)->header('Cache-Control', 'no-store, private');
        } catch (ModelNotFoundException) {
            return response()->json(['success' => false, 'message' => 'This property is not publicly available.'], 404);
        } catch (HttpException) {
            return response()->json(['success' => false, 'message' => 'This account cannot use the property assistant.'], 403);
        } catch (\LogicException) {
            return response()->json(['success' => false, 'message' => 'The AI assistant is temporarily unavailable.'], 503);
        } finally {
            $lock->release();
        }
    }

    public function reset(Request $request, int $property, PropertyRetrievalService $properties, ConversationContextService $memory): JsonResponse
    {
        $input = $request->validate(['conversation_id' => ['required', 'uuid']]);
        $properties->assertPublicAccess($property, $request->user());
        $memory->reset($request, $property, $input['conversation_id']);

        return response()->json(['success' => true])->header('Cache-Control', 'no-store, private');
    }
}
