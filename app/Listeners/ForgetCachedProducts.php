<?php

namespace App\Listeners;

use App\Events\OrderCancelled;
use App\Events\OrderPlaced;
use App\Services\ProductCache;

/**
 * Orders change stock with query-builder increment/decrement, which skip
 * ProductObserver. Without this, GET /products/{id} would serve stale stock
 * from the cache for up to 10 minutes. Runs synchronously (not queued) so the
 * cache is correct before the response is sent.
 */
class ForgetCachedProducts
{
    public function __construct(private readonly ProductCache $cache) {}

    public function handle(OrderPlaced|OrderCancelled $event): void
    {
        $ids = $event->order->items->pluck('product_id')->filter()->unique()->all();

        $this->cache->forget(...$ids);
    }
}
