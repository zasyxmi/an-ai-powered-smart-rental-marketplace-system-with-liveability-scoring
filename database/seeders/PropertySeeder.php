<?php

namespace Database\Seeders;

use App\Models\Property;

class PropertySeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::listings() as $code => $listing) {
            $landlord = $this->user('landlord'.$listing['landlord'].'@smart-rental.test')->landlordProfile;
            $this->saveFixture(Property::class, ['landlord_profile_id' => $landlord->id, 'title' => $listing['title']], [
                'description' => '[DEV '.$code.'] Furnished rental room with shared kitchen, Wi-Fi and laundry access. All listing details, coordinates, nearby facilities and liveability scores are illustrative mock development data, not verified through Google Maps.',
                'property_type' => 'room', 'address' => $listing['address'],
                'city' => $listing['city'], 'state' => $listing['state'], 'postcode' => $listing['postcode'],
                'latitude' => $listing['latitude'], 'longitude' => $listing['longitude'],
                'monthly_rent' => $listing['monthly_rent'],
                'platform_fee' => round($listing['monthly_rent'] * 0.03, 2),
                'deposit_amount' => $listing['monthly_rent'], 'bedrooms' => 3, 'bathrooms' => 2,
                'floor_area_sqft' => 1100, 'furnishing' => 'fully_furnished',
                'amenities' => ['wifi', 'washing_machine', 'shared_kitchen', 'study_desk'],
                'available_from' => '2026-11-01', 'total_slots' => $listing['total_slots'], 'status' => 'active',
            ]);
        }
    }
}
