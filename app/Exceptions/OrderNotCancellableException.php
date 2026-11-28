<?php

namespace App\Exceptions;

use App\Models\Order;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class OrderNotCancellableException extends RuntimeException
{
    public function __construct(public readonly Order $order)
    {
        parent::__construct("Order #{$order->id} is already {$order->status} and cannot be cancelled.");
    }

    /**
     * 409 Conflict: valid request, but the order's current state forbids it.
     */
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }
}
