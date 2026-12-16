<div class="dropdown">
    <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" id="payment-reminder-bell" data-bs-toggle="dropdown" aria-expanded="false">
        <span aria-hidden="true">🔔</span> Notifications <span class="badge text-bg-primary">{{ $paymentReminderUnread }}<span class="visually-hidden"> unread</span></span>
    </button>
    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="payment-reminder-bell" style="width:min(22rem,90vw)">
        @forelse($recentPaymentReminders as $reminder)
            <li class="px-3 py-2 border-bottom {{ $reminder->read_at ? '' : 'bg-light' }}">
                <p class="small mb-1">{{ $reminder->data['message'] ?? 'Rental payment reminder' }}</p>@if(!empty($isLandlordWorkspace))<time class="small text-secondary d-block" datetime="{{ $reminder->created_at->toIso8601String() }}">{{ $reminder->created_at->diffForHumans() }}</time>@endif
                @if($reminder->type === \App\Notifications\RentalApplicationAlert::class)
                    @if(($reminder->data['event'] ?? null) === 'agreement_ready')
                    <span class="small text-secondary">Tenancy agreement · {{ $reminder->read_at ? 'Read' : 'Unread' }}</span>
                    <a class="btn btn-sm btn-link px-0 d-block" href="{{ route('agreements.show', $reminder->data['tenancy_id']) }}">Review Tenancy Agreement</a>
                    @else
                    <span class="small text-secondary">Rental application · {{ $reminder->read_at ? 'Read' : 'Unread' }}</span>
                    <a class="btn btn-sm btn-link px-0 d-block" href="{{ route(auth()->user()->role === 'landlord' ? 'landlord.applications.show' : 'tenant.applications.show', $reminder->data['application_id']) }}">View rental application</a>
                    @endif
                @elseif($reminder->type === \App\Notifications\TenancyTerminationAlert::class)
                    <form method="POST" action="{{ route(auth()->user()->role.'.terminations.notification', $reminder->id) }}">
                        @csrf
                        <button class="btn btn-sm btn-link px-0" type="submit">View tenancy update</button>
                    </form>
                @elseif($reminder->type === \App\Notifications\PropertyModerated::class)
                    <a class="btn btn-sm btn-link px-0" href="{{ route('landlord.properties.show', $reminder->data['property_id']) }}">View property</a>
                    <form method="POST" action="{{ route('landlord.profile.admin-update.read', $reminder->id) }}">
                        @csrf
                        @method('PATCH')
                        <button class="btn btn-sm btn-link px-0" type="submit">Mark as read</button>
                    </form>
                @elseif(in_array($reminder->type, [\App\Notifications\AdminProfileUpdated::class, \App\Notifications\AdminAccountStatusChanged::class], true))
                    <span class="small text-secondary">Account update · {{ $reminder->read_at ? 'Read' : 'Unread' }}</span>
                    <form method="POST" action="{{ route(auth()->user()->role.'.profile.admin-update.read', $reminder->id) }}">
                        @csrf
                        @method('PATCH')
                        <button class="btn btn-sm btn-link px-0" type="submit">Review profile</button>
                    </form>
                @else
                <span class="small text-secondary">Payment reminder · Due {{ $reminder->data['due_date'] ?? 'Not recorded' }} · {{ $reminder->read_at ? 'Read' : 'Unread' }}</span>
                <form method="POST" action="{{ route('tenant.payment-notifications.read', $reminder->id) }}">@csrf @method('PATCH')
                    <button class="btn btn-sm btn-link px-0" name="open" value="1" type="submit">View rental bill</button>
                </form>
                @endif
            </li>
        @empty<li class="px-3 py-2 text-secondary">No notifications.</li>@endforelse
        <li><a class="dropdown-item" href="{{ route(auth()->user()->role === 'landlord' ? 'landlord.applications.index' : 'tenant.applications.index') }}">View rental applications</a></li>
        @if(auth()->user()->role === 'tenant')<li><a class="dropdown-item" href="{{ route('tenant.payment-notifications.index') }}">View all payment reminders</a></li>@endif
    </ul>
</div>

