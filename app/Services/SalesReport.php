<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SalesReport
{
    /**
     * Best sellers in ONE aggregate query, whatever the number of products/orders.
     *
     * The N+1 version (load products, then for each: $product->orderItems->sum('quantity'))
     * runs 1 + N queries and pulls every order item into PHP memory.
     *
     * Cached as a plain array: cache stores won't unserialize objects (Collection, stdClass).
     *
     * @return array<int, array{product_id:int|null, product_name:string, units:int, revenue:string, orders:int}>
     */
    public function topProducts(int $limit, int $days): array
    {
        // flexible(): fresh for 5 min; between 5 and 10 min the stale value is
        // served instantly and refreshed in the background (after the response),
        // so no request ever waits for this query once the cache is warm.
        return Cache::flexible("reports:v2:top-products:{$limit}:{$days}", [300, 600], fn () => $this->query($limit, $days));
    }

    private function query(int $limit, int $days): array
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            ->where('orders.created_at', '>=', now()->subDays($days))
            ->groupBy('order_items.product_id')
            ->select([
                'order_items.product_id',
                // Name snapshot of the most recent sale (the product may be renamed or deleted).
                DB::raw('MAX(order_items.product_name) as product_name'),
                DB::raw('SUM(order_items.quantity) as units'),
                DB::raw('SUM(order_items.line_total) as revenue'),
                DB::raw('COUNT(DISTINCT order_items.order_id) as orders'),
            ])
            ->orderByDesc('units')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'product_id' => $row->product_id === null ? null : (int) $row->product_id,
                'product_name' => $row->product_name,
                'units' => (int) $row->units,
                'revenue' => number_format((float) $row->revenue, 2, '.', ''),
                'orders' => (int) $row->orders,
            ])
            ->all();
    }
}
