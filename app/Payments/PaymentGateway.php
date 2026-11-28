<?php

namespace App\Payments;

use App\Models\Payment;

interface PaymentGateway
{
    /** Short provider name stored on the payment row ("stripe", "fake"). */
    public function name(): string;

    /**
     * Ask the provider to start collecting $payment->amount.
     *
     * $idempotencyKey is forwarded to the provider, so a retried call (timeout,
     * double click) returns the SAME intent instead of creating a second one.
     *
     * @throws PaymentGatewayException when the provider is unreachable or rejects the call
     */
    public function createIntent(Payment $payment, string $idempotencyKey): PaymentIntent;
}
