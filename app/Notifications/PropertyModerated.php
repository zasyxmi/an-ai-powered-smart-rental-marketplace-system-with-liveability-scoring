<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class PropertyModerated extends Notification
{
    public function __construct(private int $propertyId, private string $title, private bool $hidden) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function message(): string
    {
        return $this->title.($this->hidden
            ? ' was hidden from rental discovery after a SmartRental moderation review. Contact support if you need help.'
            : ' is no longer restricted by administrator moderation. Your publication settings and availability determine visibility.');
    }

    public function toDatabase(object $notifiable): array
    {
        return ['property_id' => $this->propertyId, 'message' => $this->message()];
    }
}
