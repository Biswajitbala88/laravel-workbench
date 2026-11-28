<?php

namespace App\Notifications;

use App\Models\Order;
use App\Notifications\Channels\SmsChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderPlacedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly Order $order) {}

    /** Email always; SMS only for users who gave a phone number. */
    public function via(object $notifiable): array
    {
        return $notifiable->phone ? ['mail', SmsChannel::class] : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject("Order #{$this->order->id} confirmed")
            ->greeting("Thanks for your order, {$notifiable->name}!");

        foreach ($this->order->items as $item) {
            $mail->line("{$item->quantity} × {$item->product_name} — {$item->line_total}");
        }

        return $mail->line("Total: {$this->order->total}");
    }

    /** Keep it under 160 GSM-7 chars: one SMS segment, one charge. */
    public function toSms(object $notifiable): string
    {
        return "Order #{$this->order->id} confirmed. Total {$this->order->total}. Thank you!";
    }
}
