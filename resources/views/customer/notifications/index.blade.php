@extends('layouts.app')
@section('title', 'Payment Reminders')
@section('content')
<h1 class="h3">Payment reminders</h1><p class="text-secondary">Reminders reflect the bill at their creation time. Open the rental bill for its current verified payment status.</p>
<div class="list-group mb-3">
@forelse($notifications as $notification)
<article class="list-group-item {{ $notification->read_at ? '' : 'list-group-item-light' }}">
    <div class="d-flex flex-wrap justify-content-between gap-2"><strong>{{ $notification->data['message'] ?? 'Rental payment reminder' }}</strong><span class="badge text-bg-secondary">{{ $notification->read_at ? 'Read' : 'Unread' }}</span></div>
    <p class="small text-secondary my-2">Due {{ $notification->data['due_date'] ?? 'Not recorded' }} · {{ $notification->data['amount'] ?? '' }} · {{ $notification->created_at->timezone('Asia/Kuala_Lumpur')->format('d M Y H:i') }}</p>
    <form method="POST" action="{{ route('tenant.payment-notifications.read', $notification->id) }}" class="d-flex gap-2">@csrf @method('PATCH')
        <button type="submit" name="open" value="1" class="btn btn-sm btn-outline-primary">View Rental Bill</button>
        @unless($notification->read_at)<button type="submit" class="btn btn-sm btn-outline-secondary">Mark as read</button>@endunless
    </form>
</article>
@empty<div class="alert alert-info">You have no payment reminders.</div>@endforelse
</div>{{ $notifications->links() }}
@endsection
