@extends('layouts.admin')

@section('title', 'Edit User Profile')

@section('content')
    <x-admin.page-header title="Edit User Profile"/>
    <section class="admin-card">
        <p role="status">{{ $message }}</p>
        <a class="btn btn-outline-secondary" href="{{ route('admin.users.show', $targetId) }}">Back to User Details</a>
    </section>
@endsection
