<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class AdminProfileUpdated extends Notification
{
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return ['message' => 'A SmartRental administrator updated your account profile. If you did not request this change, please contact support.'];
    }
}
