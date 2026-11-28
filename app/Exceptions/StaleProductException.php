<?php

namespace App\Exceptions;

use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Optimistic-lock conflict: the client edited an old copy of the product.
 */
class StaleProductException extends RuntimeException
{
    public function __construct(public readonly Product $current, public readonly int $sentVersion)
    {
        parent::__construct(
            "Product was modified by someone else (you sent version {$sentVersion}, current is {$current->version}). Reload and try again."
        );
    }

    /**
     * 409 + the current state, so the client can show a diff or retry without a second GET.
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'data' => new ProductResource($this->current),
        ], 409);
    }
}
