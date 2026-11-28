<?php

namespace App\Exceptions;

use App\Models\Order;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class OrderNotPayableException extends RuntimeException
{
    public function __construct(public readonly Order $order)
    {
        parent::__construct("Order #{$order->id} is {$order->status} and cannot be paid.");
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }
}
