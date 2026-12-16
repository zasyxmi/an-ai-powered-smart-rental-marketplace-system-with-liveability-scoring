<section class="property-panel mb-4" aria-labelledby="image-heading">
    <h2 class="h5 mb-3" id="image-heading">{{ $manage ? 'Manage property images' : 'Property images' }}</h2>
    <div class="row g-3">
        @forelse ($property->images as $image)
            <div class="col-sm-6 col-lg-4"><div class="border rounded-3 p-2 h-100">
                <img class="property-cover rounded-2 w-100" src="{{ $image->displayUrl() }}" alt="{{ $image->caption ?? 'Property image '.($loop->index + 1) }}" loading="lazy">
                <p class="small-muted mt-2 mb-2">Image {{ $loop->index + 1 }} @if ($image->is_cover)<span class="badge account-badge">Cover image</span>@endif</p>
                @if ($manage)<div class="d-flex flex-wrap gap-2">
                    @unless ($image->is_cover)<form method="POST" action="{{ route('landlord.properties.images.cover', [$property, $image->id]) }}">@csrf @method('PATCH')<button type="submit" class="btn btn-sm btn-outline-secondary">Set as cover</button></form>@endunless
                    <form method="POST" action="{{ route('landlord.properties.images.destroy', [$property, $image->id]) }}">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Remove image</button></form>
                </div>@endif
            </div></div>
        @empty
            <div class="col-12"><img class="property-cover rounded-3" src="{{ asset('images/development/room.svg') }}" alt="Rental illustration placeholder"><p class="small-muted mt-2">No photos uploaded yet. A placeholder is shown.</p></div>
        @endforelse
    </div>
    @if ($manage && $property->images->count() > 1)
        <form class="mt-4" method="POST" action="{{ route('landlord.properties.images.order', $property) }}">
            @csrf @method('PATCH')
            <h3 class="h6">Image order</h3><p class="small-muted">Move images up or down, then save the order.</p>
            <ol class="list-group mb-3">
                @foreach ($property->images as $image)
                    <li class="list-group-item d-flex flex-wrap justify-content-between gap-2" data-image-row><span>Image {{ $loop->index + 1 }}{{ $image->is_cover ? ' · Cover' : '' }}</span><input type="hidden" name="image_ids[]" value="{{ $image->id }}"><div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-secondary" data-move-image="up" aria-label="Move image {{ $loop->index + 1 }} up">↑ Up</button><button type="button" class="btn btn-sm btn-outline-secondary" data-move-image="down" aria-label="Move image {{ $loop->index + 1 }} down">↓ Down</button></div></li>
                @endforeach
            </ol><button type="submit" class="btn btn-outline-secondary">Save image order</button>
        </form>
    @endif
</section>
