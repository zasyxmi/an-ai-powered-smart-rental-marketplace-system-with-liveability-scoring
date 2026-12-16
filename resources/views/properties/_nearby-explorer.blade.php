<div class="mt-4 pt-3 border-top" data-customer-nearby data-transport-search-count="{{ count(app(\App\Services\TransportationFacilityService::class)->searches(array_keys(config('google-maps.exploration.transportation')))) }}">
    <h3 class="h6">Explore nearby</h3>
    <p class="small-muted">Choose categories within {{ number_format(config('google-maps.nearby.radius') / 1000, 1) }} km. Exploration does not change the property's Liveability Score or your Match Percentage.</p>
    @if (auth()->user()?->role === 'tenant' && auth()->user()->account_status === 'active' && auth()->user()->hasVerifiedEmail())
        <form action="{{ route('properties.nearby.detect', $property) }}" method="POST" data-nearby-search>
            @csrf
            <fieldset>
                <legend class="h6">Facility categories</legend>
                <div class="row g-2 mb-3">
                    @foreach (config('google-maps.exploration.categories') as $category => $details)
                        <div class="col-sm-6"><div class="form-check">
                            <input class="form-check-input" id="explore-{{ $category }}" type="checkbox" name="categories[]" value="{{ $category }}">
                            <label class="form-check-label" for="explore-{{ $category }}"><span aria-hidden="true">{{ $details['icon'] }}</span> {{ $details['label'] }}</label>
                        </div></div>
                    @endforeach
                </div>
                <p class="small-muted" data-request-estimate>Estimated Google searches: 0</p>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-sm btn-outline-secondary" type="button" data-select-all>Select All</button>
                    <button class="btn btn-sm btn-outline-secondary" type="button" data-clear-selection>Clear Selection</button>
                    <button class="btn btn-sm btn-primary" type="submit" disabled>Detect Selected Facilities</button>
                </div>
            </fieldset>
        </form>
        <noscript><p class="text-secondary mt-2">Enable JavaScript to explore facilities.</p></noscript>
    @elseif (auth()->user()?->role === 'tenant' && ! auth()->user()->hasVerifiedEmail())
        <a href="{{ route('verification.notice') }}">Verify your email to explore facilities.</a>
    @else
        <p class="small-muted">Sign in with an active, verified customer account to explore facilities.</p>
        @guest<a class="btn btn-sm btn-outline-primary" href="{{ route('login') }}">Sign in</a>@endguest
    @endif
    <p class="small-muted mt-2 mb-0" data-search-status role="status" aria-live="polite">Select categories, then detect. Opening results does not run another search.</p>
    <div class="d-flex flex-wrap gap-2 mt-3">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-expand-results>Expand All</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-collapse-results>Collapse All</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-clear-results>Clear Results</button>
    </div>
    <div class="mt-3" data-search-results></div>
</div>
@pushOnce('scripts', 'customer-nearby')
    <script type="module" src="{{ asset('js/property-nearby.js') }}"></script>
@endPushOnce
