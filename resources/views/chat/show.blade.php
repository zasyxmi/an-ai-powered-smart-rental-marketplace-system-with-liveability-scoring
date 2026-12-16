@extends('layouts.app')
@section('title', 'Application Conversation')
@push('styles')<link rel="stylesheet" href="{{ asset('css/chat-messages.css') }}">@endpush
@section('content')
<div class="chat-workspace chat-workspace--active">@include('chat.sidebar')<div class="chat-active"><a class="chat-mobile-back btn btn-outline-secondary" href="{{ route(auth()->user()->role.'.conversations.index') }}">Back to Conversations</a>
<section class="chat-thread" data-chat-root data-thread-id="{{ $thread->id }}" data-user-id="{{ auth()->id() }}"
    data-tenant-id="{{ $thread->tenant_id }}" data-landlord-id="{{ $thread->landlord_id }}"
    data-other-name="{{ auth()->id() === $thread->tenant_id ? $thread->landlord?->name : $thread->tenant?->name }}"
    data-can-send="{{ auth()->user()->can('sendMessage', $thread) ? '1' : '0' }}" data-sync-after-id="{{ $syncAfterId }}"
    data-history-url="{{ route(auth()->user()->role.'.conversations.show', $thread, false) }}"
    data-read-url="{{ route(auth()->user()->role.'.conversations.reads.store', $thread, false) }}"
    data-timezone="{{ config('app.timezone', 'UTC') }}" data-activity-time="{{ $thread->last_message_at?->getTimestamp() * 1000 }}"
    @if(request()->filled('cursor')) data-older-page="1" @endif>
    <header class="chat-conversation-header">
        <x-avatar :user="auth()->user()->role === 'tenant' ? $thread->landlord : $thread->tenant"/>
        <div class="flex-grow-1" style="min-width:0">
            <h2 class="h5 mb-1 text-break">{{ auth()->user()->role === 'tenant' ? $thread->landlord?->name : $thread->tenant?->name }}</h2>
            <p class="small mb-1 text-break">{{ $thread->property?->title ?? 'Property unavailable' }}</p>
            <p class="small text-secondary mb-0">Application #{{ $thread->rental_application_id }} · {{ ucfirst($thread->rentalApplication?->status ?? 'unavailable') }} · <span data-conversation-status>{{ $thread->closed_at ? 'Closed — read only' : ($thread->status === 'active' ? 'Open' : 'Unavailable') }}</span></p>
        </div>
        <a class="btn btn-sm btn-outline-secondary" href="{{ route(auth()->user()->role.'.applications.show', $thread->rental_application_id) }}">View Application</a>
        <details class="chat-options">
            <summary aria-label="Chat options">Options</summary>
            <div class="chat-options-panel">
                <p class="small text-secondary" data-chat-connection role="status">Live updates unavailable</p>
                <button type="button" class="btn btn-sm btn-outline-secondary w-100 mb-2" data-chat-sync>Sync messages</button>
                <a class="small d-block" href="{{ route(auth()->user()->role.'.conversations.show', $thread) }}">Refresh latest messages</a>
            </div>
        </details>
    </header>
    <span class="visually-hidden" data-chat-activity>{{ $thread->latestMessage?->created_at?->format('d M Y H:i') }}</span>
    <p class="text-danger small px-3 mb-0" data-chat-sync-error role="alert"></p>
    <div class="chat-scroll" data-chat-scroll>    @if($errors->any())
        <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if(request()->filled('cursor'))<p class="small text-secondary">Viewing older messages. Refresh to return to the latest conversation.</p>@endif

    <nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Message history">
        @if($messages->nextPageUrl())<a class="btn btn-sm btn-outline-primary" href="{{ $messages->nextPageUrl() }}">Older messages</a>@endif
        @if($messages->previousPageUrl())<a class="btn btn-sm btn-outline-primary" href="{{ $messages->previousPageUrl() }}">Newer messages</a>@endif
    </nav>
    <ol class="chat-history list-unstyled" aria-label="Conversation messages" data-chat-history>
        @forelse($messages->getCollection()->reverse() as $message)
            @php($outgoing = $message->sender_id === auth()->id())
            <li class="d-flex mb-3 {{ $outgoing ? 'justify-content-end' : 'justify-content-start' }}" id="message-{{ $message->id }}"
                data-message-id="{{ $message->id }}" data-sender-id="{{ $message->sender_id }}" data-created-at="{{ $message->created_at->toIso8601String() }}" data-read-at="{{ $message->read_at?->toIso8601String() }}">
                <article class="chat-bubble {{ $outgoing ? 'chat-bubble--outgoing' : 'chat-bubble--incoming' }}">
                    <p class="small fw-semibold mb-1">{{ $outgoing ? 'You' : ($message->sender?->name ?? 'Participant unavailable') }}</p>
                    <div class="chat-message-text">{{ $message->message }}</div>
                    <time class="small d-block mt-2" datetime="{{ $message->created_at->toIso8601String() }}">{{ $message->created_at->format('d M Y, H:i') }}</time>
                    @if($outgoing)<span class="small d-block {{ $message->read_at ? 'text-info' : '' }}" data-read-indicator data-read-at="{{ $message->read_at?->toIso8601String() }}" aria-label="{{ $message->read_at ? 'Read' : 'Sent' }}">{{ $message->read_at ? '✓✓ Read' : '✓ Sent' }}</span>@endif
                </article>
            </li>
        @empty
            <li class="text-secondary py-3" data-chat-empty>No messages yet. Start a conversation about this application.</li>
        @endforelse
    </ol>
    </div><button type="button" class="btn btn-sm btn-outline-primary chat-jump" data-chat-jump hidden>New messages — jump to latest</button><div class="chat-composer"><p class="text-danger small" data-chat-error id="chat-submit-error" role="alert"></p>
    @can('sendMessage', $thread)
        <form method="POST" action="{{ route(auth()->user()->role.'.conversations.messages.store', $thread, false) }}" class="border-top pt-3" data-chat-message-form>
            @csrf
            <label for="chat-message" class="form-label fw-semibold">Your message</label>
            <textarea class="form-control @error('message') is-invalid @enderror" id="chat-message" name="message" rows="2" required data-max-length="{{ \App\Services\ChatMessageService::maximumLength() }}" aria-describedby="chat-message-help chat-submit-error">{{ is_string(old('message')) ? old('message') : '' }}</textarea>
            <p id="chat-message-help" class="small text-secondary mt-2">Up to {{ \App\Services\ChatMessageService::maximumLength() }} characters. Desktop: Enter sends; Shift+Enter adds a new line. Text messages only.</p>
            <button type="submit" class="btn btn-primary" data-chat-send>Send message</button>
        </form>
    @else
        <p class="alert alert-secondary mb-0">This conversation is closed or unavailable for new messages. Its existing message history remains available.</p>
    @endcan
</div></section></div></div>
@endsection
@push('scripts')
<script type="module" src="{{ asset('js/chat-messages.js') }}?v={{ filemtime(public_path('js/chat-messages.js')) }}"></script>
@if(app(\Illuminate\Foundation\Vite::class)->isRunningHot() || is_file(public_path('build/manifest.json')))
    @vite('resources/js/app.js')
@endif
@endpush



