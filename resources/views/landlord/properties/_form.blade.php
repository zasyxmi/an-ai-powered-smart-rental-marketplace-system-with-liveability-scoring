<div data-rental-pricing data-validation-errors="{{ json_encode($errors->messages()) }}">
<h2 class="h5 mb-3">Basic Information</h2><p class="small text-secondary">Add your listing details. Photos are optional.</p>
<div class="row g-3">
    <div class="col-12"><label class="form-label" for="title">Property title</label><input id="title" name="title" class="form-control @error('title') is-invalid @enderror" maxlength="255" value="{{ old('title', $property->title) }}" required>@error('title')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
    <div class="col-12"><label class="form-label" for="description">Description</label><textarea id="description" name="description" class="form-control @error('description') is-invalid @enderror" rows="4" maxlength="10000" required>{{ old('description', $property->description) }}</textarea>@error('description')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
    <div class="col-md-6"><label class="form-label" for="property_type">Property type</label><select id="property_type" name="property_type" class="form-select" required>@foreach ($types as $type)<option value="{{ $type }}" @selected(old('property_type', $property->property_type ?? 'room') === $type)>{{ ucfirst($type) }}</option>@endforeach</select></div>
    <div class="col-12 landlord-form-section"><h2 class="h5">Location and Address</h2></div><div class="col-12">@include('properties._location-map', ['editable' => true])</div>
    <div class="col-12"><label class="form-label" for="address">Full address</label><input id="address" name="address" class="form-control" maxlength="255" value="{{ old('address', $property->address) }}" required></div>
    @foreach (['city' => 'City', 'state' => 'State', 'postcode' => 'Postcode'] as $field => $label)
        <div class="col-md-4"><label class="form-label" for="{{ $field }}">{{ $label }}</label><input id="{{ $field }}" name="{{ $field }}" class="form-control" maxlength="{{ $field === 'postcode' ? 5 : 100 }}" value="{{ old($field, $property->$field) }}" @if ($field !== 'postcode') required @else inputmode="numeric" pattern="[0-9]{5}" @endif></div>
    @endforeach
    @foreach (['latitude' => 'Latitude (optional)', 'longitude' => 'Longitude (optional)'] as $field => $label)
        <div class="col-md-6"><label class="form-label" for="{{ $field }}">{{ $label }}</label><input type="number" step="0.0000001" min="{{ $field === 'latitude' ? -90 : -180 }}" max="{{ $field === 'latitude' ? 90 : 180 }}" id="{{ $field }}" name="{{ $field }}" class="form-control" value="{{ old($field, $property->$field) }}"></div>
    @endforeach
    <div class="col-12 small-muted">Review the address before saving. Manual entry is always available; enter both coordinates or leave both blank. Coordinates alone do not verify an address or calculate Liveability Scores.</div>
    <div class="col-12 landlord-form-section"><h2 class="h5">Rental Pricing</h2><p class="small text-secondary">Set a monthly base price and preview how your pricing type works.</p></div><div class="col-md-6"><label class="form-label" for="pricing_type">Rental Pricing Type</label><select class="form-select" id="pricing_type" name="pricing_type"><option value="fixed" @selected(old('pricing_type',$property->pricing_type ?? 'fixed') === 'fixed')>Fixed Price - fixed amount per tenancy</option><option value="per_pax" @selected(old('pricing_type',$property->pricing_type ?? 'fixed') === 'per_pax')>Per Pax - monthly rental per occupant</option></select><p class="small text-secondary">Fixed pricing does not reserve the entire property. Both types use the same occupancy slots.</p></div>
    <div class="col-md-6"><label class="form-label" for="pricing_example">Example occupants</label><input class="form-control" id="pricing_example" data-example-occupants type="number" value="1" min="1" max="1000"><p class="small mt-2" data-pricing-preview></p></div>
    @foreach (['monthly_rent' => 'Monthly rental price (RM)', 'platform_fee' => 'Platform service fee (RM)'] as $field => $label)
        <div class="col-md-4"><label class="form-label" for="{{ $field }}">{{ $label }}</label><input type="number" step="0.01" min="{{ $field === 'monthly_rent' ? '0.01' : '0' }}" max="99999999.99" id="{{ $field }}" name="{{ $field }}" class="form-control" value="{{ old($field, $property->$field ?? ($field === 'platform_fee' ? '0.00' : '')) }}" required></div>
    @endforeach
    <div class="col-12 landlord-form-section"><h2 class="h5">Capacity and Availability</h2></div><div class="col-md-4"><label class="form-label" for="total_slots">Total rental slots / maximum occupants</label><input type="number" min="{{ max(1, (int) $property->occupied_slots + (int) $property->reserved_slots) }}" max="1000" id="total_slots" name="total_slots" class="form-control" value="{{ old('total_slots', $property->total_slots ?? 1) }}" required></div>
    @if ($property->exists)<div class="col-12">@include('landlord.properties._slots')<p class="small-muted mt-2 mb-0">Occupied and reserved slots are managed automatically.</p></div>@endif
