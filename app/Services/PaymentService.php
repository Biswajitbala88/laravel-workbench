<?php

namespace App\Services;

use App\Exceptions\OrderNotPayableException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\PaymentReceivedNotification;
use App\Payments\PaymentGateway;
use App\Payments\PaymentIntent;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    /**
     * Start (or resume) paying an order.
     *
     * 1. In a short transaction with the order row locked: check it's payable,
     *    reuse the pending payment or create one. Two concurrent /pay calls
     *    can't create two payments.
     * 2. AFTER commit, call the provider. Never hold a row lock across an HTTP
     *    call: a slow provider would block every request touching this order.
     *    The idempotency key is derived from the payment id, so a retry after a
     *    timeout gets the same intent back from the provider.
     *
     * @return array{0: Payment, 1: PaymentIntent}
     */
    public function start(User $user, int $orderId): array
    {
        $payment = DB::transaction(function () use ($user, $orderId) {
            $order = $user->orders()->lockForUpdate()->findOrFail($orderId);

            if ($order->status !== Order::STATUS_PLACED) {
                throw new OrderNotPayableException($order);
            }

            return $order->payments()->where('status', Payment::STATUS_PENDING)->first()
                ?? $order->payments()->create([
                    'provider' => $this->gateway->name(),
                    'amount' => $order->total,
                    'currency' => config('services.payments.currency'),
                ]);
        });

        $intent = $this->gateway->createIntent($payment, "payment-{$payment->id}");

        $payment->update(['provider_payment_id' => $intent->id]);

        return [$payment, $intent];
    }

    /**
     * Called by the webhook job. Safe to run any number of times for the same
     * event (webhooks are delivered at least once): already-final payments are left alone.
     */
    public function markSucceeded(string $providerPaymentId): ?Payment
    {
        $payment = DB::transaction(function () use ($providerPaymentId) {
            $payment = Payment::where('provider_payment_id', $providerPaymentId)->lockForUpdate()->first();

            if (! $payment || $payment->status === Payment::STATUS_SUCCEEDED) {
                return null;
            }

            $payment->update(['status' => Payment::STATUS_SUCCEEDED, 'paid_at' => now(), 'failure_reason' => null]);

            // Only a still-placed order becomes paid. If it was cancelled meanwhile,
            // the money must be refunded: flagged in the log for a human / refund job.
            $order = Order::whereKey($payment->order_id)->lockForUpdate()->first();
            if ($order->status === Order::STATUS_PLACED) {
                $order->update(['status' => Order::STATUS_PAID, 'paid_at' => now()]);
            } else {
                logger()->warning('Payment succeeded for a non-payable order; refund needed', [
                    'order_id' => $order->id, 'status' => $order->status, 'payment_id' => $payment->id,
                ]);
            }

            return $payment;
        });

        if ($payment) {
            $payment->load('order.user');
            $payment->order->user->notify(new PaymentReceivedNotification($payment));
        }

        return $payment;
    }

    public function markFailed(string $providerPaymentId, ?string $reason): ?Payment
    {
        return DB::transaction(function () use ($providerPaymentId, $reason) {
            $payment = Payment::where('provider_payment_id', $providerPaymentId)->lockForUpdate()->first();

            // A late "failed" must never overwrite "succeeded" (events can arrive out of order).
            if (! $payment || $payment->status !== Payment::STATUS_PENDING) {
                return null;
            }

            $payment->update(['status' => Payment::STATUS_FAILED, 'failure_reason' => $reason]);

            return $payment;
        });
    }
}
