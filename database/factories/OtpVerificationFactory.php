<?php

namespace Database\Factories;

use App\Models\OtpVerification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<OtpVerification>
 */
class OtpVerificationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->unverified(),
            'otp_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ];
    }

    public function verified(): static
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => User::factory(),
            'verified_at' => now()->subDay(),
            'expires_at' => now()->subDay()->addMinutes(10),
            'attempts' => 1,
        ]);
    }
}
