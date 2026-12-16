<?php

namespace App\Services\AI;

use App\Models\Property;
use Illuminate\Support\Facades\Schema;

class StoredFacilityContextProvider
{
    public const LIMIT = 50;

    /** @return array<string, mixed> */
    public function retrieve(Property $property, bool $staleLocation): array
    {
        $allowed = ['id', 'property_id', 'category', 'name', 'facility_name', 'distance_meters', 'google_place_id', 'source', 'last_synced_at', 'updated_at'];
        $columns = array_values(array_intersect($allowed, Schema::getColumnListing('nearby_facilities')));
        $records = $property->nearbyFacilities()->select($columns)->orderBy('category')->orderBy('id')->limit(self::LIMIT + 1)->get();
        $items = [];
        foreach ($records->take(self::LIMIT) as $record) {
            $raw = $record->getAttributes();
            $google = ! empty($raw['google_place_id']);
            $distance = $raw['distance_meters'] ?? null;
            $valid = is_numeric($distance) && is_finite((float) $distance) && (float) $distance >= 0;
            $items[] = [
                'category' => $this->text($raw['category'] ?? null, 50),
                'name' => $this->text($raw['name'] ?? $raw['facility_name'] ?? null, 255),
                'types' => null,
                'distance_meters' => $valid && ! $staleLocation ? (float) $distance : null,
                'distance_method' => $google ? 'straight_line_haversine' : 'unknown',
                'source_provider' => $google ? 'google_places' : 'unknown',
                'source_reference' => $google ? $this->text($raw['google_place_id'], 255) : null,
                'retrieved_at' => $raw['last_synced_at'] ?? null,
                'record_updated_at' => $record->updated_at?->toIso8601String(),
                'freshness' => $staleLocation ? 'stale_location' : 'unverified',
                'status' => $staleLocation ? 'stale_location' : ($valid ? 'recorded_unverified' : 'missing_distance'),
                'llm_export_eligible' => false,
                'exclusion_reason' => $google ? 'third_party_permission_not_established' : 'unknown_provenance',
            ];
        }

        return [
            'status' => $items === [] ? 'not_recorded_not_proof_of_absence' : 'stored_records_unverified',
            'items' => $items,
            'truncated' => $records->count() > self::LIMIT,
            'limit' => self::LIMIT,
            'supported_categories' => array_values(array_unique(array_merge(array_keys(config('google-maps.nearby.categories', [])), array_keys(config('google-maps.exploration.categories', []))))),
            'transportation_subcategories' => array_keys(config('google-maps.exploration.transportation', [])),
            'llm_export_eligible' => false,
        ];
    }

    private function text(mixed $value, int $limit): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(strip_tags($value), 0, $limit) : null;
    }
}
