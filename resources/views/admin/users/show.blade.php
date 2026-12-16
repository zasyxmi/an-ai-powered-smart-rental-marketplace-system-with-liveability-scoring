@extends('layouts.admin')

@section('title', 'User Details')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/admin-users.css') }}">
@endpush

@push('scripts')
    <script src="{{ asset('js/admin-user-avatars.js') }}" defer></script>
@endpush

@section('content')
<div class="admin-users">
    <a class="btn btn-outline-secondary mb-3" href="{{ route('admin.users.index', $back) }}">Back to Users</a>
    <header class="admin-card admin-user-profile d-flex flex-wrap gap-3 align-items-center mb-4">
        <span class="profile-avatar admin-user-avatar" aria-hidden="true">
            {{ mb_strtoupper(mb_substr(trim($profile['name']) ?: '?', 0, 1)) }}
            @if ($profile['photo_url'])
                <img src="{{ $profile['photo_url'] }}" alt="" width="40" height="40" data-admin-user-avatar>
            @endif
        </span>
        <div class="admin-user-identity">
            <h1 class="h2 mb-1">{{ $profile['name'] }}</h1>
            <p class="text-secondary mb-0">{{ ucfirst($profile['role']) }} · {{ $profile['status'] }} account · {{ $profile['verified'] ? 'Email verified' : 'Email unverified' }}</p>
            @if ($profile['registered'])<small class="text-secondary">Registered {{ $profile['registered'] }}</small>@endif
        </div>
        @if ($canEditProfile)
            <a class="btn btn-outline-primary ms-sm-auto" href="{{ route('admin.users.edit', $targetId) }}">Edit Profile</a>
        @endif
        @if ($canRecoverPassword)
            <a class="btn btn-outline-secondary" href="{{ route('admin.users.password-recovery.create', $targetId) }}">Request Password Reset</a>
        @endif
        @if ($statusAction)
            <a class="btn {{ $statusAction === 'suspend' ? 'btn-outline-danger' : 'btn-primary' }}" href="{{ route('admin.users.status.edit', ['user' => $targetId, 'action' => $statusAction]) }}">{{ $statusAction === 'suspend' ? 'Suspend Account' : 'Reactivate Account' }}</a>
        @endif
    </header>

    <nav aria-label="User record sections" class="mb-4">
        <ul class="nav nav-pills admin-user-sections">
            @foreach ($sections as $key => $title)
                <li class="nav-item">
                    <a class="nav-link {{ $section === $key ? 'active' : '' }}"
                        @if ($section === $key) aria-current="page" @endif
                        href="{{ route('admin.users.show', ['user' => $targetId, 'section' => $key, 'back' => $back]) }}">{{ $title }}</a>
                </li>
            @endforeach
        </ul>
    </nav>

    @if ($section === 'overview')
        <div class="row g-3 mb-4" aria-label="Marketplace account summary">
            @foreach ($summary as $label => $value)
                <div class="col-6 col-xl-3">
                    <section class="admin-card admin-user-summary h-100">
                        <h2>{{ $label }}</h2>
                        <strong>{{ $value }}</strong>
                    </section>
                </div>
            @endforeach
        </div>
        <section class="admin-card" aria-labelledby="account-information">
            <h2 id="account-information" class="h5">Personal information</h2>
            <dl class="row mb-0 admin-user-information">
                @foreach (['Full name' => $profile['name'], 'Email' => $profile['email'], 'Phone' => $profile['phone'],
                    'Marketplace role' => ucfirst($profile['role']), 'Email verification' => $profile['verified'] ? 'Verified' : 'Unverified',
                    'Registered (Malaysia)' => $profile['registered'], 'Account status' => $profile['status']] as $label => $value)
                    <dt class="col-sm-4">{{ $label }}</dt><dd class="col-sm-8">{{ $value ?: '—' }}</dd>
                @endforeach
            </dl>
        </section>
    @elseif ($section === 'activities')
        @include('admin.partials.recent-activities', ['activities' => $activities, 'activitySubtitle' => 'Latest events for this account'])
    @else
        <section class="admin-card" aria-labelledby="related-records">
            <h2 id="related-records" class="h5">{{ $sections[$section] }}</h2>
            @if ($section === 'payments')
                <p class="text-secondary small">Sandbox figures are for demonstration. @if ($profile['role'] === 'landlord') Expected allocations are estimates based on recorded credits. @endif</p>
            @endif
            @if ($records->isEmpty())
                <p class="rounded bg-light p-3 mb-0">{{ $empty }}</p>
            @else
                <div class="table-responsive" role="region" aria-labelledby="related-records" tabindex="0">
                    <table class="table align-middle admin-user-related">
                        <thead><tr>@foreach ($headers as $heading)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach ($records as $record)
                                <tr>
                                    @foreach ($record['cells'] as $cell)
                                        @if ($loop->first)
                                            <th scope="row">
                                                @if (!empty($record['image']))
                                                    <img src="{{ $record['image'] }}" alt="" class="admin-user-property-thumbnail" width="56" height="40" loading="lazy">
                                                @endif
                                                @if(!empty($record['url']))<a href="{{ $record['url'] }}">{{ $cell }}</a>@else{{ $cell }}@endif
                                            </th>
                                        @else
                                            <td>{{ $cell }}</td>
                                        @endif
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $records->onEachSide(1)->links('pagination::bootstrap-5') }}
            @endif
        </section>
    @endif
</div>
@endsection
