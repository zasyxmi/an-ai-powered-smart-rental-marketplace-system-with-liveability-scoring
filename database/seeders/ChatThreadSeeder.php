<?php

namespace Database\Seeders;

use App\Models\ChatThread;

class ChatThreadSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::applications() as $code => $fixture) {
            if ($fixture['status'] !== 'approved') {
                continue;
            }
            $this->saveFixture(ChatThread::class, ['rental_application_id' => $this->application($code)->id], [
                'status' => 'active', 'opened_at' => '2026-09-20 10:00:00', 'closed_at' => null,
            ]);
        }
    }
}
