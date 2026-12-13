<?php

namespace App\Notifications;

use App\Services\WhatsApp\WhatsAppGateway;
use Illuminate\Notifications\Notification;

class WhatsAppChannel
{
    public function __construct(protected WhatsAppGateway $gateway) {}

    public function send(object $notifiable, Notification $notification): void
    {
        $to = $notifiable->routeNotificationFor('whatsapp', $notification);

        if (! $to || ! method_exists($notification, 'toWhatsApp')) {
            return;
        }

        $this->gateway->send($to, $notification->toWhatsApp($notifiable));
    }
}
