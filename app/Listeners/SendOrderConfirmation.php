<?php

namespace App\Listeners;

use App\Events\OrderPlaced;
use App\Notifications\OrderPlacedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Queued: the customer doesn't wait for SMTP. Runs on a queue worker
 * (`php artisan queue:work`); with QUEUE_CONNECTION=sync it runs inline.
 */
class SendOrderConfirmation implements ShouldQueue
{
    public function handle(OrderPlaced $event): void
    {
        $order = $event->order->loadMissing('user', 'items');

        $order->user->notify(new OrderPlacedNotification($order));
    }
}
