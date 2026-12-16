<?php

namespace Database\Seeders;

use App\Models\TenantProfile;

class TenantProfileSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        $institutions = ['UiTM Shah Alam', 'Taylor\'s University', 'Universiti Malaya', 'Management and Science University', 'Sunway University', 'UiTM Shah Alam', 'Universiti Malaya', 'Universiti Kuala Lumpur'];
        for ($index = 1; $index <= 8; $index++) {
            $user = $this->user('tenant'.$index.'@smart-rental.test');
            $this->saveFixture(TenantProfile::class, ['user_id' => $user->id], [
                'date_of_birth' => sprintf('2002-0%d-15', $index),
                'gender' => $index % 2 === 0 ? 'female' : 'male',
                'occupation' => $index <= 6 ? 'student' : 'young professional',
                'institution' => $institutions[$index - 1],
                'bio' => 'Development sample: tidy Malaysian tenant seeking convenient transport and a quiet study space.',
                'preferred_budget_min' => 450, 'preferred_budget_max' => 950,
                'preferred_city' => ['Shah Alam', 'Subang Jaya', 'Petaling Jaya', 'Kuala Lumpur'][($index - 1) % 4],
                'preferred_move_in_date' => '2026-11-01',
                'preferences' => ['wifi' => true, 'cooking_allowed' => true, 'smoking_allowed' => false, 'transport_priority' => 'high'],
                'emergency_contact_name' => 'Development emergency contact '.$index,
                'emergency_contact_phone' => '010000002'.$index,
            ]);
        }
    }
}
