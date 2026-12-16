<?php

namespace Database\Seeders;

use App\Models\OtpVerification;
use Illuminate\Support\Str;

class OtpVerificationSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::accounts() as $email => $account) {
            if ($account['role'] === 'admin') {
                continue;
            }
            $user = $this->user($email);
            $this->saveFixture(OtpVerification::class, ['user_id' => $user->id, 'expires_at' => '2026-09-01 09:10:00'], [
                'otp_hash' => Str::random(32), 'verified_at' => '2026-09-01 09:00:00', 'attempts' => 1,
                'created_at' => '2026-09-01 08:59:00',
            ]);
        }
    }
}
