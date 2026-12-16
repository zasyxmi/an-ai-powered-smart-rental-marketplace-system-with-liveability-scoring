@extends('layouts.admin')
@section('title', $action === 'suspend' ? 'Suspend Account' : 'Reactivate Account')
@section('content')
@php($label = $action === 'suspend' ? 'Suspend Account' : 'Reactivate Account')
<a href="{{ route('admin.users.show', $target) }}" class="btn btn-outline-secondary mb-3">Back to User</a>
<x-admin.page-header :title="$label"/>
<section class="admin-card p-3 p-md-4">
    <h2 class="h5 text-break">{{ $target->name }}</h2>
    <p class="text-secondary text-break">{{ $target->email }} · {{ ucfirst($target->role) }} · {{ ucfirst($target->account_status) }}</p>
    @if ($action === 'suspend')
        <p>Suspension ends current sessions and blocks sign-in. A suspended landlord’s listings are hidden from public discovery. Existing rental agreements and payments remain in effect.</p>
    @else
        <p>The user can sign in again. Previously public listings follow their stored listing status, and the user starts a new session.</p>
    @endif
    <form method="POST" action="{{ route('admin.users.status.update', ['user' => $target, 'action' => $action]) }}">
        @csrf
        @method('PATCH')
        <input type="hidden" name="version" value="{{ $version }}">
        @error('version')<p class="text-danger" role="alert">{{ $message }}</p>@enderror
        <div class="mb-3">
            <label class="form-label" for="reason">Administrative reason</label>
            <textarea id="reason" name="reason" rows="3" minlength="10" maxlength="500" required class="form-control @error('reason') is-invalid @enderror" aria-describedby="reason-help">{{ old('reason') }}</textarea>
            <div id="reason-help" class="form-text">Use the reason for this decision. Leave out passwords and sensitive evidence.</div>
            @error('reason')<p class="invalid-feedback">{{ $message }}</p>@enderror
        </div>
        <div class="mb-3">
            <label class="form-label" for="current-password">Your administrator password</label>
            <input class="form-control @error('current_password') is-invalid @enderror" id="current-password" name="current_password" type="password" autocomplete="current-password" required>
            @error('current_password')<p class="invalid-feedback">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="btn {{ $action === 'suspend' ? 'btn-danger' : 'btn-primary' }}">{{ $label }}</button>
        <a class="btn btn-outline-secondary" href="{{ route('admin.users.show', $target) }}">Cancel</a>
    </form>
</section>
@endsection
