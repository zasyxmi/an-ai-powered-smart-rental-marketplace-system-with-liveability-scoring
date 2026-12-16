<?php

namespace Database\Factories;

use App\Models\ChatThread;
use App\Models\RentalApplication;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChatThread>
 */
class ChatThreadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'rental_application_id' => RentalApplication::factory()->approved(),
            'opened_at' => now(),
            'status' => 'active',
        ];
    }
}
