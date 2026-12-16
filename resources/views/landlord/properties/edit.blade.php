@extends('layouts.app')
@section('title', 'Edit Property')
@section('content')
@include('landlord.properties._navigation')
<p class="eyebrow">Landlord workspace</p><h1 class="h2 mb-2">Edit Property</h1><p class="text-secondary mb-4">Update listing details and house rules. Your current visibility stays unchanged.</p>
<form class="property-panel mb-4" method="POST" action="{{ route('landlord.properties.update', $property) }}" enctype="multipart/form-data">
    @csrf @method('PUT')
    @include('landlord.properties._form')
    <div class="d-flex flex-wrap gap-2 mt-4 landlord-form-actions"><button type="submit" class="btn btn-primary">Save Changes</button><a class="btn btn-outline-secondary" href="{{ route('landlord.properties.show', $property) }}">Cancel</a></div>
</form>
@include('landlord.properties._images', ['manage' => true])
@endsection
@section('scripts')
<script>
document.querySelectorAll('[data-move-image]').forEach(button => button.addEventListener('click', () => {
    const row = button.closest('[data-image-row]');
    const sibling = button.dataset.moveImage === 'up' ? row.previousElementSibling : row.nextElementSibling;
    if (!sibling) return;
    if (button.dataset.moveImage === 'up') row.parentNode.insertBefore(row, sibling);
    else row.parentNode.insertBefore(sibling, row);
}));
</script>
@endsection

