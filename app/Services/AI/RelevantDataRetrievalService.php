<?php

namespace App\Services\AI;

use App\Exceptions\GroundingException;
use App\Models\User;
use App\Services\DistanceCalculationService;
use App\Services\RentalPricingService;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class RelevantDataRetrievalService
{
    public function __construct(private PropertyRetrievalService $properties, private QuestionIntentService $intents, private RentalPricingService $pricing, private GoogleMapsGroundingService $grounding, private DistanceCalculationService $distances) {}

    public function retrieve(int $propertyId, #[\SensitiveParameter] string $question, ?User $actor = null, bool $executeGrounding = false): RelevantContext
    {
        $this->properties->assertPublicAccess($propertyId, $actor);
        $analysis = $this->intents->analyze($question);
        $info = $analysis->internal();
        $metadata = ['property_id' => $propertyId, 'status' => 'complete', 'clarification_required' => $info['clarification_required'],
            'external_requests_made' => 0, 'deepseek_requests_made' => 0, 'planned_grounding_categories' => [], 'deferred_grounding_categories' => [],
            'errors' => [], 'missing_fields' => [], 'location_scope' => 'authorized_property_only', 'distance_threshold_satisfaction' => 'not_verified',
            'evidence_limitations' => ['not_a_suitability_or_safety_guarantee', 'no_walking_or_driving_times_inferred']];
        if ($info['out_of_scope'] || $info['clarification_required']) {
            $metadata['status'] = $info['out_of_scope'] ? 'out_of_scope' : 'clarification_required';

            return new RelevantContext($analysis, [], [], [], [], $metadata);
        }
        $paths = $info['requested_fields'];
        $intents = $info['intents'];
        if (in_array('pricing', $intents, true)) {
            $paths = array_merge($paths, ['pricing', 'availability']);
            if ($info['parameters']['rental_duration_months'] !== null) {
                $paths[] = 'rules.minimum_stay_months';
            }
        }
        if (in_array('availability', $intents, true) || in_array('general_rental_information', $intents, true)) {
            $paths[] = 'availability';
        }
        if (in_array('liveability', $intents, true)) {
            $paths[] = 'liveability';
        }
        $paths = array_values(array_unique($paths));
        $marketplace = [];
        $exportable = [];
        $sources = [];
        if ($paths !== []) {
            $sections = array_values(array_unique(array_map(fn ($path) => explode('.', $path)[0], $paths)));
            $context = $this->properties->retrieve($propertyId, $actor, $sections);
            $internal = $context->internal();
            $permitted = $context->forLLM();
            foreach ($paths as $path) {
                Arr::set($marketplace, $path, Arr::get($internal, $path));
                if (Arr::has($permitted, $path)) {
                    Arr::set($exportable, $path, Arr::get($permitted, $path));
                }
                if (Arr::get($internal, $path) === null) {
                    $metadata['missing_fields'][] = $path;
                }
            }
            $sources = array_intersect_key($internal['provenance'], array_flip($sections));
            if (in_array('pricing', $intents, true)) {
                $quote = $this->estimate($internal, $info['parameters']);
                $marketplace['rental_estimate'] = $quote;
                $exportable['rental_estimate'] = $quote;
                if ($quote['status'] === 'unavailable') {
                    $metadata['errors'][] = ['source' => 'marketplace', 'classification' => 'pricing_unavailable'];
                }
            }
            if (isset($internal['liveability']) && $internal['liveability']['status'] !== 'calculated') {
                $metadata['missing_fields'][] = 'liveability.overall_score';
            }
        }
        if (in_array('general_rental_information', $intents, true)) {
            $flow = ['application_submission_reserves_slots' => false, 'landlord_approval_reserves_requested_slots' => true, 'agreement_acceptance_required_for_activation' => true, 'source' => 'established_rental_application_workflow'];
            $marketplace['general_rental_information'] = $flow;
            $exportable['general_rental_information'] = $flow;
        }
        $max = config('ask-ai.max_grounding_requests', 2);
        if (! is_int($max) || $max < 0 || $max > 2) {
            throw new \LogicException('Ask AI grounding request limit must be between zero and two.');
        }
        $categories = array_values(array_unique($info['facility_categories']));
        $selected = array_slice($categories, 0, $max);
        $metadata['planned_grounding_categories'] = $selected;
        $metadata['deferred_grounding_categories'] = array_slice($categories, $max);
        $grounded = [];
        $groundingStatus = [];
        foreach ($selected as $category) {
            if (! $executeGrounding) {
                $location = $this->properties->locationForGrounding($propertyId, $actor);
                if (! $this->distances->validCoordinates($location['latitude'], $location['longitude'])) {
                    $metadata['errors'][] = ['source' => 'google_maps_grounding', 'category' => $category, 'classification' => 'invalid_coordinates'];
                    $groundingStatus[$category] = ['status' => 'unavailable', 'classification' => 'invalid_coordinates'];
                } elseif (config('google-maps-grounding.enabled') === false) {
                    $metadata['errors'][] = ['source' => 'google_maps_grounding', 'category' => $category, 'classification' => 'disabled'];
                    $groundingStatus[$category] = ['status' => 'unavailable', 'classification' => 'disabled'];
                } else {
                    $groundingStatus[$category] = ['status' => 'planned_not_executed'];
                }

                continue;
            }
            try {
                $result = $this->grounding->search($propertyId, $category, $actor);
                $metadata['external_requests_made']++;
                $grounded[$category] = $result;
                $groundingStatus[$category] = $result->diagnostic();
                if ($groundingStatus[$category]['status'] === 'partial') {
                    $metadata['errors'][] = ['source' => 'google_maps_grounding', 'category' => $category, 'classification' => 'incomplete_grounding'];
                }
            } catch (GroundingException $exception) {
                $metadata['external_requests_made'] += $exception->requestMade ? 1 : 0;
                $groundingStatus[$category] = ['status' => 'unavailable', 'classification' => $exception->classification];
                $metadata['errors'][] = ['source' => 'google_maps_grounding', 'category' => $category, 'classification' => $exception->classification];
            }
        }
        $metadata['missing_fields'] = array_values(array_unique($metadata['missing_fields']));
        if ($metadata['deferred_grounding_categories'] !== [] || $metadata['errors'] !== [] || $metadata['missing_fields'] !== []) {
            $metadata['status'] = 'partial';
            $metadata['clarification_required'] = $metadata['deferred_grounding_categories'] !== [];
        } elseif ($selected !== [] && ! $executeGrounding) {
            $metadata['status'] = 'planned';
        }

        return new RelevantContext($analysis, $marketplace, $exportable, $grounded, $sources, $metadata, $groundingStatus);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function estimate(array $context, array $parameters): array
    {
        $occupants = $parameters['occupants'];
        $duration = $parameters['rental_duration_months'];
        $available = $context['availability']['available_slots'];
        $minimum = $context['rules']['minimum_stay_months'] ?? null;
        $quote = ['status' => 'unavailable', 'requested_occupants' => $occupants, 'rental_duration_months' => $duration,
            'monthly_rent' => null, 'total_contractual_rent' => null, 'currency' => 'MYR',
            'capacity_status' => $occupants === null ? 'not_specified' : ($available === null ? 'unknown' : ($occupants <= $available ? 'sufficient_capacity' : 'insufficient_capacity')),
            'minimum_stay_months' => $minimum, 'duration_status' => $duration === null ? 'not_specified' : ($minimum === null ? 'unknown_minimum' : ($duration < $minimum ? 'below_minimum' : 'meets_minimum')),
            'estimate_only' => true];
        if ($context['pricing']['status'] !== 'available') {
            return $quote;
        }
        if ($context['pricing']['pricing_type'] === 'per_pax' && $occupants === null) {
            $quote['status'] = 'occupants_not_specified';

            return $quote;
        }
        try {
            $calculation = $this->pricing->calculate($context['pricing']['pricing_type'], $context['pricing']['base_monthly_rent'], $occupants ?? 1, $duration ?? 1);
            $quote['status'] = 'calculated';
            $quote['monthly_rent'] = $calculation['monthly_rent'];
            $quote['total_contractual_rent'] = $duration === null ? null : $calculation['total_contractual_rent'];
        } catch (ValidationException) {
            $quote['status'] = 'unavailable';
        }

        return $quote;
    }
}
