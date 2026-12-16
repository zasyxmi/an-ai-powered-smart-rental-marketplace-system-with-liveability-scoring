<?php

return [
    'enabled' => env('GOOGLE_MAPS_GROUNDING_ENABLED', true),
    'api_key' => env('GOOGLE_MAPS_GROUNDING_API_KEY'),
    'base_url' => env('GOOGLE_MAPS_GROUNDING_BASE_URL', 'https://mapstools.googleapis.com/v1'),
    'timeout' => env('GOOGLE_MAPS_GROUNDING_TIMEOUT', 30),
    'max_results' => env('GOOGLE_MAPS_GROUNDING_MAX_RESULTS', 5),
    'radius_meters' => env('GOOGLE_MAPS_GROUNDING_RADIUS_METERS', 5000),
    'region' => env('GOOGLE_MAPS_GROUNDING_REGION', 'MY'),
    'language' => env('GOOGLE_MAPS_GROUNDING_LANGUAGE', 'en'),
    'categories' => [
        'restaurants' => 'Restaurants near this location',
        'transportation' => 'Public transport stations and bus stops near this location',
        'healthcare' => 'Clinics and hospitals near this location',
        'education' => 'Schools and universities near this location',
        'shopping_malls' => 'Shopping malls near this location',
        'supermarkets' => 'Supermarkets near this location',
        'convenience_stores' => 'Convenience stores near this location',
        'safety' => 'Police and fire stations near this location',
        'petrol_stations' => 'Petrol stations near this location',
        'transport:bus_stops' => 'Bus stops near this location',
        'transport:metro' => 'LRT and MRT stations near this location',
        'transport:trains' => 'KTM and train stations near this location',
        'transport:bus_terminals' => 'Bus terminals near this location',
        'transport:monorail' => 'Monorail stations near this location',
    ],
    // Deliberately limited to verified supported languages needed by this marketplace.
    'supported_languages' => ['en', 'ms', 'zh-CN', 'zh-TW', 'ta'],
];
