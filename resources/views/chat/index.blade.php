@extends('layouts.app')
@section('title', 'Messages')
@push('styles')<link rel="stylesheet" href="{{ asset('css/chat-messages.css') }}">@endpush
@section('content')
<div class="chat-workspace chat-workspace--list">
    @include('chat.sidebar')
    <section class="chat-welcome">
        <div><span class="chat-avatar mx-auto mb-3" aria-hidden="true">S</span><h2 class="h4">Your rental conversations, together</h2><p class="text-secondary">Select a conversation to discuss your rental application.</p><p class="small text-secondary">Private messaging between the recorded tenant and landlord.</p></div>
    </section>
</div>
@endsection
