<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TransportationFacilityService
{
    /** @param list<string> $selected
     * @return array<string, list<string>>
     */
    public function searches(array $selected): array
    {
        $config = config('google-maps.exploration.transportation', []);
        Validator::make(['transportation' => $selected], [
            'transportation' => ['required', 'array', 'list', 'min:1', 'max:5'],
            'transportation.*' => ['required', 'string', 'distinct', Rule::in(array_keys($config))],
        ])->validate();
        $searches = [];
        foreach ($selected as $category) {
            foreach ($config[$category]['types'] as $type) {
                $searches['transport:'.$type] = [$type];
            }
        }

        return $searches;
    }

    /** @param array<string, array<string, mixed>> $results
     * @param  list<string>  $selected
     * @return array<string, mixed>
     */
    public function group(array $results, array $selected): array
    {
        $candidates = [];
        foreach ($results as $key => $result) {
            if (! str_starts_with($key, 'transport:')) {
                continue;
            }
            foreach ($result['places'] as $place) {
                if (isset($candidates[$place['id']])) {
                    $existing = $candidates[$place['id']];
                    $place['types'] = array_values(array_unique(array_merge($existing['types'], $place['types'])));
                    $place['vehicle_types'] = array_values(array_unique(array_merge($existing['vehicle_types'], $place['vehicle_types'])));
                    $place['primary_type'] ??= $existing['primary_type'];
                }
                $candidates[$place['id']] = $place;
            }
        }
        $groups = [];
        foreach ($selected as $category) {
            $keys = array_keys($this->searches([$category]));
            $failures = count(array_filter($keys, fn (string $key): bool => ($results[$key]['status'] ?? 'failed') === 'failed'));
            $errors = array_unique(array_filter(array_map(fn (string $key): ?string => $results[$key]['error'] ?? null, $keys)));
            $groups[$category] = ['status' => $failures === 0 ? 'success' : ($failures === count($keys) ? 'failed' : 'partial'),
                'error' => $failures ? 'Some targeted transportation searches failed. Results may be incomplete. '.implode(' ', $errors) : null, 'places' => []];
        }
        foreach ($candidates as $place) {
            foreach (['monorail', 'metro', 'trains', 'bus_terminals', 'bus_stops'] as $category) {
                if (isset($groups[$category]) && $this->matches($place, $category)) {
                    $place['type_label'] = match ($category) {
                        'bus_stops' => 'Bus stop', 'bus_terminals' => 'Bus station / terminal',
                        'metro' => 'Light rail / metro station', 'trains' => 'Train station (KTM operator not verified)',
                        'monorail' => 'Monorail station (verified transit mode)',
                    };
                    $groups[$category]['places'][] = $place;
                    break;
                }
            }
        }
        foreach ($groups as &$group) {
            usort($group['places'], fn (array $a, array $b): int => ($a['distance_meters'] ?? INF) <=> ($b['distance_meters'] ?? INF) ?: strcmp($a['id'], $b['id']));
            $group['places'] = array_slice($group['places'], 0, (int) config('google-maps.nearby.max_results', 10));
        }
        unset($group);
        $places = array_merge(...array_column($groups, 'places'));
        $failed = count(array_filter($groups, fn (array $group): bool => $group['status'] !== 'success'));

        return ['status' => $failed === 0 ? 'success' : (count(array_filter($groups, fn (array $group): bool => $group['status'] === 'failed')) === count($groups) ? 'failed' : 'partial'),
            'error' => null, 'places' => $places, 'subcategories' => $groups];
    }

    /** @param array<string, mixed> $place */
    private function matches(array $place, string $category): bool
    {
        $types = $place['types'];
        $primary = $place['primary_type'];
        $modes = $place['vehicle_types'];
        $rail = (bool) array_intersect($types, ['light_rail_station', 'subway_station', 'train_station']);
        if ($primary !== null && ! in_array($primary, ['bus_stop', 'bus_station', 'light_rail_station', 'subway_station', 'train_station', 'transit_station'], true)) {
            return false;
        }
        $metro = array_intersect($modes, ['METRO_RAIL', 'SUBWAY']);
        $train = array_intersect($modes, ['RAIL', 'HEAVY_RAIL', 'COMMUTER_TRAIN', 'HIGH_SPEED_TRAIN', 'LONG_DISTANCE_TRAIN']);

        return match ($category) {
            'monorail' => $rail && in_array('MONORAIL', $modes, true),
            'metro' => $rail && ($metro || ($modes === [] && array_intersect($types, ['light_rail_station', 'subway_station']))),
            'trains' => $rail && ($train || ($modes === [] && in_array('train_station', $types, true) && ! array_intersect($types, ['light_rail_station', 'subway_station']))),
            'bus_terminals' => in_array('bus_station', $types, true) && ($primary === 'bus_station' || ($primary === null && ! $rail)),
            'bus_stops' => in_array('bus_stop', $types, true) && ($primary === 'bus_stop' || ($primary === null && ! $rail && ! in_array('bus_station', $types, true))),
            default => false,
        };
    }
}
