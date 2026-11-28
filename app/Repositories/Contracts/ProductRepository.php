<?php

namespace App\Repositories\Contracts;

use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What the HTTP layer needs from product storage, in domain terms.
 * Controllers depend on this interface; the container decides which
 * implementation they get (see RepositoryServiceProvider).
 */
interface ProductRepository
{
    public function paginate(?string $search, int $perPage): LengthAwarePaginator;

    /** @throws ModelNotFoundException */
    public function findOrFail(int $id): Product;
}
