<aside class="chat-sidebar" aria-label="Conversations">
    <header class="p-3 border-bottom">
        <h1 class="h4 mb-1">Messages <span class="small text-secondary" data-chat-total-copy>{{ app(\App\Services\ChatReadService::class)->total(auth()->user()) }} unread</span></h1>
        <p class="small text-secondary mb-3">Your rental conversations</p>
        <form method="GET" action="{{ url()->current() }}" class="d-grid gap-2">
            <label class="visually-hidden" for="chat-search">Search participant, property or application reference</label>
            <input id="chat-search" class="form-control" name="q" value="{{ request('q') }}" placeholder="Search conversations" maxlength="100">
            <div class="d-flex gap-2">
                <label class="visually-hidden" for="chat-filter">Filter conversations</label>
                <select class="form-select" id="chat-filter" name="filter">
                    @foreach(['all' => 'All conversations', 'unread' => 'Unread', 'closed' => 'Closed'] as $value => $label)
                        <option value="{{ $value }}" @selected(request('filter', 'all') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <button class="btn btn-primary" type="submit">Search</button>
            </div>
            @if(request()->filled('q') || request('filter', 'all') !== 'all')<a class="small" href="{{ url()->current() }}">Reset filters</a>@endif
        </form>
    </header>
    <div class="chat-sidebar-list">
        @forelse($threads as $conversation)
            @php($person = auth()->user()->role === 'tenant' ? $conversation->landlord : $conversation->tenant)
            <a class="chat-conversation {{ isset($thread) && $thread->id === $conversation->id ? 'is-selected' : '' }}" href="{{ route(auth()->user()->role.'.conversations.show', ['thread' => $conversation->id, 'q' => request('q'), 'filter' => request('filter')]) }}" @if(isset($thread) && $thread->id === $conversation->id) aria-current="page" @endif>
                <span class="visually-hidden">View Conversation</span><x-avatar :user="$person"/>
                <span class="chat-conversation-copy">
                    <strong class="d-block text-truncate">{{ $person?->name ?? 'Participant unavailable' }}</strong>
                    <span class="d-block small text-truncate">{{ $conversation->property?->title ?? 'Property unavailable' }}</span>
                    <span class="d-block small text-secondary text-truncate" data-chat-preview="{{ $conversation->id }}">@if($conversation->latestMessage && in_array($conversation->latestMessage->sender_id, [$conversation->tenant_id, $conversation->landlord_id], true)){{ $conversation->latestMessage->sender_id === auth()->id() ? 'You: ' : '' }}{{ $conversation->latestMessage->message }}@else No messages yet @endif</span>
                    <span class="small text-secondary">#{{ $conversation->rental_application_id }} · <span data-chat-sidebar-time="{{ $conversation->id }}">{{ ($conversation->last_message_at ?? $conversation->opened_at ?? $conversation->created_at)?->format('d M, H:i') }}</span>@if($conversation->closed_at || $conversation->status === 'closed') · Closed @endif</span>
                </span>
                <span class="badge text-bg-danger align-self-start" data-chat-thread-unread="{{ $conversation->id }}" @if((int)$conversation->unread_count === 0) hidden @endif aria-label="Unread messages">{{ $conversation->unread_count }}</span>
            </a>
        @empty
            <div class="p-4 text-secondary">@if(request()->filled('q') || request('filter', 'all') !== 'all')No matching conversations. Try another search or reset filters.@else No application conversations yet. Messaging becomes available after a rental application is successfully submitted.@endif</div>
        @endforelse
    </div>
    <div class="chat-sidebar-pagination p-2">{{ $threads->links() }}</div>
</aside>



