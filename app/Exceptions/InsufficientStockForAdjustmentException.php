<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class InsufficientStockForAdjustmentException extends RuntimeException
{
    public function __construct(int $requested, int $available)
    {
        parent::__construct("Cannot remove {$requested} units: only {$available} in stock.");
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['delta' => [$this->getMessage()]],
        ], 409);
    }
}
