<?php

namespace App\Repositories;

use App\Models\Product;
use App\Repositories\Contracts\ProductRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class EloquentProductRepository implements ProductRepository
{
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        // "sort" was validated against an allow-list in the controller: column
        // names can't be bound as parameters, so they must never come raw from input.
        $sort = $filters['sort'] ?? '-created_at';
        $column = ltrim($sort, '-');
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';

        return Product::query()
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where('name', 'like', "%{$search}%"))
            ->when(isset($filters['min_price']), fn ($q) => $q->where('price', '>=', $filters['min_price']))
            ->when(isset($filters['max_price']), fn ($q) => $q->where('price', '<=', $filters['max_price']))
            ->when($filters['in_stock'] ?? false, fn ($q) => $q->where('stock', '>', 0))
            ->orderBy($column, $direction)
            // Tie-breaker: rows with equal prices/names must not swap between pages.
            ->orderBy('id', $direction)
            ->paginate($perPage)
            ->withQueryString();
    }

    public function findOrFail(int $id): Product
    {
        return Product::findOrFail($id);
    }
}
