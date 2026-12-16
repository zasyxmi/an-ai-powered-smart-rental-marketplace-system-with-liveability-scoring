<?php

namespace Database\Seeders;

use App\Models\Payment;
use App\Models\User;
use Ramsey\Uuid\Uuid;

class NotificationSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::applications() as $code => $fixture) {
            $application = $this->application($code);
            $this->notification($application->tenantProfile->user, $code.'-application', 'application_update', [
                'message' => 'Your application for '.$application->property->title.' is '.$application->status.'.',
                'rental_application_id' => $application->id, 'property_id' => $application->property_id,
                'status' => $application->status,
            ], '2026-09-20 10:00:00');
            if ($fixture['payment'] === 'paid') {
                $payment = Payment::where('payment_reference', 'DEV-'.$code.'-INITIAL')->sole();
                foreach ([$application->tenantProfile->user, $application->property->landlordProfile->user] as $recipient) {
                    $this->notification($recipient, $code.'-payment-'.$recipient->id, 'payment_confirmation', [
                        'message' => 'Mock initial payment confirmed: MYR '.$payment->total_amount,
                        'payment_id' => $payment->id, 'rental_id' => $payment->rental_id, 'status' => 'paid',
                    ], '2026-09-25 11:00:00');
                }
            }
            if ($fixture['status'] === 'approved') {
                foreach ($application->chatThread->messages as $message) {
                    $recipient = $message->sender_id === $application->tenantProfile->user_id
                        ? $application->property->landlordProfile->user : $application->tenantProfile->user;
                    $this->notification($recipient, $code.'-message-'.$message->id, 'chat_message', [
                        'message' => 'New message from '.$message->sender->name,
                        'chat_thread_id' => $message->chat_thread_id, 'chat_message_id' => $message->id,
                    ], $message->created_at->format('Y-m-d H:i:s'), $message->read_at?->format('Y-m-d H:i:s'));
                }
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function notification(User $recipient, string $key, string $type, array $data, string $time, ?string $readAt = null): void
    {
        $recipient->notifications()->updateOrCreate([
            'id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'smart-rental-development:'.$key)->toString(),
        ], [
            'type' => 'development.'.$type,
            'data' => ['mock' => true, 'fixture_key' => $key, ...$data],
            'read_at' => $readAt, 'created_at' => $time,
        ]);
    }
}
