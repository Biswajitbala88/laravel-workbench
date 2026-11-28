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

    /**
     * Stores the raw attributes, not the model object: cache stores refuse to
     * unserialize objects (config cache.serializable_classes = false, a guard
     * against PHP object-injection), so a cached Product would come back as
     * __PHP_Incomplete_Class. An array of scalars round-trips safely.
     *
     * @param  Closure(): Product  $load
     */
    public function remember(int $id, Closure $load): Product
    {
        $attributes = $this->cache->remember(
            $this->key($id),
            self::TTL_SECONDS,
            fn () => $load()->getAttributes(),
        );

        return (new Product)->newFromBuilder($attributes);
    }

    public function forget(int ...$ids): void
    {
        foreach ($ids as $id) {
            $this->cache->forget($this->key($id));
        }
    }

    private function key(int $id): string
    {
        // "v2": the value format changed (model object → attributes array). A new
        // key prefix means old-format entries are simply never read again.
        return "products:v2:{$id}";
    }
}
