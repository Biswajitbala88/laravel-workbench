<?php

namespace App\ExchangeRates;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class UnsupportedCurrencyException extends RuntimeException
{
    public function __construct(public readonly string $currency)
    {
        parent::__construct("Currency {$currency} is not supported.");
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'errors' => ['currency' => [$this->getMessage()]],
        ], 422);
    }
}
