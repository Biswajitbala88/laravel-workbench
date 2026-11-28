<?php

namespace App\Payments;

use App\Models\Payment;

/**
 * Local/dev driver: no network. Completes via a signed webhook you send
 * yourself (see doc/integrations/webhooks.md for the curl).
 */
class FakePaymentGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'fake';
    }

    public function createIntent(Payment $payment, string $idempotencyKey): PaymentIntent
    {
        // Deterministic per key: same key → same intent, like a real provider.
        $id = 'pi_fake_'.substr(hash('sha256', $idempotencyKey), 0, 24);

        return new PaymentIntent($id, 'requires_payment_method', $id.'_secret');
    }
}
