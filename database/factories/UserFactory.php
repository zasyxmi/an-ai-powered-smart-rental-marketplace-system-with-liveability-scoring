<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->randomElement(['Nur Aisyah Rahman', 'Ahmad Faizal Hassan', 'Tan Wei Jian', 'Priya Devi Selvam', 'Mohamad Danish Azmi', 'Lim Mei Ling']),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'role' => 'tenant',
            'account_status' => 'active',
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function tenant(): static
    {
        return $this->state(fn (array $attributes): array => ['role' => 'tenant']);
    }

    public function landlord(): static
    {
        return $this->state(fn (array $attributes): array => ['role' => 'landlord']);
    }

    public function admin(): static
    {
        return $this->state(fn (array $attributes): array => ['role' => 'admin']);
    }
}
