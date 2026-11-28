<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderPlacedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly Order $order) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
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
}
