<?php

namespace App\Services;

use App\Events\OrderCancelled;
use App\Events\OrderPlaced;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\OrderNotCancellableException;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class OrderService
{
    /**
     * Place an order as one all-or-nothing unit of work.
     *
     * Inside a single transaction we: decrement stock for every line,
     * create the order, and create its items. If any step fails (e.g. the
     * third product is out of stock), everything is rolled back: earlier
     * stock decrements are undone and no order row is left behind.
     *
     * @param  array<int, array{product_id: int, quantity: int}>  $items
     */
    public function place(User $user, array $items): Order
    {
        $lines = $this->mergeDuplicateLines($items);

        // attempts: 3 → Laravel re-runs the whole closure if the DB reports a
        // deadlock / serialization failure (other exceptions are not retried).
        // If all 3 attempts deadlock, bootstrap/app.php renders a 503 + Retry-After.
        return DB::transaction(function () use ($user, $lines) {
            // Sorted by id so concurrent orders touch rows in the same order.
            $products = Product::whereIn('id', array_keys($lines))->orderBy('id')->get();

            $totalCents = 0;
            $orderItems = [];

            foreach ($products as $product) {
                $quantity = $lines[$product->id];

                // Atomic check-and-decrement in ONE statement:
                //   UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?
                // Two concurrent requests can't both pass the check, so stock
                // can never go negative. 0 affected rows = not enough stock.
                $updated = Product::whereKey($product->id)
                    ->where('stock', '>=', $quantity)
                    ->decrement('stock', $quantity, ['version' => DB::raw('version + 1')]);

                if ($updated === 0) {
                    // Throwing inside the closure rolls back everything so far.
                    throw new InsufficientStockException(
                        $product->id,
                        $product->name,
                        $quantity,
                        (int) Product::whereKey($product->id)->value('stock'),
                    );
                }

                $unitCents = $this->toCents($product->price);
                $lineCents = $unitCents * $quantity;
                $totalCents += $lineCents;

                $orderItems[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'unit_price' => $this->fromCents($unitCents),
                    'quantity' => $quantity,
                    'line_total' => $this->fromCents($lineCents),
                ];
            }

            $order = $user->orders()->create([
                'status' => Order::STATUS_PLACED,
                'total' => $this->fromCents($totalCents),
            ]);

            $order->items()->createMany($orderItems);
            $order->load('items');

            // Queued until COMMIT (ShouldDispatchAfterCommit); dropped on rollback.
            OrderPlaced::dispatch($order);

            return $order;
        }, attempts: 3);
    }

    /**
     * Cancel an order and put its stock back, exactly once.
     *
     * This is a read → decide → write sequence across several rows:
     *   1. read the order's status
     *   2. if it is still "placed", increment stock for every item
     *   3. mark the order cancelled
     *
     * Without a lock, two concurrent cancel requests can both read "placed"
     * in step 1 and both restock in step 2 (stock restored twice).
     * lockForUpdate() turns the read into SELECT ... FOR UPDATE: the second
     * request blocks on the order row until the first commits, then reads
     * the NEW status ("cancelled") and stops.
     */
    public function cancel(User $user, int $orderId): Order
    {
        return DB::transaction(function () use ($user, $orderId) {
            // Scoped to the user (others' orders → 404) and row-locked
            // until this transaction commits or rolls back.
            $order = $user->orders()->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== Order::STATUS_PLACED) {
                throw new OrderNotCancellableException($order);
            }

            // Items belong to this order only, and nobody else can change
            // them while we hold the order lock, so no lock is needed here.
            $items = $order->items()->whereNotNull('product_id')->orderBy('product_id')->get();

            foreach ($items as $item) {
                // Atomic increment; sorted by product_id to match place()'s
                // lock order and avoid deadlocks with concurrent orders.
                Product::whereKey($item->product_id)->increment('stock', $item->quantity, ['version' => DB::raw('version + 1')]);
            }

            $order->update([
                'status' => Order::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ]);
            $order->load('items');

            OrderCancelled::dispatch($order);

            return $order;
        }, attempts: 3);
    }

    /**
     * [{id:1,qty:2},{id:1,qty:3}] → [1 => 5]
     *
     * @param  array<int, array{product_id: int, quantity: int}>  $items
     * @return array<int, int>
     */
    private function mergeDuplicateLines(array $items): array
    {
        $lines = [];

        foreach ($items as $item) {
            $id = (int) $item['product_id'];
            $lines[$id] = ($lines[$id] ?? 0) + (int) $item['quantity'];
        }

        return $lines;
    }

    // Money is summed in integer cents, never floats: 0.1 + 0.2 !== 0.3.
    private function toCents(string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