</div>
<hr class="my-4"><h2 class="h5 mb-3">House rules</h2>
<div class="row g-3">
    <div class="col-md-6"><label class="form-label" for="preferred_gender">Preferred gender</label><select class="form-select" id="preferred_gender" name="rules[preferred_gender]">@foreach (['' => 'No preference', 'any' => 'Any', 'female' => 'Female', 'male' => 'Male'] as $value => $label)<option value="{{ $value }}" @selected(old('rules.preferred_gender', $property->rules?->preferred_gender) == $value)>{{ $label }}</option>@endforeach</select></div>
    <div class="col-md-6"><label class="form-label" for="preferred_occupation">Preferred occupation (optional)</label><input class="form-control" id="preferred_occupation" name="rules[preferred_occupation]" maxlength="100" value="{{ old('rules.preferred_occupation', $property->rules?->preferred_occupation) }}" aria-describedby="occupation-help"><p class="small-muted mt-2" id="occupation-help">Use Student, Professional, Working adult, or student_or_professional to include your listing in the corresponding marketplace preference filters.</p></div>
    <div class="col-md-6"><label class="form-label" for="quiet_environment">Quiet environment</label><select class="form-select" id="quiet_environment" name="rules[quiet_environment]">@foreach (['' => 'Not specified', '1' => 'Yes — quiet environment', '0' => 'No'] as $value => $label)<option value="{{ $value }}" @selected((string) old('rules.quiet_environment', $property->rules?->quiet_environment === null ? '' : (int) $property->rules->quiet_environment) === (string) $value)>{{ $label }}</option>@endforeach</select></div>
    <div class="col-md-6"><label class="form-label" for="minimum_stay_months">Minimum rental duration (months)</label><input class="form-control" type="number" min="1" max="120" id="minimum_stay_months" name="rules[minimum_stay_months]" value="{{ old('rules.minimum_stay_months', $property->rules?->minimum_stay_months ?? 1) }}" required></div>
    <div class="col-12 d-flex flex-wrap gap-4">
        @foreach (['smoking_allowed' => 'Smoking allowed', 'pets_allowed' => 'Pets allowed', 'visitors_allowed' => 'Visitors allowed', 'cooking_allowed' => 'Cooking allowed'] as $field => $label)
            <div class="form-check"><input type="hidden" name="rules[{{ $field }}]" value="0"><input class="form-check-input" type="checkbox" id="{{ $field }}" name="rules[{{ $field }}]" value="1" @checked(old('rules.'.$field, $property->rules?->$field ?? in_array($field, ['visitors_allowed', 'cooking_allowed'])) )><label class="form-check-label" for="{{ $field }}">{{ $label }}</label></div>
        @endforeach
    </div>
    <div class="col-12"><label class="form-label" for="additional_rules">Additional house rules (optional)</label><textarea class="form-control" id="additional_rules" name="rules[additional_rules]" rows="3" maxlength="5000">{{ old('rules.additional_rules', $property->rules?->additional_rules) }}</textarea></div>
</div>
<hr class="my-4"><h2 class="h5 mb-3">Property images</h2>
<label class="form-label" for="images">{{ $property->exists ? 'Add more images' : 'Upload images' }}</label><input class="form-control" type="file" id="images" name="images[]" accept="image/jpeg,image/png,image/webp" multiple aria-describedby="image-help">
<p class="small-muted mt-2 mb-0" id="image-help">JPEG, PNG or WebP; up to 5 MB each and 10 files per upload. The first image becomes the cover. You can choose another cover and reorder images after saving.</p>

</div>

@pushOnce('scripts','rental-pricing')<script type="module" src="{{ asset('js/rental-pricing.js') }}"></script>@endPushOnce


