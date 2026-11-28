<?php

namespace App\Notifications\Channels;

use App\Sms\SmsSender;
use Illuminate\Notifications\Notification;

/**
 * Custom notification channel: via() returns SmsChannel::class, the
 * notification implements toSms(), the notifiable provides the number
 * through routeNotificationForSms().
 */
class SmsChannel
{
    public function __construct(private readonly SmsSender $sender) {}

    public function send(object $notifiable, Notification $notification): void
    {
        $to = $notifiable->routeNotificationFor('sms', $notification);

        if (! $to || ! method_exists($notification, 'toSms')) {
            return;
        }

        $this->sender->send($to, $notification->toSms($notifiable));
    }
}
