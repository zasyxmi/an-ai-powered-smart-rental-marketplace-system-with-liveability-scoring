<?php

namespace App\Services;

use App\Models\LiveabilityScore;
use App\Models\NearbyFacility;
use App\Models\Property;

class LiveabilityScoreService
{
    public const VERSION = 'nearest-distance-v1';

    public const WEIGHTS = ['transportation' => 30, 'healthcare' => 20, 'education' => 20, 'shopping' => 15, 'safety' => 15];

    public const COLUMNS = ['transportation' => 'transport_score', 'healthcare' => 'healthcare_score',
        'education' => 'education_score', 'shopping' => 'shopping_score', 'safety' => 'safety_score'];

    /**
     * Eager-load liveabilityScoreRecord and officialNearbyFacilities before summarizing collections.
     * Stored mock records and invalidated detection attempts never establish official distances.
     *
     * @return array{overall_score: ?float, categories: array<string, array{score: ?int, status: string, distance_meters: ?float}>}
     */
    public function summary(Property $property): array
    {
        $categories = array_fill_keys(array_keys(self::WEIGHTS), ['score' => null, 'status' => 'unavailable', 'distance_meters' => null]);
        $record = $property->liveabilityScoreRecord;
        if (! $record || $record->calculation_version !== self::VERSION || $record->calculated_at === null
            || ! (new DistanceCalculationService)->validCoordinates($property->latitude, $property->longitude)) {
            return ['overall_score' => null, 'categories' => $categories];
        }
        $origin = $record->calculation_details['origin'] ?? null;
        if ($origin !== null && (! is_array($origin)
            || ! (new DistanceCalculationService)->validCoordinates($origin['latitude'] ?? null, $origin['longitude'] ?? null)
            || (float) $origin['latitude'] !== (float) $property->latitude
            || (float) $origin['longitude'] !== (float) $property->longitude)) {
            return ['overall_score' => null, 'categories' => $categories];
        }
        $groups = $property->officialNearbyFacilities->groupBy('category');
        $results = [];
        foreach (self::WEIGHTS as $category => $weight) {
            $status = $record->calculation_details['category_statuses'][$category] ?? null;
            $results[$category] = ['status' => in_array($status, ['available', 'none_within_radius'], true) ? 'success' : 'failed',
                'places' => ($groups->get($category) ?? collect())->map(fn (NearbyFacility $facility): array => ['distance_meters' => $facility->getRawOriginal('distance_meters')])->all()];
        }
        $calculation = $this->calculate($results, (float) ($record->calculation_details['radius_meters'] ?? 0));
        foreach (self::WEIGHTS as $category => $weight) {
            $score = $calculation['category_scores'][$category];
            $status = $calculation['category_statuses'][$category];
            if ($status !== ($record->calculation_details['category_statuses'][$category] ?? null)) {
                $score = null;
                $status = 'unavailable';
            }
            $distances = array_column($results[$category]['places'], 'distance_meters');
            $categories[$category] = ['score' => $score, 'status' => $status,
                'distance_meters' => $score !== null && $distances !== [] ? (float) min($distances) : null];
        }
        $overall = $calculation['overall_score'];
        if (in_array(null, array_column($categories, 'score'), true) || $overall === null || $record->overall_score === null
            || $property->liveability_score === null || (float) $record->overall_score !== $overall || (float) $property->liveability_score !== $overall) {
            $overall = null;
        }

        return ['overall_score' => $overall, 'categories' => $categories];
    }

    public function pointsForDistance(mixed $distance): ?int
    {
        if (! is_numeric($distance) || ! is_finite((float) $distance) || (float) $distance < 0) {
            return null;
        }

        return match (true) {
            $distance <= 500 => 100,
            $distance <= 1000 => 80,
            $distance <= 2000 => 60,
            $distance <= 3000 => 40,
            $distance <= 5000 => 20,
            default => 0,
        };
    }

    /**
     * Only this detection's results establish coverage; stored facilities may be stale or mock data.
     *
     * @param  array<string, array{status: string, places: list<array<string, mixed>>}>  $results
     * @return array{overall_score: ?float, category_scores: array<string, ?int>, category_statuses: array<string, string>}
     */
    public function calculate(array $results, float $radius = 5000): array
    {
        $scores = [];
        $statuses = [];
        foreach (self::WEIGHTS as $category => $weight) {
            $scores[$category] = null;
            $result = $results[$category] ?? null;
            if ($result === null || ($result['status'] ?? null) !== 'success') {
                $statuses[$category] = $result === null ? 'incomplete' : 'failed';

                continue;
            }
            $places = $result['places'] ?? null;
            if (! is_array($places)) {
                $statuses[$category] = 'incomplete';

                continue;
            }
            $distances = array_column($places, 'distance_meters');
            if (count($distances) !== count($places) || array_filter($distances, fn (mixed $distance): bool => $this->pointsForDistance($distance) === null)) {
                $statuses[$category] = 'missing_distance';

                continue;
            }
            $nearest = $distances === [] ? null : min($distances);
            if (($nearest === null || $nearest > 5000) && (! is_finite($radius) || $radius < 5000)) {
                $statuses[$category] = 'incomplete';

                continue;
            }
            $scores[$category] = $nearest === null ? 0 : $this->pointsForDistance($nearest);
            $statuses[$category] = $nearest === null || $nearest > 5000 ? 'none_within_radius' : 'available';
        }
        $overall = null;
        if (! in_array(null, $scores, true)) {
            $overall = 0.0;
            foreach (self::WEIGHTS as $category => $weight) {
                $overall += $scores[$category] * $weight / 100;
            }
            $overall = round($overall, 2);
        }

        return ['overall_score' => $overall, 'category_scores' => $scores, 'category_statuses' => $statuses];
    }

    /**
     * Called inside the detection transaction while the property row is locked.
     *
     * @param  array<string, array{status: string, places: list<array<string, mixed>>}>  $results
     */
    public function saveForProperty(Property $property, array $results, float $radius): void
    {
        $calculation = $this->calculate($results, $radius);
        $record = $property->liveabilityScoreRecord()->first() ?? new LiveabilityScore;
        $data = ['property_id' => $property->id, 'overall_score' => $calculation['overall_score'],
            'category_scores' => $calculation['category_scores'], 'calculation_version' => self::VERSION,
            'calculation_details' => ['weights_percent' => self::WEIGHTS, 'category_statuses' => $calculation['category_statuses'],
                'radius_meters' => $radius, 'method' => 'nearest_haversine_distance',
                'origin' => $property->only(['latitude', 'longitude'])], 'calculated_at' => now()];
        foreach (self::COLUMNS as $category => $column) {
            $data[$column] = $calculation['category_scores'][$category];
        }
        $record->forceFill($data)->save();
        $property->liveability_score = $calculation['overall_score'];
        if ($property->isDirty('liveability_score')) {
            $property->save();
        }
        $property->unsetRelation('liveabilityScoreRecord');
    }
}
