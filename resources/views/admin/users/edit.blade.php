@extends('layouts.admin')

@section('title', 'Edit User Profile')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/admin-users.css') }}">
@endpush

@push('scripts')
    <script src="{{ asset('js/admin-user-avatars.js') }}" defer></script>
@endpush

@section('content')
<div class="admin-users">
    @php($oldText = static fn (string $field, ?string $fallback = null): string => is_string(old($field, $fallback)) ? old($field, $fallback) : '')
    <a class="btn btn-outline-secondary mb-3" href="{{ route('admin.users.show', $targetId) }}">Back to User Details</a>
    <x-admin.page-header title="Edit User Profile" subtitle="Administrator profile changes are audited."/>

    <section class="admin-card mx-auto" style="max-width: 48rem" aria-labelledby="edit-account">
        <div class="d-flex align-items-center gap-3 mb-4">
            <span class="profile-avatar admin-user-avatar" aria-hidden="true">
                {{ mb_strtoupper(mb_substr(trim($profile['name']) ?: '?', 0, 1)) }}
                @if ($photoUrl)
                    <img src="{{ $photoUrl }}" alt="" width="40" height="40" data-admin-user-avatar>
                @endif
            </span>
            <div class="admin-user-identity text-break">
                <h2 id="edit-account" class="h5 mb-1">{{ $profile['name'] }}</h2>
                <p class="text-secondary mb-0">{{ ucfirst($profile['role']) }} · {{ $profile['email'] }}</p>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.users.update', $targetId) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="revision" value="{{ $oldText('revision', $revision) }}">

            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label for="name" class="form-label">Full name</label>
                    <input id="name" name="name" type="text" required maxlength="255" value="{{ $oldText('name', $profile['name']) }}"
                        class="form-control @error('name') is-invalid @enderror" @error('name') aria-invalid="true" aria-describedby="name-error" @enderror>
                    @error('name')<div class="invalid-feedback" id="name-error">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label for="phone" class="form-label">Phone number (optional)</label>
                    <input id="phone" name="phone" type="tel" maxlength="32" value="{{ $oldText('phone', $profile['phone']) }}"
                        class="form-control @error('phone') is-invalid @enderror" @error('phone') aria-invalid="true" aria-describedby="phone-error" @enderror>
                    @error('phone')<div class="invalid-feedback" id="phone-error">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="mb-3">
                <label for="reason" class="form-label">Reason for the change</label>
                <textarea id="reason" name="reason" class="form-control @error('reason') is-invalid @enderror"
                    required minlength="10" maxlength="500" rows="3" aria-describedby="reason-help @error('reason') reason-error @enderror"
                    @error('reason') aria-invalid="true" @enderror>{{ $oldText('reason') }}</textarea>
                <div class="form-text" id="reason-help">Briefly describe the verified support request. Leave out credentials and identity documents.</div>
                @error('reason')<div class="invalid-feedback" id="reason-error">{{ $message }}</div>@enderror
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input @error('acknowledged') is-invalid @enderror" type="checkbox" id="acknowledged" name="acknowledged" value="1"
                    @checked(old('acknowledged') === '1') required @error('acknowledged') aria-invalid="true" aria-describedby="acknowledged-error" @enderror>
                <label class="form-check-label" for="acknowledged">I verified the requested change through the support process.</label>
                @error('acknowledged')<div class="invalid-feedback" id="acknowledged-error">{{ $message }}</div>@enderror
            </div>
            <div class="mb-4">
                <label for="current-password" class="form-label">Your administrator password</label>
                <input id="current-password" name="current_password" type="password" class="form-control @error('current_password') is-invalid @enderror"
                    required maxlength="72" autocomplete="current-password" @error('current_password') aria-invalid="true" aria-describedby="password-error" @enderror>
                @error('current_password')<div class="invalid-feedback" id="password-error">{{ $message }}</div>@enderror
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-primary" type="submit">Save changes</button>
                <a class="btn btn-outline-secondary" href="{{ route('admin.users.show', $targetId) }}">Cancel</a>
            </div>
        </form>
    </section>
</div>
@endsection
