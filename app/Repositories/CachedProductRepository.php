<?php

namespace App\Repositories;

use App\Models\Product;
use App\Repositories\Contracts\ProductRepository;
use App\Services\ProductCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Decorator: same interface, adds caching around another repository.
 * The controller can't tell the difference, and the Eloquent repository
 * stays free of cache code.
 */
class CachedProductRepository implements ProductRepository
{
    public function __construct(
        private readonly ProductRepository $inner,
        private readonly ProductCache $cache,
    ) {}

    // Lists are not cached: filters + sort + page + per_page make the key space huge
    // and every write would have to invalidate all of it.
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->inner->paginate($filters, $perPage);
    }

    public function findOrFail(int $id): Product
    {
        // A missing product throws inside the callback, so 404s are not cached.
        return $this->cache->remember($id, fn () => $this->inner->findOrFail($id));
    }
}
