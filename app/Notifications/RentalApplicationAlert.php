<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class RentalApplicationAlert extends Notification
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
        return $this->data;
    }
}
