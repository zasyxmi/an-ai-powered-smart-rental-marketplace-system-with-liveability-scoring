<div class="mb-3">
    @if($chatEntry['thread'])
        <a class="btn btn-outline-primary" href="{{ route(auth()->user()->role.'.conversations.show', $chatEntry['thread']) }}">{{ $chatEntry['thread']->closed_at ? 'View Conversation' : (auth()->user()->role === 'tenant' ? 'Chat Landlord' : 'Chat Tenant') }}</a>
    @elseif($chatEntry['can_initialize'])
        <form method="POST" action="{{ route(auth()->user()->role.'.conversations.store', $application) }}">
            @csrf
            <button type="submit" class="btn btn-outline-primary">{{ auth()->user()->role === 'tenant' ? 'Chat Landlord' : 'Chat Tenant' }}</button>
        </form>
    @else
        <p class="small text-secondary">Conversation unavailable. Older applications may require participant verification.</p>
    @endif
</div>
