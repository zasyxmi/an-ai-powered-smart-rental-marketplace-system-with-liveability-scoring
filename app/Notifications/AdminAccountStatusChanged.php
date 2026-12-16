<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class AdminAccountStatusChanged extends Notification
{
    public function __construct(private string $status) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'message' => $this->status === 'suspended'
                ? 'A SmartRental administrator suspended access to your account. Contact support if you need assistance.'
                : 'A SmartRental administrator reactivated your account. Sign in again to use the service.',
        ];
    }
}
