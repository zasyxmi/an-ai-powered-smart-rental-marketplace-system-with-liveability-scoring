<a class="{{ $linkClass ?? 'btn btn-sm btn-outline-secondary' }} {{ request()->routeIs(auth()->user()->role.'.conversations.*') ? 'is-active' : '' }}"
    href="{{ route(auth()->user()->role.'.conversations.index') }}" @if(request()->routeIs(auth()->user()->role.'.conversations.*')) aria-current="page" @endif>
    Messages <span class="badge text-bg-danger" data-chat-total-unread data-user-id="{{ auth()->id() }}"
        data-unread-url="{{ route(auth()->user()->role.'.conversations.unread', [], false) }}"
        @if($chatUnreadTotal === 0) hidden @endif aria-label="Unread messages">{{ $chatUnreadTotal }}</span>
</a>
