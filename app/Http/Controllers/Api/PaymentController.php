<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function store(Request $request, int $order, PaymentService $payments): JsonResponse
    {
        [$payment, $intent] = $payments->start($request->user(), $order);

        return response()->json([
            'message' => 'Payment started. Complete it with the client_secret.',
            'data' => [
                'payment' => new PaymentResource($payment),
                // Returned once to the paying client, never stored or logged.
                'client_secret' => $intent->clientSecret,
            ],
        ], $payment->wasRecentlyCreated ? 201 : 200);
    }
}
