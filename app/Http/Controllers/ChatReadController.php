<?php

namespace App\Http\Controllers;

use App\Services\ChatReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatReadController extends Controller
{
    private function ids(Request $request, string $key, int $limit): array
    {
        $data = $request->validate([$key => ['required', 'array', 'min:1', 'max:'.$limit],
            $key.'.*' => ['required', 'integer', 'min:1', 'max:9007199254740991', 'distinct']]);

        return array_map('intval', $data[$key]);
    }

    public function store(Request $request, int $thread, ChatReadService $reads): JsonResponse
    {
        return response()->json(['messages' => $reads->mark($request->user(), $thread, $this->ids($request, 'message_ids', 100))]);
    }

    public function index(Request $request, int $thread, ChatReadService $reads): JsonResponse
    {
        return response()->json(['messages' => $reads->states($request->user(), $thread, $this->ids($request, 'message_ids', 100))]);
    }

    public function unread(Request $request, ChatReadService $reads): JsonResponse
    {
        $data = $request->validate(['thread_ids' => ['sometimes', 'array', 'max:50'],
            'thread_ids.*' => ['integer', 'min:1', 'max:9007199254740991', 'distinct']]);

        return response()->json($reads->summary($request->user(), array_map('intval', $data['thread_ids'] ?? [])));
    }
}
