<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class InsufficientStockException extends RuntimeException
{
    public function __construct(
        public readonly int $productId,
        public readonly string $productName,
        public readonly int $requested,
        public readonly int $available,
    ) {
        parent::__construct("Not enough stock for {$productName}: requested {$requested}, available {$available}.");
    }

    /**
     * 409 Conflict: the request is valid, but conflicts with current stock.
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => [
                'items' => [$this->getMessage()],
            ],
        ], 409);
    }
}
