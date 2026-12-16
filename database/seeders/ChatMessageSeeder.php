<?php

namespace Database\Seeders;

use App\Models\ChatMessage;

class ChatMessageSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::applications() as $code => $fixture) {
            if ($fixture['status'] !== 'approved') {
                continue;
            }
            $application = $this->application($code);
            $thread = $application->chatThread;
            $tenant = $application->tenantProfile->user;
            $landlord = $application->property->landlordProfile->user;
            $messages = [
                [$landlord, 'Your application is approved. We can arrange a viewing before the move-in date.'],
                [$tenant, 'Terima kasih. Could we arrange a viewing on Saturday morning?'],
                [$landlord, 'Yes, 10am works. Your booking becomes active only after the initial payment succeeds.'],
            ];
            foreach ($messages as $index => [$sender, $message]) {
                $time = '2026-09-21 10:'.sprintf('%02d', $index * 5).':00';
                $this->saveFixture(ChatMessage::class, ['chat_thread_id' => $thread->id, 'sender_id' => $sender->id, 'created_at' => $time], [
                    'message' => $message, 'message_type' => 'text', 'attachment_path' => null,
                    'read_at' => $index < 2 ? '2026-09-21 10:15:00' : null,
                ]);
            }
            $thread->forceFill(['last_message_at' => '2026-09-21 10:10:00'])->save();
        }
    }
}
