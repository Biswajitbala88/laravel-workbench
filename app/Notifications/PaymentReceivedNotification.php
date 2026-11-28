<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Notifications\Channels\SmsChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Queued: each channel (mail, sms) becomes its own job and retries on its own. */
class PaymentReceivedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public readonly Payment $payment)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return $notifiable->phone ? ['mail', SmsChannel::class] : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Payment received for order #{$this->payment->order_id}")
            ->line("We received {$this->payment->amount} {$this->payment->currency}. Your order is being prepared.");
    }

    public function toSms(object $notifiable): string
    {
        return "Payment of {$this->payment->amount} {$this->payment->currency} received for order #{$this->payment->order_id}.";
    }
}
