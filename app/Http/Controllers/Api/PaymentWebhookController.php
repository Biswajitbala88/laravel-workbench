<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessPaymentWebhook;
use App\Models\WebhookEvent;
use App\Webhooks\WebhookSignature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, WebhookSignature $signature): JsonResponse
    {
        // 1. Authenticate the SENDER: the signature over the raw bytes.
        if (! $signature->verify($request->getContent(), $request->header('X-Signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || ! is_string($payload['id'] ?? null) || ! is_string($payload['type'] ?? null)) {
            return response()->json(['message' => 'Malformed event.'], 400);
        }

        // 2. Deduplicate: the unique (provider, event_id) index rejects redeliveries.
        try {
            $event = WebhookEvent::create([
                'provider' => config('services.payments.driver'),
                'event_id' => $payload['id'],
                'type' => $payload['type'],
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Event already received.']);
        }

        // 3. Acknowledge fast, process in the background (after the INSERT commits).
        ProcessPaymentWebhook::dispatch($event->id)->afterCommit();

        return response()->json(['message' => 'Event received.']);
    }
}
