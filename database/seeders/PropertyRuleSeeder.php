<?php

namespace Database\Seeders;

use App\Models\PropertyRule;

class PropertyRuleSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::listings() as $code => $listing) {
            $property = $this->property($code);
            $this->saveFixture(PropertyRule::class, ['property_id' => $property->id], [
                'preferred_gender' => $code === 'SJ-01' ? 'female' : null,
                'preferred_occupation' => 'student_or_professional',
                'smoking_allowed' => false, 'pets_allowed' => false, 'visitors_allowed' => true,
                'cooking_allowed' => true, 'minimum_stay_months' => 6,
                'additional_rules' => 'Quiet hours 10pm to 7am. Keep shared spaces clean. Overnight visitors require landlord approval.',
            ]);
        }
    }
}
