<?php

namespace App\Services;

use App\Exceptions\InsufficientStockException;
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

        // attempts: 3 → Laravel retries the whole closure if the DB reports a
        // deadlock (it does not retry other exceptions).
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
                    ->decrement('stock', $quantity);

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

            return $order->load('items');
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
