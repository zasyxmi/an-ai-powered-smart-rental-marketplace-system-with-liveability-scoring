<section data-property-location data-editable="{{ $editable ? 'true' : 'false' }}"
    data-browser-key="{{ config('google-maps.browser_key', '') }}" data-map-id="{{ config('google-maps.map_id') ?: 'DEMO_MAP_ID' }}"
    @unless($editable) data-latitude="{{ $property->latitude }}" data-longitude="{{ $property->longitude }}" @endunless
    aria-label="{{ $editable ? 'Choose property location' : 'Saved property location' }}">
    <h2 class="h5">{{ $editable ? 'Choose property location' : 'Property location' }}</h2>
    @if ($editable)
        <p class="small-muted">Search and choose a result, click the map, or drag the marker. Each new selection replaces the address; you can correct it manually afterwards.</p>
        <div class="d-flex flex-wrap gap-2 mb-3">
            <label class="visually-hidden" for="location-search">Search address in Malaysia</label>
            <input id="location-search" class="form-control flex-grow-1 w-auto" data-location-search maxlength="255" placeholder="Search an address in Malaysia" autocomplete="off" disabled>
            <button type="button" class="btn btn-outline-primary" data-location-search-button disabled>Find address</button>
        </div>
        <div class="list-group mb-3" data-location-results aria-label="Choose an address result"></div>
    @else
        <p class="small-muted">Saved landlord-provided location. The marker cannot be moved here; location accuracy has not been independently verified.</p>
        @if (is_numeric($property->latitude) && is_numeric($property->longitude)
            && abs($property->latitude) <= 90 && abs($property->longitude) <= 180)
            <a class="btn btn-primary mb-3"
                href="https://www.google.com/maps/dir/?api=1&amp;destination={{ $property->latitude }}%2C{{ $property->longitude }}&amp;dir_action=navigate"
                target="_blank" rel="noopener noreferrer">
                Get Directions <span class="visually-hidden">in Google Maps (opens in a new tab)</span>
            </a>
        @endif
    @endif
    <div class="alert alert-secondary small" data-location-status role="status" aria-live="polite">{{ config('google-maps.browser_key') ? 'Loading location map…' : 'Map unavailable: Google Maps is not configured.' }} @if($editable)You can enter the address and coordinates manually below.@endif</div>
    <div class="rounded border" data-location-canvas style="height: 320px; width: 100%;" hidden aria-label="Property location map"></div>
    <noscript><p class="small-muted">JavaScript is required for the map. @if($editable)Enter the address and coordinates manually.@endif</p></noscript>
</section>
@pushOnce('scripts', 'property-location')
    <script type="module" src="{{ asset('js/property-location.js') }}"></script>
@endPushOnce
