<?php

namespace App\Http\Controllers;

use App\Services\ApplicationConversationService;
use App\Services\ChatMessageService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ApplicationConversationController extends Controller
{
    public function __construct(private ApplicationConversationService $conversations) {}

    public function index(Request $request): View
    {
        $threads = $this->sidebar($request);

        return view('chat.index', compact('threads'));
    }

    public function show(Request $request, int $thread, ChatMessageService $chatMessages): View|JsonResponse
    {
        $filters = $request->validate(['cursor' => ['nullable', 'string', 'max:1024'],
            'after_id' => [$request->expectsJson() ? 'required' : 'prohibited', 'integer', 'min:0', 'max:9007199254740991'],
            'until_id' => ['nullable', 'integer', 'gte:after_id', 'max:9007199254740991']]);
        $thread = $this->conversations->forParticipant($request->user())->findOrFail($thread);
        Gate::authorize('view', $thread);
        if ($request->expectsJson()) {
            return response()->json($chatMessages->synchronize($request->user(), $thread, (int) $filters['after_id'], isset($filters['until_id']) ? (int) $filters['until_id'] : null));
        }
        $syncAfterId = (int) $thread->messages()->max('id');
        $messages = $chatMessages->history($request->user(), $thread, $filters['cursor'] ?? null);
        $threads = $this->sidebar($request);

        return view('chat.show', compact('thread', 'messages', 'syncAfterId', 'threads'));
    }

    private function sidebar(Request $request): LengthAwarePaginator
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'filter' => ['nullable', 'in:all,unread,closed'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $query = $this->conversations->forParticipant($request->user());
        if (($filters['q'] ?? '') !== '') {
            $term = '%'.$filters['q'].'%';
            $other = $request->user()->role === 'tenant' ? 'landlord' : 'tenant';
            $query->where(function (Builder $query) use ($term, $other, $filters): void {
                $query->whereHas($other, fn (Builder $person): Builder => $person->where('name', 'like', $term))
                    ->orWhereHas('property', fn (Builder $property): Builder => $property->where('title', 'like', $term));
                if (ctype_digit(ltrim($filters['q'], '#'))) {
                    $query->orWhere('rental_application_id', ltrim($filters['q'], '#'));
                }
            });
        }
        if (($filters['filter'] ?? '') === 'closed') {
            $query->where(fn (Builder $query): Builder => $query->whereNotNull('closed_at')->orWhere('status', 'closed'));
        }
        if (($filters['filter'] ?? '') === 'unread') {
            $other = $request->user()->role === 'tenant' ? 'landlord_id' : 'tenant_id';
            $query->whereHas('messages', fn (Builder $messages): Builder => $messages->whereNull('read_at')->whereColumn('sender_id', 'chat_threads.'.$other));
        }

        return $query->orderByRaw('COALESCE(last_message_at, opened_at, created_at) DESC')->orderByDesc('id')->paginate(15)->withQueryString();
    }

    public function store(Request $request, int $application): RedirectResponse
    {
        $thread = $this->conversations->initialize($request->user(), $application);

        return redirect()->route($request->user()->role.'.conversations.show', $thread);
    }
}
