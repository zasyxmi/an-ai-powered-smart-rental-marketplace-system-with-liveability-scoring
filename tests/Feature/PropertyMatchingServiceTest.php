<?php

namespace Tests\Feature;

use App\Models\NearbyFacility;
use App\Models\Property;
use App\Models\PropertyRule;
use App\Services\PropertyMatchingService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PropertyMatchingServiceTest extends TestCase
{
    public function test_facilities_with_unknown_distances_do_not_change_preference_matching_or_score(): void
    {
        $property = $this->property();
        $service = new PropertyMatchingService;
        $before = $service->match($property, $this->preferences());
        $facility = new NearbyFacility;
        $facility->distance_meters = null;
        $property->setRelation('nearbyFacilities', collect([$facility]));

        $after = $service->match($property, $this->preferences());

        $this->assertSame($before, $after);
        $this->assertNull($facility->distance_meters);
        $this->assertSame('79.40', $property->liveability_score);
    }

    private function property(array $attributes = [], ?array $rules = []): Property
    {
        $property = Property::factory()->make(array_replace(['landlord_profile_id' => 1, 'address' => '12 Jalan SS15/4',
            'city' => 'Subang Jaya', 'state' => 'Selangor', 'monthly_rent' => '800.50', 'liveability_score' => '79.40'], $attributes));
        $rule = $rules === null ? null : PropertyRule::factory()->make(array_replace(['property_id' => 1, 'preferred_gender' => 'any',
            'preferred_occupation' => 'student_or_professional', 'smoking_allowed' => false, 'pets_allowed' => true, 'quiet_environment' => true], $rules));
        $property->setRelation('rules', $rule);

        return $property;
    }

    private function preferences(): array
    {
        return ['city' => 'Subang Jaya', 'min_rent' => '700.00', 'max_rent' => '900.00', 'preferred_gender' => 'female',
            'non_smoking' => '1', 'pet_friendly' => '1', 'student_friendly' => '1', 'working_adult_friendly' => '1', 'quiet_environment' => '1'];
    }

    public static function scoreCases(): array
    {
        return [
            '100 percent eight categories' => [[], [], [], 8, 8, 100.0],
            '80 percent five categories' => [[], ['pets_allowed' => false], ['student_friendly', 'working_adult_friendly', 'quiet_environment'], 4, 5, 80.0],
            '50 percent eight categories' => [['city' => 'Shah Alam', 'monthly_rent' => '1200.00'], ['preferred_gender' => 'male', 'smoking_allowed' => true], [], 4, 8, 50.0],
            'zero percent' => [['city' => 'Shah Alam', 'monthly_rent' => '1200.00'], null, [], 0, 8, 0.0],
        ];
    }

    #[DataProvider('scoreCases')]
    public function test_calculates_equal_weighted_scores(array $attributes, ?array $rules, array $unselected, int $matched, int $selected, float $percentage): void
    {
        $preferences = array_diff_key($this->preferences(), array_flip($unselected));

        $result = (new PropertyMatchingService)->match($this->property($attributes, $rules), $preferences);

        $this->assertSame($matched, $result['matched_count']);
        $this->assertSame($selected, $result['selected_count']);
        $this->assertSame($percentage, $result['match_percentage']);
        $this->assertCount($selected, $result['breakdown']);
        $this->assertGreaterThanOrEqual(0.0, $result['match_percentage']);
        $this->assertLessThanOrEqual(100.0, $result['match_percentage']);
    }

    public function test_no_selected_preferences_return_null_percentage_and_empty_breakdown(): void
    {
        $property = $this->property([], null);

        $result = (new PropertyMatchingService)->match($property, []);

        $this->assertSame(['matched_count' => 0, 'selected_count' => 0, 'match_percentage' => null, 'breakdown' => []], $result);
    }

    public function test_false_empty_and_non_preference_filters_do_not_inflate_denominator(): void
    {
        $result = (new PropertyMatchingService)->match($this->property(), ['q' => 'Subang', 'property_type' => 'room', 'sort' => 'score_desc',
            'page' => 2, 'available_only' => 1, 'city' => ' ', 'location' => null, 'min_rent' => '', 'max_rent' => null,
            'preferred_gender' => '', 'non_smoking' => false, 'pet_friendly' => '0', 'student_friendly' => 0, 'working_adult_friendly' => null, 'quiet_environment' => '']);

        $this->assertSame(0, $result['selected_count']);
        $this->assertNull($result['match_percentage']);
        $this->assertSame([], $result['breakdown']);
    }

    public function test_location_and_budget_components_each_count_once_and_all_components_must_match(): void
    {
        $service = new PropertyMatchingService;
        $preferences = ['city' => 'Subang Jaya', 'location' => 'Selangor', 'min_rent' => '800.50', 'max_rent' => '800.50'];

        $result = $service->match($this->property(), $preferences);

        $this->assertSame(2, $result['selected_count']);
        $this->assertSame(100.0, $result['match_percentage']);
        $preferences['location'] = 'Kuala Lumpur';
        $result = $service->match($this->property(), $preferences);
        $this->assertSame(2, $result['selected_count']);
        $this->assertSame(50.0, $result['match_percentage']);
        $this->assertFalse($result['breakdown']['location']['matched']);
    }

    public static function locations(): array
    {
        return [
            'case whitespace' => ['city', '  SUBANG   JAYA  ', true],
            'punctuation' => ['location', 'jalan ss15 / 4', true],
            'city state phrase' => ['location', 'Subang Jaya, Selangor', true],
            'state' => ['location', 'SELANGOR', true],
            'full word' => ['city', 'Subang', true],
            'partial city word' => ['city', 'bang', false],
            'partial state word' => ['location', 'lang', false],
            'different street number' => ['location', 'SS15/40', false],
            'partial street number' => ['location', 'SS1', false],
            'not a regex' => ['location', '%_', false],
            'city filter does not search street' => ['city', 'Jalan', false],
            'unknown abbreviation' => ['location', 'SJ', false],
        ];
    }

    #[DataProvider('locations')]
    public function test_location_normalization_respects_word_and_phrase_boundaries(string $key, string $value, bool $matched): void
    {
        $result = (new PropertyMatchingService)->match($this->property(), [$key => $value]);

        $this->assertSame(1, $result['selected_count']);
        $this->assertSame($matched, $result['breakdown']['location']['matched']);
    }

    public static function budgets(): array
    {
        return ['exact range' => [['min_rent' => '800.50', 'max_rent' => '800.50'], true],
            'minimum only boundary' => [['min_rent' => 800.5], true], 'maximum only boundary' => [['max_rent' => '800.50'], true],
            'one cent too low' => [['max_rent' => '800.49'], false], 'one cent too high' => [['min_rent' => '800.51'], false],
            'zero minimum explicitly selected' => [['min_rent' => 0], true], 'zero maximum explicitly selected' => [['max_rent' => '0'], false],
            'leading zeros' => [['min_rent' => '00000800.50'], true]];
    }

    #[DataProvider('budgets')]
    public function test_budget_is_inclusive_and_compares_exact_cents(array $preferences, bool $matched): void
    {
        $result = (new PropertyMatchingService)->match($this->property(), $preferences);

        $this->assertSame(1, $result['selected_count']);
        $this->assertSame($matched, $result['breakdown']['budget']['matched']);
    }

    public static function genders(): array
    {
        return ['same' => ['female', 'female', true], 'different' => ['male', 'female', false],
            'unrestricted property' => ['any', 'female', true], 'unrestricted selection' => ['male', 'any', true],
            'case normalization' => [' FEMALE ', 'female', true], 'null unknown' => [null, 'female', false],
            'null with unrestricted selection' => [null, 'any', false], 'unrecognized' => ['unknown', 'female', false]];
    }

    #[DataProvider('genders')]
    public function test_gender_compatibility_uses_only_explicit_known_values(?string $offered, string $wanted, bool $matched): void
    {
        $result = (new PropertyMatchingService)->match($this->property([], ['preferred_gender' => $offered]), ['preferred_gender' => $wanted]);

        $this->assertSame($matched, $result['breakdown']['gender']['matched']);
    }

    public static function occupations(): array
    {
        return ['student' => ['Student', true, false], 'professional' => ['professional', false, true],
            'working adult' => [' Working_adult ', false, true], 'both' => ['student_or_professional', true, true],
            'unrestricted' => ['any', true, true], 'missing' => [null, false, false],
            'unknown' => ['unknown', false, false], 'negative free text' => ['No students or professionals', false, false]];
    }

    #[DataProvider('occupations')]
    public function test_occupations_are_explicit_and_each_selected_group_counts_once(?string $occupation, bool $student, bool $working): void
    {
        $result = (new PropertyMatchingService)->match($this->property([], ['preferred_occupation' => $occupation]), ['student_friendly' => 1, 'working_adult_friendly' => '1']);

        $this->assertSame(2, $result['selected_count']);
        $this->assertSame($student, $result['breakdown']['student_friendly']['matched']);
        $this->assertSame($working, $result['breakdown']['working_adult_friendly']['matched']);
    }

    public function test_missing_rules_keep_selected_criteria_in_denominator(): void
    {
        $preferences = $this->preferences();
        unset($preferences['city'], $preferences['min_rent'], $preferences['max_rent']);

        $result = (new PropertyMatchingService)->match($this->property([], null), $preferences);

        $this->assertSame(6, $result['selected_count']);
        $this->assertSame(0, $result['matched_count']);
        $this->assertSame(0.0, $result['match_percentage']);
        foreach ($result['breakdown'] as $criterion) {
            $this->assertFalse($criterion['matched']);
            $this->assertNotEmpty($criterion['reason']);
        }
    }

    public static function unknownBooleans(): array
    {
        return ['null' => [null], 'unknown text' => ['unknown'], 'other integer' => [2], 'empty' => ['']];
    }

    #[DataProvider('unknownBooleans')]
    public function test_unknown_raw_boolean_values_never_become_matches_through_eloquent_casting(mixed $value): void
    {
        $property = $this->property([], ['smoking_allowed' => $value, 'pets_allowed' => $value, 'quiet_environment' => $value]);

        $result = (new PropertyMatchingService)->match($property, ['non_smoking' => 1, 'pet_friendly' => 1, 'quiet_environment' => 1]);

        $this->assertSame(3, $result['selected_count']);
        $this->assertSame(0, $result['matched_count']);
    }

    public function test_quietness_is_not_inferred_from_description_or_additional_rules(): void
    {
        $property = $this->property(['description' => 'Very quiet home.'], ['quiet_environment' => null, 'additional_rules' => 'Quiet hours after 10 pm.']);

        $result = (new PropertyMatchingService)->match($property, ['quiet_environment' => true]);

        $this->assertSame(0.0, $result['match_percentage']);
    }

    public function test_absent_rule_attributes_do_not_supply_implicit_matches(): void
    {
        $property = $this->property();
        $property->setRelation('rules', new PropertyRule);
        $preferences = $this->preferences();
        unset($preferences['city'], $preferences['min_rent'], $preferences['max_rent']);

        $result = (new PropertyMatchingService)->match($property, $preferences);

        $this->assertSame(6, $result['selected_count']);
        $this->assertSame(0, $result['matched_count']);
    }

    public function test_missing_location_and_rent_remain_selected_but_unmatched(): void
    {
        $property = $this->property(['city' => null, 'state' => null, 'address' => null, 'monthly_rent' => null]);

        $result = (new PropertyMatchingService)->match($property, ['location' => 'Subang Jaya', 'min_rent' => 0]);

        $this->assertSame(2, $result['selected_count']);
        $this->assertSame(0, $result['matched_count']);
        $this->assertSame(0.0, $result['match_percentage']);
    }

    public function test_location_and_budget_only_do_not_load_unselected_property_rules(): void
    {
        $property = $this->property();
        $property->unsetRelation('rules');

        $result = (new PropertyMatchingService)->match($property, ['city' => 'Subang Jaya', 'max_rent' => '900.00']);

        $this->assertSame(100.0, $result['match_percentage']);
        $this->assertFalse($property->relationLoaded('rules'));
    }

    public function test_rounds_fractional_percentage_to_two_decimals_and_explains_both_outcomes(): void
    {
        $result = (new PropertyMatchingService)->match($this->property([], ['pets_allowed' => false]), ['non_smoking' => true, 'pet_friendly' => true, 'quiet_environment' => true]);

        $this->assertSame(66.67, $result['match_percentage']);
        $this->assertSame(2, $result['matched_count']);
        $this->assertTrue($result['breakdown']['non_smoking']['matched']);
        $this->assertFalse($result['breakdown']['pet_friendly']['matched']);
        $this->assertNotEmpty($result['breakdown']['pet_friendly']['reason']);
    }

    public function test_does_not_modify_models_liveability_or_store_a_match_attribute(): void
    {
        $property = $this->property();
        $original = $property->getAttributes();
        $originalRules = $property->rules->getAttributes();
        $service = new PropertyMatchingService;

        $first = $service->match($property, $this->preferences());
        $second = $service->match($property, ['location' => 'Kuala Lumpur']);

        $this->assertSame(100.0, $first['match_percentage']);
        $this->assertSame(0.0, $second['match_percentage']);
        $this->assertSame('79.40', $property->liveability_score);
        $this->assertSame($original, $property->getAttributes());
        $this->assertSame($originalRules, $property->rules->getAttributes());
        $this->assertArrayNotHasKey('match_percentage', $property->getAttributes());
    }
}
