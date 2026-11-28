<?php

namespace App\Payments;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class PaymentGatewayException extends RuntimeException
{
    /**
     * 502 Bad Gateway: OUR upstream failed, not the client's request.
     * The pending payment is kept, so retrying /pay reuses it.
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'message' => 'The payment provider is unavailable. Please try again.',
        ], 502)->header('Retry-After', '5');
    }
}
