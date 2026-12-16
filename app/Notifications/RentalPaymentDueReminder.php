<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class RentalPaymentDueReminder extends Notification
{
    /** @param array<string, mixed> $data */
    public function __construct(private array $data) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return ['notification_type' => 'rental_payment_due', 'bill_id' => $this->data['bill_id'],
            'stage' => $this->data['stage'], 'due_date' => $this->data['due_date'],
            'amount' => $this->data['currency'].' '.$this->data['amount'], 'message' => $this->data['message'],
            'url' => $this->data['url'], 'created_at' => $this->data['created_at']];
    }
}
