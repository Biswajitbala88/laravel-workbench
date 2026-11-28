<?php

namespace App\ExchangeRates;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class ExchangeRateUnavailableException extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => 'Exchange rates are temporarily unavailable.'], 503)
            ->header('Retry-After', '60');
    }
}
