<?php

namespace App\Services;

use App\Models\Product;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * One place that knows the product cache keys, so every writer can
 * invalidate them: Eloquent saves (ProductObserver), query-builder stock
 * updates (ProductStockController) and orders (ForgetCachedProducts listener).
 */
class ProductCache
{
    public const TTL_SECONDS = 600;

    public function __construct(private readonly Cache $cache) {}

    /** @param  Closure(): Product  $load */
    public function remember(int $id, Closure $load): Product
    {
        return $this->cache->remember($this->key($id), self::TTL_SECONDS, $load);
    }

    public function forget(int ...$ids): void
    {
        foreach ($ids as $id) {
            $this->cache->forget($this->key($id));
        }
    }

    private function key(int $id): string
    {
        return "products:{$id}";
    }
}
