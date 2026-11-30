<?php

namespace App\Console\Commands;

use App\Exceptions\OrderNotCancellableException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderService;
use Illuminate\Console\Command;

/**
 * Scheduled (routes/console.php): cancels orders left unpaid for too long, so
 * their stock goes back on sale.
 *
 *   php artisan orders:expire-unpaid              # older than 24 hours
 *   php artisan orders:expire-unpaid --hours=2
 *
 * Each order goes through OrderService::cancel(), the same locked path as a
 * customer's cancel: an order paid or cancelled a moment ago is skipped, and
 * stock is restored exactly once. Safe to run again after a crash.
 */
class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire-unpaid
        {--hours=24 : Cancel placed orders older than this many hours}';

    protected $description = 'Cancel unpaid orders older than the given age and restock their items';

    public function handle(OrderService $orders): int
    {
        $hours = (int) $this->option('hours');

        if ($hours < 1) {
            $this->error('--hours must be at least 1.');

            return self::FAILURE;
        }

        $expired = 0;

        // lazyById: bounded memory however many orders match. Orders where the
        // customer has started paying (pending payment) are left alone.
        Order::query()
            ->where('status', Order::STATUS_PLACED)
            ->where('created_at', '<', now()->subHours($hours))
            ->whereDoesntHave('payments', fn ($query) => $query->where('status', Payment::STATUS_PENDING))
            ->with('user')
            ->lazyById(100)
            ->each(function (Order $order) use ($orders, &$expired) {
                try {
                    $orders->cancel($order->user, $order->id);
                    $expired++;
                } catch (OrderNotCancellableException) {
                    // Paid or cancelled between the query and the lock: nothing to do.
                }
            });

        $this->info("Expired {$expired} unpaid order(s).");

        return self::SUCCESS;
    }
}
