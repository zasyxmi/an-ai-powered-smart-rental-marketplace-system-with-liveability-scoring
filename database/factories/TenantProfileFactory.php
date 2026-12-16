<?php

namespace Database\Factories;

use App\Models\TenantProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TenantProfile>
 */
class TenantProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->tenant(),
            'preferences' => [],
            'date_of_birth' => '2002-05-15',
            'occupation' => 'student',
            'institution' => 'UiTM Shah Alam',
            'bio' => 'Development tenant seeking a quiet room with convenient transport.',
            'preferred_budget_min' => '450.00',
            'preferred_budget_max' => '950.00',
            'preferred_city' => 'Shah Alam',
            'preferred_move_in_date' => '2026-11-01',
        ];
    }
}
