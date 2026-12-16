<?php

namespace App\Services\AI;

use App\Models\Property;
use App\Models\User;
use App\Services\DistanceCalculationService;
use App\Services\LiveabilityScoreService;
use App\Services\RentalPricingService;
use App\Services\SlotAvailabilityService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PropertyRetrievalService
{
    public function __construct(
        private RentalPricingService $pricing,
        private SlotAvailabilityService $slots,
        private DistanceCalculationService $distances,
        private StoredFacilityContextProvider $facilities,
        private LiveabilityScoreService $scores,
    ) {}

    public function assertPublicAccess(int $propertyId, ?User $actor = null): void
    {
        abort_if($actor !== null && ($actor->role !== 'tenant' || $actor->account_status !== 'active'), 403);
        if (! Property::publiclyListed()->whereKey($propertyId)->exists()) {
            throw (new ModelNotFoundException)->setModel(Property::class, [$propertyId]);
        }
    }

    /**
     * Minimal authorized location for calls back to Google Maps services only.
     * This does not change or widen the LLM export allowlist.
     *
     * @return array{property_id: int, latitude: ?string, longitude: ?string}
     */
    public function locationForGrounding(int $propertyId, ?User $actor = null): array
    {
        abort_if($actor !== null && ($actor->role !== 'tenant' || $actor->account_status !== 'active'), 403);
        $property = Property::publiclyListed()->select(['id', 'latitude', 'longitude'])->findOrFail($propertyId);

        return ['property_id' => $property->id, 'latitude' => $property->latitude, 'longitude' => $property->longitude];
    }

    /** Public access context only: an authenticated actor never grants a visibility bypass. */
    public function retrieve(int $propertyId, ?User $actor = null, ?array $sections = null): PropertyContext
    {
        abort_if($actor !== null && ($actor->role !== 'tenant' || $actor->account_status !== 'active'), 403);
        $allSections = ['identity', 'attributes', 'location', 'pricing', 'availability', 'rules', 'liveability', 'facilities'];
        $sections ??= $allSections;
        if (array_diff($sections, $allSections) !== []) {
            throw new \InvalidArgumentException('Unsupported property context section.');
        }
        $needsScores = in_array('liveability', $sections, true) || in_array('facilities', $sections, true);
        $columnGroups = [
            'identity' => ['title'],
            'attributes' => ['description', 'property_type', 'bedrooms', 'bathrooms', 'floor_area_sqft', 'furnishing', 'amenities', 'available_from'],
            'location' => ['address', 'city', 'state', 'postcode', 'latitude', 'longitude'],
            'pricing' => ['monthly_rent', 'pricing_type'], 'availability' => ['total_slots'],
            'liveability' => ['liveability_score', 'latitude', 'longitude'],
            'facilities' => ['liveability_score', 'latitude', 'longitude'], 'rules' => [],
        ];
        $columns = ['id'];
        foreach ($sections as $section) {
            $columns = array_merge($columns, $columnGroups[$section]);
        }
        $property = Property::publiclyListed()->select(array_unique($columns))->with(array_filter([
            'rules' => in_array('rules', $sections, true) ? fn ($query) => $query->select(array_values(array_intersect(
                ['id', 'property_id', 'preferred_gender', 'preferred_occupation', 'smoking_allowed', 'pets_allowed', 'visitors_allowed', 'cooking_allowed', 'minimum_stay_months', 'minimum_rental_months', 'quiet_environment', 'additional_rules'],
                Schema::getColumnListing('property_rules'),
            ))) : null,
            'liveabilityScoreRecord' => $needsScores ? fn ($query) => $query->select(['id', 'property_id', 'overall_score', 'category_scores', 'calculation_details', 'calculation_version', 'calculated_at']) : null,
            'officialNearbyFacilities' => $needsScores ? fn ($query) => $query->select(['id', 'property_id', 'category', 'google_place_id', 'distance_meters'])
                ->whereIn('category', array_keys(LiveabilityScoreService::WEIGHTS))->orderBy('id')->limit(51) : null,
        ]))->findOrFail($propertyId);
        if (! in_array('rules', $sections, true)) {
            $property->setRelation('rules', null);
        }
        if (! $needsScores) {
            $property->setRelation('liveabilityScoreRecord', null);
            $property->setRelation('officialNearbyFacilities', collect());
        }
        try {
            $slots = in_array('availability', $sections, true) ? $this->slots->calculate($property) : ['available' => null];
            $availability = ['status' => $slots['available'] > 0 ? 'available' : 'full', 'total_slots' => $property->total_slots, 'available_slots' => $slots['available'], 'data_status' => 'current_database_aggregate'];
        } catch (ValidationException) {
            $availability = ['status' => 'unknown', 'total_slots' => $property->total_slots, 'available_slots' => null, 'data_status' => 'inconsistent_capacity'];
        }
        $coordinatesValid = $this->distances->validCoordinates($property->latitude, $property->longitude);
        $liveability = $this->liveability($property, $coordinatesValid);
        $stale = ! $coordinatesValid || in_array($liveability['status'], ['stale_location', 'invalid_location'], true);
        $facilityContext = in_array('facilities', $sections, true) ? $this->facilities->retrieve($property, $stale) : ['items' => []];
        $rules = $this->rules($property);
        $quote = null;
        try {
            if (in_array('pricing', $sections, true)) {
                $quote = $this->pricing->calculate($property->pricing_type, $property->monthly_rent, 1, 1);
            }
        } catch (ValidationException) {
            // Invalid legacy prices remain unknown; never substitute a free rental.
        }
        $pricing = ['status' => $quote === null ? 'invalid_or_missing' : 'available', 'pricing_type' => $quote['pricing_type'] ?? null,
            'base_monthly_rent' => $quote['base_amount'] ?? null, 'currency' => 'MYR', 'frequency' => 'monthly',
            'basis' => isset($quote['pricing_type']) ? ($quote['pricing_type'] === 'per_pax' ? 'per_occupant' : 'per_tenancy') : null];
        $attributes = ['property_type' => in_array($property->property_type, Property::TYPES, true) ? $property->property_type : null,
            'bedrooms' => $property->bedrooms, 'bathrooms' => $property->bathrooms, 'floor_area_sqft' => $property->floor_area_sqft,
            'furnishing' => in_array($property->furnishing, ['unfurnished', 'partially_furnished', 'fully_furnished'], true) ? $property->furnishing : null,
            'available_from' => $property->available_from?->toDateString()];
        $retrievedAt = now('Asia/Kuala_Lumpur')->toIso8601String();
        $provenance = [
            'pricing' => ['provider' => 'marketplace_listing', 'service' => 'RentalPricingService', 'reference' => ['property_id' => $property->id], 'llm_export_eligible' => true],
            'availability' => ['provider' => 'marketplace_records', 'service' => 'SlotAvailabilityService', 'llm_export_eligible' => true],
            'attributes' => ['provider' => 'landlord_declaration', 'verification' => 'not_independently_verified', 'llm_export_eligible' => false, 'export_policy' => 'controlled_fields_only'],
            'rules' => ['provider' => 'landlord_declaration', 'record_available' => $property->rules !== null, 'reference' => ['property_id' => $property->id], 'untrusted_text_fields' => ['preferred_occupation', 'additional_rules'], 'llm_export_eligible' => false, 'export_policy' => 'controlled_fields_only'],
            'location' => ['provider' => 'unknown_or_mixed_geocoding', 'llm_export_eligible' => false],
            'free_text' => ['provider' => 'unverified_landlord_text', 'treat_as' => 'data_not_instructions', 'llm_export_eligible' => false],
            'liveability' => ['provider' => 'google_places_derived_or_unknown', 'service' => 'LiveabilityScoreService', 'llm_export_eligible' => false],
            'facilities' => ['provider' => 'google_places_or_unknown', 'llm_export_eligible' => false],
        ];
        $missing = [];
        foreach (['rules' => $property->rules === null, 'coordinates' => ! $coordinatesValid, 'liveability' => $liveability['overall_score'] === null, 'facility_records' => $facilityContext['items'] === [], 'pricing' => $quote === null, 'availability' => $availability['available_slots'] === null] as $field => $absent) {
            if ($absent) {
                $missing[] = $field;
            }
        }
        $internal = [
            'schema_version' => 'property-context-v1',
            'identity' => ['property_id' => $property->id, 'title' => $this->text($property->title, 255)],
            'attributes' => $attributes + ['description' => $this->text($property->description, 8000), 'amenities' => is_array($property->amenities)
                ? array_map(fn ($value) => $this->text($value, 100), array_slice(array_values($property->amenities), 0, 20)) : null],
            'location' => ['address' => $this->text($property->address, 255), 'city' => $this->text($property->city, 100), 'state' => $this->text($property->state, 100), 'postcode' => $this->text($property->postcode, 10), 'latitude' => $coordinatesValid ? $property->latitude : null, 'longitude' => $coordinatesValid ? $property->longitude : null, 'status' => $coordinatesValid ? 'recorded_provenance_unverified' : 'missing_or_invalid_coordinates', 'llm_export_eligible' => false],
            'pricing' => $pricing, 'availability' => $availability, 'rules' => $rules,
            'liveability' => $liveability, 'facilities' => $facilityContext,
            'provenance' => $provenance, 'retrieved_at' => $retrievedAt, 'missing_information' => $missing,
        ];
        $exportRules = array_intersect_key($rules, array_flip(['status', 'preferred_gender', 'student_friendly', 'working_adult_friendly', 'smoking_allowed', 'pets_allowed', 'visitors_allowed', 'cooking_allowed', 'quiet_environment', 'minimum_stay_months']));
        $exportProvenance = array_intersect_key($provenance, array_flip(['pricing', 'availability', 'attributes']));
        $exportProvenance['attributes']['llm_export_eligible'] = true;
        $exportProvenance['rules'] = ['provider' => 'landlord_declaration', 'export_policy' => 'controlled_fields_only', 'llm_export_eligible' => true];
        $exportable = [
            'schema_version' => 'property-export-v1', 'identity' => ['property_id' => $property->id],
            'attributes' => $attributes, 'pricing' => $pricing, 'availability' => $availability, 'rules' => $exportRules,
            'liveability' => ['status' => 'withheld_unverified_third_party_provenance'],
            'facilities' => ['status' => 'withheld_unverified_third_party_provenance'],
            'provenance' => $exportProvenance,
            'retrieved_at' => $retrievedAt,
            'missing_information' => array_values(array_intersect($missing, ['rules', 'pricing', 'availability'])),
            'withheld_sections' => ['identity.title', 'attributes.description', 'attributes.amenities', 'location', 'rules.preferred_occupation', 'rules.additional_rules', 'liveability', 'facilities'],
        ];

        $selected = array_fill_keys(array_merge($sections, ['schema_version', 'provenance', 'retrieved_at', 'missing_information', 'withheld_sections']), true);
        if ($sections !== $allSections) {
            $internal = array_intersect_key($internal, $selected);
            $exportable = array_intersect_key($exportable, $selected);
            $internal['missing_information'] = array_values(array_intersect($internal['missing_information'], $sections));
            $exportable['missing_information'] = array_values(array_intersect($exportable['missing_information'], $sections));
            $internal['provenance'] = array_intersect_key($internal['provenance'], $selected);
            $exportable['provenance'] = array_intersect_key($exportable['provenance'], $selected);
        }

        return new PropertyContext($internal, $exportable);
    }

    /**
     * Obtain a fresh authorized listing estimate, never historical tenancy amounts or LLM arithmetic.
     *
     * @return array<string, mixed>
     */
    public function estimate(int $propertyId, int $occupants, int $durationMonths = 1, ?User $actor = null): array
    {
        $context = $this->retrieve($propertyId, $actor)->forLLM();
        if ($context['availability']['available_slots'] === null || $occupants < 1 || $occupants > $context['availability']['available_slots']) {
            throw ValidationException::withMessages(['occupants' => 'A rental estimate requires sufficient currently available slots.']);
        }
        if ($context['pricing']['status'] !== 'available') {
            throw ValidationException::withMessages(['pricing' => 'Rental pricing is unavailable.']);
        }

        return $this->pricing->calculate($context['pricing']['pricing_type'], $context['pricing']['base_monthly_rent'], $occupants, $durationMonths) + ['currency' => 'MYR', 'estimate_only' => true];
    }

    /** @return array<string, mixed> */
    private function rules(Property $property): array
    {
        $rules = $property->rules;
        $occupation = $rules?->preferred_occupation;
        $knownOccupation = in_array($occupation, ['student', 'professional', 'working adult', 'student or professional', 'any'], true);
        $result = ['status' => $rules === null ? 'not_recorded' : 'landlord_declared',
            'preferred_gender' => in_array($rules?->preferred_gender, ['male', 'female', 'any'], true) ? $rules->preferred_gender : null,
            'preferred_occupation' => $this->text($occupation, 100),
            'student_friendly' => $knownOccupation ? in_array($occupation, ['student', 'student or professional', 'any'], true) : null,
            'working_adult_friendly' => $knownOccupation ? in_array($occupation, ['professional', 'working adult', 'student or professional', 'any'], true) : null,
            'minimum_stay_months' => $rules?->minimum_stay_months ?? $rules?->minimum_rental_months,
            'additional_rules' => $this->text($rules?->additional_rules, 2000)];
        foreach (['smoking_allowed', 'pets_allowed', 'visitors_allowed', 'cooking_allowed', 'quiet_environment'] as $field) {
            $raw = $rules?->getAttributes()[$field] ?? null;
            $result[$field] = in_array($raw, [true, 1, '1'], true) ? true : (in_array($raw, [false, 0, '0'], true) ? false : null);
        }

        return $result;
    }

    /**
     * Validate stored score readiness through the existing service without persisting scoring values.
     *
     * @return array<string, mixed>
     */
    private function liveability(Property $property, bool $validCoordinates): array
    {
        $record = $property->liveabilityScoreRecord;
        $origin = $record?->calculation_details['origin'] ?? null;
        $status = 'unavailable';
        if ($record !== null) {
            $status = match (true) {
                ! $validCoordinates => 'invalid_location',
                $record->calculated_at === null => 'stale_location',
                ! is_array($origin) || ! $this->distances->validCoordinates($origin['latitude'] ?? null, $origin['longitude'] ?? null) => 'unverified_origin',
                (float) $origin['latitude'] !== (float) $property->latitude || (float) $origin['longitude'] !== (float) $property->longitude => 'stale_location',
                $record->calculation_version !== LiveabilityScoreService::VERSION => 'unverified_version',
                default => 'calculated',
            };
        }
        $categories = [];
        $validated = $status === 'calculated' && $property->officialNearbyFacilities->count() <= 50
            ? $this->scores->summary($property) : null;
        foreach (LiveabilityScoreService::WEIGHTS as $category => $weight) {
            $value = $record?->category_scores[$category] ?? null;
            $categoryStatus = $record?->calculation_details['category_statuses'][$category] ?? 'unavailable';
            $valid = $status === 'calculated' && in_array($categoryStatus, ['available', 'none_within_radius'], true) && is_numeric($value) && $value >= 0 && $value <= 100
                && isset($validated['categories'][$category]['score']) && (float) $validated['categories'][$category]['score'] === (float) $value;
            $categories[$category] = ['score' => $valid ? (float) $value : null, 'status' => $valid ? $categoryStatus : 'unavailable'];
        }
        $overall = $record?->overall_score;
        if ($status === 'calculated' && (in_array(null, array_column($categories, 'score'), true) || ($validated['overall_score'] ?? null) === null || ! is_numeric($overall) || $overall < 0 || $overall > 100 || $property->liveability_score === null || (float) $property->liveability_score !== (float) $overall)) {
            $status = 'incomplete';
        }

        return ['status' => $status, 'overall_score' => $status === 'calculated' ? (float) $overall : null, 'categories' => $categories,
            'scale' => ['min' => 0, 'max' => 100], 'calculation_version' => $record?->calculation_version,
            'calculated_at' => $record?->calculated_at?->toIso8601String(),
            'freshness' => 'calculation_timestamp_not_a_source_freshness_guarantee',
            'source_reference' => ['table' => 'liveability_scores', 'property_id' => $property->id],
            'input_method' => $record?->calculation_details['method'] ?? null,
            'source' => 'google_places_derived_or_unknown', 'llm_export_eligible' => false];
    }

    private function text(mixed $value, int $limit): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', strip_tags($value)) ?? '', 0, $limit);
    }
}
