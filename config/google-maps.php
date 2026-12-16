<?php

return [
    'browser_key' => env('GOOGLE_MAPS_BROWSER_KEY', ''),
    'map_id' => env('GOOGLE_MAPS_MAP_ID', 'DEMO_MAP_ID'),
    'server_key' => env('GOOGLE_MAPS_SERVER_KEY', ''),
    'exploration' => [
        'per_minute' => 3,
        'per_hour' => 20,
        'calls_per_minute' => 180,
        'calls_per_day' => 2000,
        'transportation' => [
            'bus_stops' => ['label' => 'Bus Stops', 'icon' => '🚏', 'types' => ['bus_stop']],
            'metro' => ['label' => 'LRT / MRT Stations', 'icon' => '🚇', 'types' => ['light_rail_station', 'subway_station']],
            'trains' => ['label' => 'KTM / Train Stations', 'icon' => '🚆', 'types' => ['train_station']],
            'bus_terminals' => ['label' => 'Bus Terminals', 'icon' => '🚌', 'types' => ['bus_station']],
            'monorail' => ['label' => 'Monorail Stations', 'icon' => '🚝', 'types' => ['light_rail_station', 'subway_station', 'train_station']],
        ],
        'categories' => [
            'restaurants' => ['label' => 'Restaurants', 'icon' => '🍽', 'types' => ['restaurant']],
            'transportation' => ['label' => 'Transportation', 'icon' => '🚌', 'types' => ['bus_stop', 'bus_station', 'train_station', 'subway_station', 'transit_station']],
            'healthcare' => ['label' => 'Healthcare', 'icon' => '🏥', 'types' => ['hospital', 'medical_clinic', 'pharmacy']],
            'education' => ['label' => 'Education', 'icon' => '🎓', 'types' => ['school', 'primary_school', 'secondary_school', 'university']],
            'shopping_malls' => ['label' => 'Shopping Malls', 'icon' => '🏬', 'types' => ['shopping_mall']],
            'supermarkets' => ['label' => 'Supermarkets', 'icon' => '🛒', 'types' => ['supermarket']],
            'convenience_stores' => ['label' => 'Convenience Stores', 'icon' => '🏪', 'types' => ['convenience_store']],
            'safety' => ['label' => 'Safety', 'icon' => '🛡', 'types' => ['police', 'fire_station']],
            'petrol_stations' => ['label' => 'Petrol Stations', 'icon' => '⛽', 'types' => ['gas_station']],
        ],
    ],
    'nearby' => [
        'radius' => 5000,
        'max_results' => 10,
        'categories' => [
            'transportation' => ['bus_stop', 'bus_station', 'train_station', 'subway_station', 'transit_station'],
            'healthcare' => ['hospital', 'medical_clinic', 'pharmacy'],
            'education' => ['school', 'primary_school', 'secondary_school', 'university'],
            'shopping' => ['supermarket', 'convenience_store', 'shopping_mall'],
            'safety' => ['police', 'fire_station'],
        ],
    ],
];
