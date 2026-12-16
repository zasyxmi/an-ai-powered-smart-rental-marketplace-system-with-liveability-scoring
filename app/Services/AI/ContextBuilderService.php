<?php

namespace App\Services\AI;

use App\Models\Property;
use Illuminate\Support\Arr;

class ContextBuilderService
{
    private const MARKETPLACE_INTENTS = ['property_details', 'pricing', 'availability', 'property_rules', 'rental_duration', 'liveability', 'lifestyle_suitability', 'general_rental_information'];

    public function __construct(private QuestionIntentService $intents) {}

    public function build(RelevantContext $retrieval, #[\SensitiveParameter] string $question): AugmentedContext
    {
        $limits = $this->limits();
        $original = $retrieval->internal();
        $analysis = $this->intents->analyze($question)->internal();
        $export = $retrieval->forLLM();
        $candidate = $export['property_id'] ?? null;
        $id = is_int($candidate) && $candidate > 0 ? $candidate : null;
        $bound = $analysis === $original['analysis'] && $id !== null && $id === ($original['metadata']['property_id'] ?? null);
        $categories = array_keys(config('google-maps-grounding.categories', []));
        $metadata = [
            'property_id' => is_int($id) ? $id : null, 'detected_intents' => $analysis['intents'],
            'response_language' => $analysis['response_language'], 'language_basis' => $analysis['language_basis'],
            'out_of_scope' => $analysis['out_of_scope'], 'clarification_required' => $analysis['clarification_required'] || ($original['metadata']['clarification_required'] ?? false) || ! $bound,
            'binding_valid' => $bound, 'original_question_included' => false, 'question_export_policy' => 'withheld_unverified_free_text',
            'planned_grounding_categories' => array_values(array_intersect($original['metadata']['planned_grounding_categories'] ?? [], $categories)),
            'deferred_grounding_categories' => array_values(array_intersect($original['metadata']['deferred_grounding_categories'] ?? [], $categories)),
            'missing_information' => [], 'withheld_requested_sections' => [], 'omitted_optional_fields' => [], 'redactions' => ['raw_question', 'google_content', 'unknown_provenance_text', 'liveability_values'],
            'blocking_issue' => $bound ? null : 'question_or_property_binding_mismatch', 'context_bytes' => 0,
        ];
        $data = [];
        $sources = $original['sources'];
        $permitted = is_array($export['marketplace'] ?? null) ? $export['marketplace'] : [];
        $invalid = [];
        $intents = $analysis['intents'];
        $wanted = $analysis['requested_fields'];
        $pricing = in_array('pricing', $intents, true);
        $availability = $pricing || in_array('availability', $intents, true) || in_array('general_rental_information', $intents, true);
        $approved = [
            'pricing' => ($sources['pricing']['provider'] ?? null) === 'marketplace_listing' && ($sources['pricing']['service'] ?? null) === 'RentalPricingService' && ($sources['pricing']['reference']['property_id'] ?? null) === $id,
            'availability' => ($sources['availability']['provider'] ?? null) === 'marketplace_records' && ($sources['availability']['service'] ?? null) === 'SlotAvailabilityService',
            'attributes' => ($sources['attributes']['provider'] ?? null) === 'landlord_declaration' && ($sources['attributes']['export_policy'] ?? null) === 'controlled_fields_only',
            'rules' => ($sources['rules']['provider'] ?? null) === 'landlord_declaration' && ($sources['rules']['export_policy'] ?? null) === 'controlled_fields_only' && ($sources['rules']['reference']['property_id'] ?? null) === $id,
        ];
        $schemas = [
            'pricing' => ['status' => ['available', 'invalid_or_missing'], 'pricing_type' => ['per_pax', 'fixed'], 'base_monthly_rent' => 'money', 'currency' => ['MYR'], 'frequency' => ['monthly'], 'basis' => ['per_occupant', 'per_tenancy']],
            'availability' => ['status' => ['available', 'full', 'unknown'], 'total_slots' => 'integer', 'available_slots' => 'integer', 'data_status' => ['current_database_aggregate', 'inconsistent_capacity']],
            'attributes' => ['property_type' => Property::TYPES, 'furnishing' => ['unfurnished', 'partially_furnished', 'fully_furnished'], 'bedrooms' => 'integer', 'bathrooms' => 'integer', 'floor_area_sqft' => 'money', 'available_from' => 'date'],
            'rules' => ['preferred_gender' => ['male', 'female', 'any'], 'student_friendly' => 'boolean', 'working_adult_friendly' => 'boolean', 'pets_allowed' => 'boolean', 'smoking_allowed' => 'boolean', 'cooking_allowed' => 'boolean', 'visitors_allowed' => 'boolean', 'quiet_environment' => 'boolean', 'minimum_stay_months' => 'integer'],
        ];
        if ($pricing && $analysis['parameters']['rental_duration_months'] !== null) {
            $wanted[] = 'rules.minimum_stay_months';
        }
        if ($bound && ! $metadata['out_of_scope'] && ! $metadata['clarification_required']) {
            foreach ($schemas as $group => $fields) {
                $requested = ($group === 'pricing' && $pricing) || ($group === 'availability' && $availability)
                    || array_filter($wanted, fn ($path) => str_starts_with($path, $group.'.')) !== [];
                if ($requested && ! $approved[$group]) {
                    $metadata['withheld_requested_sections'][] = $group;
                }
                if (! $approved[$group] || ! is_array($permitted[$group] ?? null)) {
                    continue;
                }
                foreach ($fields as $field => $type) {
                    $path = $group.'.'.$field;
                    $needed = ($group === 'pricing' && $pricing) || ($group === 'availability' && $availability) || in_array($path, $wanted, true);
                    if (! $needed || ! array_key_exists($field, $permitted[$group])) {
                        continue;
                    }
                    $value = $this->value($permitted[$group][$field], $type, $limits['max_text_field_characters'], $path, $invalid);
                    if ($group === 'rules' && $value !== null && ($sources['rules']['record_available'] ?? false) !== true) {
                        $invalid[] = $path;
                        $value = null;
                    }
                    $data[$group][$field] = $value;
                }
            }
            if ($pricing && $approved['pricing'] && $approved['availability'] && is_array($permitted['rental_estimate'] ?? null)) {
                $quoteSchema = ['status' => ['unavailable', 'occupants_not_specified', 'calculated'], 'requested_occupants' => 'integer', 'rental_duration_months' => 'integer', 'monthly_rent' => 'money', 'total_contractual_rent' => 'money', 'currency' => ['MYR'], 'capacity_status' => ['not_specified', 'unknown', 'sufficient_capacity', 'insufficient_capacity'], 'minimum_stay_months' => 'integer', 'duration_status' => ['not_specified', 'unknown_minimum', 'below_minimum', 'meets_minimum'], 'estimate_only' => 'boolean'];
                foreach ($quoteSchema as $field => $type) {
                    if (array_key_exists($field, $permitted['rental_estimate'])) {
                        $data['rental_estimate'][$field] = $this->value($permitted['rental_estimate'][$field], $type, $limits['max_text_field_characters'], 'rental_estimate.'.$field, $invalid);
                    }
                }
                $data['rental_estimate']['capacity_sufficient'] = match ($data['rental_estimate']['capacity_status'] ?? null) {
                    'sufficient_capacity' => true, 'insufficient_capacity' => false, default => null
                };
                $data['rental_estimate']['duration_eligible'] = match ($data['rental_estimate']['duration_status'] ?? null) {
                    'meets_minimum' => true, 'below_minimum' => false, default => null
                };
            }
            if (in_array('liveability', $intents, true)) {
                $data['liveability'] = ['status' => 'withheld_unverified_third_party_provenance'];
            }
            if (in_array('general_rental_information', $intents, true) && ($permitted['general_rental_information']['source'] ?? null) === 'established_rental_application_workflow') {
                foreach (['application_submission_reserves_slots' => false, 'landlord_approval_reserves_requested_slots' => true, 'agreement_acceptance_required_for_activation' => true] as $field => $expected) {
                    if (($permitted['general_rental_information'][$field] ?? null) !== $expected) {
                        $invalid[] = 'general_rental_information';
                    }
                    $data['general_rental_information'][$field] = $expected;
                }
            }
        }
        if ($invalid !== []) {
            $metadata['blocking_issue'] = 'invalid_exportable_context';
        }
        $optional = ['attributes.floor_area_sqft', 'attributes.bedrooms', 'attributes.bathrooms', 'attributes.available_from', 'attributes.furnishing', 'attributes.property_type'];
        do {
            $references = $this->references($data, $sources, $id);
            $missing = array_merge($this->missing($data), $metadata['withheld_requested_sections']);
            $payload = ['property_reference' => ['property_id' => $id], 'request' => ['marketplace_intents' => $this->scopedIntents($intents, $data), 'location_components_excluded' => true, 'original_question_included' => false], 'data' => $data, 'missing_information' => $missing, 'source_references' => $references];
            $bytes = strlen(json_encode($payload, JSON_THROW_ON_ERROR));
            if ($bytes <= $limits['max_context_bytes']) {
                break;
            }
            $path = array_shift($optional);
            if ($path === null) {
                $metadata['blocking_issue'] = 'essential_context_exceeds_size_limit';
                break;
            }
            if (Arr::has($data, $path)) {
                Arr::forget($data, $path);
                $metadata['omitted_optional_fields'][] = $path;
                if (($data['attributes'] ?? null) === []) {
                    unset($data['attributes']);
                }
            }
        } while (true);
        if (count($references) > $limits['max_source_references']) {
            $metadata['blocking_issue'] = 'source_reference_limit';
        }
        $metadata['missing_information'] = $missing;
        $metadata['context_bytes'] = $bytes;
        $metadata['has_marketplace_evidence'] = array_diff_key($data, ['liveability' => true]) !== [];
        $metadata['grounding_status'] = $bound ? $this->groundingMetadata($original['grounding_status'] ?? [], $categories) : [];
        $grounding = $bound ? array_filter($original['restricted_grounding'], fn ($value, $key) => in_array($key, $categories, true) && $value instanceof GroundingContext, ARRAY_FILTER_USE_BOTH) : [];

        return new AugmentedContext($payload, $metadata, $grounding);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        $ceilings = ['max_context_bytes' => LLMService::MAX_MESSAGE_BYTES, 'max_text_field_characters' => 512, 'max_message_bytes' => LLMService::MAX_MESSAGE_BYTES, 'max_total_message_bytes' => LLMService::MAX_INPUT_BYTES, 'max_source_references' => 8, 'max_estimated_input_tokens' => LLMService::MAX_INPUT_BYTES];
        $limits = [];
        foreach ($ceilings as $key => $ceiling) {
            $value = config('ask-ai-prompt.'.$key);
            if (! is_int($value) || $value < ($key === 'max_source_references' ? 0 : 1) || $value > $ceiling) {
                throw new \LogicException('Invalid Ask AI prompt limit configuration.');
            }
            $limits[$key] = $value;
        }

        return $limits;
    }

    /** @param array|string $type @param list<string> $invalid */
    private function value(mixed $value, array|string $type, int $textLimit, string $path, array &$invalid): mixed
    {
        if ($value === null) {
            return null;
        }
        $valid = is_array($type) ? in_array($value, $type, true) : match ($type) {
            'boolean' => is_bool($value),
            'integer' => is_int($value) && $value >= 0 && $value <= 1000000,
            'money' => is_string($value) && preg_match('/\A\d{1,12}\.\d{2}\z/', $value) === 1,
            'date' => is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1,
            default => false,
        };
        if (! $valid || (is_string($value) && mb_strlen($value) > $textLimit)) {
            $invalid[] = $path;

            return null;
        }

        return $value;
    }

    /** @return list<array<string, mixed>> */
    private function references(array $data, array $sources, ?int $id): array
    {
        $references = [];
        foreach (['attributes' => ['property_listing', 'Property listing'], 'pricing' => ['rental_pricing', 'Rental pricing calculation'], 'availability' => ['slot_availability', 'Current slot availability'], 'rules' => ['property_rules', 'Property rules'], 'general_rental_information' => ['rental_workflow', 'Rental application workflow']] as $group => [$reference, $label]) {
            if (! isset($data[$group]) || ($group === 'rules' && ($sources['rules']['record_available'] ?? false) !== true)) {
                continue;
            }
            $references[] = ['id' => $reference, 'label' => $label, 'property_id' => $id, 'supports' => $group === 'pricing' && isset($data['rental_estimate']) ? ['pricing', 'rental_estimate'] : [$group]];
        }

        return $references;
    }

    private function missing(array $data): array
    {
        $missing = [];
        foreach ($data as $group => $fields) {
            foreach ($fields as $field => $value) {
                if ($value === null) {
                    $missing[] = $group.'.'.$field;
                }
            }
        }

        return $missing;
    }

    private function scopedIntents(array $intents, array $data): array
    {
        $requirements = ['property_details' => 'attributes', 'pricing' => 'pricing', 'availability' => 'availability', 'property_rules' => 'rules', 'rental_duration' => 'rules', 'lifestyle_suitability' => 'rules', 'general_rental_information' => 'general_rental_information', 'liveability' => 'liveability'];

        return array_values(array_filter(array_intersect($intents, self::MARKETPLACE_INTENTS), fn ($intent) => isset($data[$requirements[$intent]])));
    }

    private function groundingMetadata(array $statuses, array $categories): array
    {
        $safe = [];
        foreach ($statuses as $category => $status) {
            if (! in_array($category, $categories, true) || ! is_array($status)) {
                continue;
            }
            $safe[$category] = ['status' => in_array($status['status'] ?? null, ['available', 'no_results', 'partial', 'unavailable', 'planned_not_executed'], true) ? $status['status'] : 'unavailable'];
            foreach (['place_count', 'valid_source_link_count', 'duration_ms'] as $field) {
                if (is_int($status[$field] ?? null) && $status[$field] >= 0) {
                    $safe[$category][$field] = $status[$field];
                }
            }
        }

        return $safe;
    }
}
