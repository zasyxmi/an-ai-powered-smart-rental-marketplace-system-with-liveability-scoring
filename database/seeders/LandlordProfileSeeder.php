<?php

namespace Database\Seeders;

use App\Models\LandlordProfile;

class LandlordProfileSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        $companies = ['Faizal Student Homes (Demo)', 'Mei Ling Room Rentals (Demo)', 'Nair Urban Living (Demo)'];
        for ($index = 1; $index <= 3; $index++) {
            $user = $this->user('landlord'.$index.'@smart-rental.test');
            $this->saveFixture(LandlordProfile::class, ['user_id' => $user->id], [
                'company_name' => $companies[$index - 1], 'contact_phone' => $user->phone,
                'bio' => 'Development landlord profile for affordable Klang Valley rooms.',
            ]);
        }
    }
}
