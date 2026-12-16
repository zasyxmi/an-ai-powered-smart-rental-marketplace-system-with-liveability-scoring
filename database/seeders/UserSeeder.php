<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::accounts() as $email => $attributes) {
            $existing = User::where('email', $email)->first();
            $password = $existing && Hash::check(self::PASSWORD, $existing->password)
                ? $existing->password : Hash::make(self::PASSWORD);
            $this->saveFixture(User::class, ['email' => $email], [
                ...$attributes, 'password' => $password,
                'account_status' => 'active', 'email_verified_at' => '2026-09-01 09:00:00',
            ]);
        }
    }
}
