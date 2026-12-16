<?php

namespace App\Services;

use App\Models\Property;
use Illuminate\Validation\ValidationException;

class PropertyMatchingService
{
    public const FACILITY_PREFERENCES = ['max_transportation_distance' => 'Transportation', 'max_healthcare_distance' => 'Healthcare',
        'max_education_distance' => 'Education', 'max_shopping_distance' => 'Shopping', 'max_safety_distance' => 'Safety'];

    public function __construct(private LiveabilityScoreService $scores = new LiveabilityScoreService) {}

    /**
     * Accepts validated BrowsePropertiesRequest filters. Eager-load rules when scoring collections.
     * City and location form one category; both must match when both are selected.
     * Keyword, property type, availability, sorting and pagination are not scored preferences.
     *
     * @param  array{city?: ?string, location?: ?string, min_rent?: int|float|string|null, max_rent?: int|float|string|null, preferred_gender?: ?string, non_smoking?: bool|int|string|null, pet_friendly?: bool|int|string|null, student_friendly?: bool|int|string|null, working_adult_friendly?: bool|int|string|null, quiet_environment?: bool|int|string|null}  $preferences
     * @return array{matched_count: int, selected_count: int, match_percentage: ?float, breakdown: array<string, array{matched: ?bool, reason: string}>}
     */
    public function match(Property $property, array $preferences): array
    {
        $breakdown = [];
        if ($this->selected($preferences, 'city') || $this->selected($preferences, 'location')) {
            $cityMatches = ! $this->selected($preferences, 'city') || $this->containsLocation($property->city, $preferences['city']);
            $locationMatches = ! $this->selected($preferences, 'location') || $this->containsLocation(
                implode(' ', [$property->address ?? '', $property->city ?? '', $property->state ?? '']), $preferences['location']);
            $breakdown['location'] = $this->criterion($cityMatches && $locationMatches, 'Location');
        }
        if ($this->selected($preferences, 'min_rent') || $this->selected($preferences, 'max_rent')) {
            $breakdown['budget'] = $this->criterion($this->withinBudget($property, $preferences), 'Budget');
        }

        $flags = ['non_smoking' => ['smoking_allowed', false], 'pet_friendly' => ['pets_allowed', true], 'quiet_environment' => ['quiet_environment', true]];
        $needsRules = $this->selected($preferences, 'preferred_gender');
        foreach (['non_smoking', 'pet_friendly', 'student_friendly', 'working_adult_friendly', 'quiet_environment'] as $key) {
            $needsRules = $needsRules || $this->enabled($preferences[$key] ?? null);
        }
        $rules = $needsRules ? $property->rules : null;

        if ($this->selected($preferences, 'preferred_gender')) {
            $wanted = $this->normalize($preferences['preferred_gender']);
            $offered = $this->normalize($rules?->preferred_gender);
            $known = ['female', 'male', 'any'];
            $matches = in_array($wanted, $known, true) && in_array($offered, $known, true)
                && ($wanted === 'any' || $offered === 'any' || $wanted === $offered);
            $breakdown['gender'] = $this->criterion($matches, 'Gender preference');
        }
        foreach ($flags as $key => [$column, $expected]) {
            if ($this->enabled($preferences[$key] ?? null)) {
                $value = $rules?->getAttributes()[$column] ?? null;
                $matches = in_array($value, $expected ? [true, 1, '1'] : [false, 0, '0'], true);
                $breakdown[$key] = $this->criterion($matches, ucfirst(str_replace('_', ' ', $key)));
            }
        }
        $occupation = $this->normalize($rules?->preferred_occupation);
        foreach (['student_friendly' => ['student', 'student or professional', 'any'],
            'working_adult_friendly' => ['professional', 'working adult', 'student or professional', 'any']] as $key => $allowed) {
            if ($this->enabled($preferences[$key] ?? null)) {
                $breakdown[$key] = $this->criterion(in_array($occupation, $allowed, true), ucfirst(str_replace('_', ' ', $key)));
            }
        }

        $facilitySummary = null;
        foreach (self::FACILITY_PREFERENCES as $key => $label) {
            if (! $this->selected($preferences, $key)) {
                continue;
            }
            $facilitySummary ??= $this->scores->summary($property);
            $category = substr($key, 4, -9);
            $facility = $facilitySummary['categories'][$category];
            $distance = $facility['distance_meters'];
            $bound = $preferences[$key];
            $known = $facility['score'] !== null && is_numeric($bound) && (float) $bound >= 1 && (float) $bound <= 5000;
            $matched = $known ? ($distance !== null && $distance <= (float) $bound) : null;
            $reason = ! $known ? 'Official facility data is missing, incomplete or outdated.'
                : ($facility['status'] === 'none_within_radius' ? 'No facility within 5,000 m after successful detection.'
                    : 'Nearest facility: '.number_format($distance, 2).' m; your maximum: '.number_format((float) $bound).' m (straight-line).');
            $breakdown[$key] = ['matched' => $matched, 'reason' => $reason];
        }

        $selected = count($breakdown);
        $matched = count(array_filter($breakdown, fn (array $criterion): bool => $criterion['matched'] === true));

        return ['matched_count' => $matched, 'selected_count' => $selected,
            'match_percentage' => $selected === 0 || in_array(null, array_column($breakdown, 'matched'), true) ? null : round($matched / $selected * 100, 2), 'breakdown' => $breakdown];
    }

    /** @param array<string, mixed> $preferences */
    private function selected(array $preferences, string $key): bool
    {
        return isset($preferences[$key]) && trim((string) $preferences[$key]) !== '';
    }

    private function enabled(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }

    private function normalize(?string $value): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($value ?? '')) ?? '');
    }

    private function containsLocation(?string $actual, string $wanted): bool
    {
        $needle = $this->normalize($wanted);

        return $needle !== '' && str_contains(' '.$this->normalize($actual).' ', ' '.$needle.' ');
    }

    /** @param array<string, mixed> $preferences */
    private function withinBudget(Property $property, array $preferences): bool
    {
        $rent = $this->cents($property->monthly_rent);
        if ($rent !== null && $property->pricing_type === 'per_pax') {
            try {
                $quote = (new RentalPricingService)->calculate('per_pax', $property->monthly_rent, (int) ($preferences['occupants'] ?? 1), 1);
                $rent = $this->cents($quote['monthly_rent']);
            } catch (ValidationException) {
                return false;
            }
        }
        if ($rent === null) {
            return false;
        }
        foreach (['min_rent', 'max_rent'] as $key) {
            if ($this->selected($preferences, $key)) {
                $bound = $this->cents($preferences[$key]);
                if ($bound === null || ($key === 'min_rent' && $rent < $bound) || ($key === 'max_rent' && $rent > $bound)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function cents(int|float|string|null $value): ?int
    {
        if ($value === null || preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/D', (string) $value, $parts) !== 1) {
            return null;
        }
        $whole = ltrim($parts[1], '0');
        if (strlen($whole) > 8) {
            return null;
        }

        return (int) $whole * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    /** @return array{matched: bool, reason: string} */
    private function criterion(bool $matched, string $label): array
    {
        return ['matched' => $matched, 'reason' => $matched ? $label.' matches the selected preference.' : $label.' is incompatible, missing or not explicitly declared.'];
    }
}
