<?php

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Services\PaymentService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The webhook endpoint only verifies + stores + queues; the work happens here,
 * so the provider gets its 200 in milliseconds and a bug here is retried by us
 * instead of the provider hammering the endpoint.
 */
class ProcessPaymentWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** Seconds to wait before retry 1, 2, 3, 4 (exponential-ish backoff). */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly int $webhookEventId)
    {
        $this->onQueue('webhooks');
    }

    public function handle(PaymentService $payments): void
    {
        $event = WebhookEvent::find($this->webhookEventId);

        if (! $event || $event->processed_at !== null) {
            return; // already done (e.g. job retried after it actually succeeded)
        }

        $paymentId = $event->payload['data']['payment_id'] ?? null;

        match ($event->type) {
            'payment.succeeded' => $paymentId && $payments->markSucceeded($paymentId),
            'payment.failed' => $paymentId && $payments->markFailed($paymentId, $event->payload['data']['reason'] ?? null),
            default => null, // unknown types are acknowledged and ignored
        };

        $event->update(['processed_at' => now()]);
    }

    /** Called once all 5 tries are used up; the job is then in failed_jobs. */
    public function failed(Throwable $e): void
    {
        Log::error('Payment webhook could not be processed', [
            'webhook_event_id' => $this->webhookEventId,
            'error' => $e->getMessage(),
        ]);
    }
}
