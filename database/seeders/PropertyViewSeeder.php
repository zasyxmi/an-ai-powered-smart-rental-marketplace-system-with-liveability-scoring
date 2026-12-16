<?php

namespace Database\Seeders;

use App\Models\PropertyView;

class PropertyViewSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::listings() as $code => $listing) {
            $property = $this->property($code);
            foreach (['tenant', 'guest'] as $index => $visitor) {
                $this->saveFixture(PropertyView::class, ['property_id' => $property->id, 'session_id' => 'dev-'.$code.'-'.$visitor], [
                    'user_id' => $visitor === 'tenant' ? $this->user('tenant1@smart-rental.test')->id : null,
                    'ip_address' => '192.0.2.'.($index + 1), 'user_agent' => 'SmartRental Development Fixture',
                    'viewed_at' => '2026-09-12 10:0'.$index.':00',
                ]);
            }
            $property->forceFill(['view_count' => $property->views()->count()])->save();
        }
    }
}
