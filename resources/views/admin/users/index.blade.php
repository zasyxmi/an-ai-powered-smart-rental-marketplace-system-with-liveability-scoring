@extends('layouts.admin')

@section('title', 'User Management')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/admin-users.css') }}">
@endpush

@push('scripts')
    <script src="{{ asset('js/admin-user-avatars.js') }}" defer></script>
@endpush

@section('content')
<div class="admin-users">
    <x-admin.page-header title="User Management" subtitle="Review and search marketplace accounts."/>

    <div class="row g-3 mb-4" aria-label="Marketplace account totals">
        @foreach (['Total Users' => $counts->total, 'Total Tenants' => $counts->tenants, 'Total Landlords' => $counts->landlords, 'Email Verified' => $counts->verified] as $label => $value)
            <div class="col-6 col-lg-3">
                <section class="admin-card admin-user-summary h-100">
                    <h2>{{ $label }}</h2>
                    <strong>{{ number_format($value) }}</strong>
                </section>
            </div>
        @endforeach
    </div>

    <section class="admin-card" aria-labelledby="marketplace-users">
        <h2 id="marketplace-users" class="h5 mb-3">Marketplace users</h2>
        <form method="GET" action="{{ route('admin.users.index') }}" class="row g-3 mb-4">
            <div class="col-12 col-xl-3">
                <label for="user-search" class="form-label">Search users</label>
                <input id="user-search" type="search" name="q" class="form-control" maxlength="100" placeholder="Name, email or phone" value="{{ $filters['q'] }}">
            </div>
            <div class="col-6 col-xl">
                <label for="user-status" class="form-label">Account status</label>
                <select id="user-status" name="status" class="form-select">
                    <option value="">All statuses</option>
                    <option value="active" @selected($filters['status'] === 'active')>Active</option>
                    <option value="suspended" @selected($filters['status'] === 'suspended')>Suspended</option>
                </select>
            </div>
            <div class="col-6 col-xl-2">
                <label for="user-role" class="form-label">Role</label>
                <select id="user-role" name="role" class="form-select">
                    <option value="">All roles</option>
                    @foreach ($roles as $role)
                        <option value="{{ $role }}" @selected($filters['role'] === $role)>{{ ucfirst($role) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-xl-2">
                <label for="user-verification" class="form-label">Email verification</label>
                <select id="user-verification" name="verification" class="form-select">
                    <option value="">All statuses</option>
                    <option value="verified" @selected($filters['verification'] === 'verified')>Verified</option>
                    <option value="unverified" @selected($filters['verification'] === 'unverified')>Unverified</option>
                </select>
            </div>
            <div class="col-6 col-xl-2">
                <label for="user-sort" class="form-label">Sort by</label>
                <select id="user-sort" name="sort" class="form-select">
                    @foreach ($sorts as $key => $label)
                        <option value="{{ $key }}" @selected($filters['sort'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-xl-2">
                <label for="user-page-size" class="form-label">Users per page</label>
                <select id="user-page-size" name="per_page" class="form-select">
                    @foreach ($pageSizes as $size)
                        <option value="{{ $size }}" @selected($filters['per_page'] === $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-12 d-flex flex-wrap gap-2">
                <button class="btn btn-primary" type="submit">Apply filters</button>
                <a class="btn btn-outline-secondary" href="{{ route('admin.users.index') }}">Reset filters</a>
            </div>
        </form>

        @if ($results->isEmpty())
            <p role="status" class="mb-0 rounded bg-light p-3">{{ (int) $counts->total === 0 ? 'No marketplace accounts yet.' : 'No users found.' }} <span class="text-secondary">0 results</span></p>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-labelledby="marketplace-users">
                <table class="table align-middle admin-user-table">
                    <thead><tr><th scope="col">User</th><th scope="col">Phone</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col">Email verification</th><th scope="col">Registered</th><th scope="col">Details</th></tr></thead>
                    <tbody>
                        @foreach ($results as $user)
                            <tr>
                                <th scope="row">
                                    <div class="d-flex align-items-center gap-3">
                                        <span class="profile-avatar admin-user-avatar" aria-hidden="true">
                                            {{ mb_strtoupper(mb_substr(trim($user['name']) ?: '?', 0, 1)) }}
                                            @if ($user['photo_url'])
                                                <img src="{{ $user['photo_url'] }}" alt="" width="40" height="40" loading="lazy" decoding="async" data-admin-user-avatar>
                                            @endif
                                        </span>
                                        <div class="admin-user-identity">
                                            <span class="d-block">{{ $user['name'] }}</span>
                                            <small class="fw-normal text-secondary">{{ $user['email'] }}</small>
                                        </div>
                                    </div>
                                </th>
                                <td>{{ $user['phone'] ?: '—' }}</td>
                                <td>{{ ucfirst($user['role']) }}</td>
                                <td><span class="badge {{ $user['status'] === 'suspended' ? 'text-bg-danger' : 'text-bg-light' }}">{{ match ($user['status']) { 'active' => 'Active', 'suspended' => 'Suspended', default => 'Unavailable' } }}</span></td>
                                <td><span class="badge {{ $user['verified'] ? 'text-bg-success' : 'text-bg-light' }}">{{ $user['verified'] ? 'Verified' : 'Unverified' }}</span></td>
                                <td>
                                    @if ($user['registered_at'])
                                        <time datetime="{{ $user['registered_at']->toIso8601String() }}">{{ $user['registered_at']->format('d M Y') }}</time>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td><a class="btn btn-outline-primary btn-sm" href="{{ $user['details_url'] }}" aria-label="View details for {{ $user['name'] }}">View details</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-3">
                <p class="mb-2 text-secondary {{ $results->hasPages() ? 'd-sm-none' : '' }}">Showing {{ $results->firstItem() }}–{{ $results->lastItem() }} of {{ number_format($results->total()) }} users</p>
                {{ $results->onEachSide(1)->links('pagination::bootstrap-5') }}
            </div>
        @endif
    </section>
</div>
@endsection
