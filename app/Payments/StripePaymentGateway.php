<?php

namespace App\Payments;

use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\RequestException;

/**
 * Stripe PaymentIntents over plain HTTP (no SDK needed for one call).
 * https://docs.stripe.com/api/payment_intents/create
 */
class StripePaymentGateway implements PaymentGateway
{
    public function __construct(
        private readonly Http $http,
        private readonly string $secret,
        private readonly string $baseUrl = 'https://api.stripe.com/v1',
    ) {}

    public function name(): string
    {
        return 'stripe';
    }

    public function createIntent(Payment $payment, string $idempotencyKey): PaymentIntent
    {
        try {
            $response = $this->http->baseUrl($this->baseUrl)
                ->withToken($this->secret)
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->asForm()
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(10)
                // Retrying is only safe BECAUSE of the Idempotency-Key header.
                // Retry network errors and 5xx/429, never 4xx (our request is wrong).
                ->retry(3, fn (int $attempt) => $attempt * 200, function ($e) {
                    return $e instanceof ConnectionException
                        || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429));
                })
                ->post('/payment_intents', [
                    'amount' => (int) round(((float) $payment->amount) * 100), // Stripe wants the smallest unit
                    'currency' => strtolower($payment->currency),
                    'metadata' => ['order_id' => $payment->order_id, 'payment_id' => $payment->id],
                    'automatic_payment_methods' => ['enabled' => 'true'],
                ])
                ->throw();
        } catch (ConnectionException|RequestException $e) {
            throw new PaymentGatewayException('Stripe request failed: '.$e->getMessage(), previous: $e);
        }

        return new PaymentIntent($response->json('id'), $response->json('status'), $response->json('client_secret'));
    }
}
