@extends('layouts.app')
@section('title', 'Add New Property')
@section('content')
@include('landlord.properties._navigation')
<p class="eyebrow">Landlord workspace</p><h1 class="h2 mb-2">Add New Property</h1><p class="text-secondary mb-4">Tell tenants about your rental. Valid listings publish immediately.</p>
<form class="property-panel" method="POST" action="{{ route('landlord.properties.store') }}" enctype="multipart/form-data">
    @csrf
    @include('landlord.properties._form')
    <div class="d-flex flex-wrap gap-2 mt-4 landlord-form-actions"><button type="submit" class="btn btn-primary">Publish Property</button><a class="btn btn-outline-secondary" href="{{ route('landlord.properties.index') }}">Cancel</a></div>
</form>
@endsection

