<?php

namespace App\Observers;

use App\Models\Product;
use App\Services\ProductCache;

/**
 * Fires for Eloquent saves/deletes only. Query-builder writes
 * (increment/decrement/update on a query) skip model events, so those
 * call ProductCache directly or go through an event listener.
 */
class ProductObserver
{
    public function __construct(private readonly ProductCache $cache) {}

    public function saved(Product $product): void
    {
        $this->cache->forget($product->id);
    }

    public function deleted(Product $product): void
    {
        $this->cache->forget($product->id);
    }
}
