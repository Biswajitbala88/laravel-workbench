<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a POST safe to retry. The client sends `Idempotency-Key: <uuid>`:
 *
 *  - first time       → run the request, store the response
 *  - same key + body  → replay the stored response (nothing runs twice)
 *  - same key, other body → 422 (client bug: key reused for a different request)
 *  - first one still running → 409 (try again shortly)
 *
 * The header is optional; requests without it behave normally.
 */
class EnsureIdempotency
{
    /** A claim with no response after this long is treated as a crashed request. */
    private const STALE_AFTER_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null) {
            return $next($request);
        }

        if (! is_string($key) || $key === '' || strlen($key) > 255) {
            return response()->json(['message' => 'The Idempotency-Key header must be 1-255 characters.'], 400);
        }

        $userId = $request->user()->id;
        $fingerprint = hash('sha256', $request->method().'|'.$request->path().'|'.json_encode($request->all()));

        $record = $this->claim($userId, $key, $fingerprint);

        if (! $record->wasRecentlyCreated) {
            return $this->respondToDuplicate($record, $fingerprint);
        }

        $response = $next($request);

        if ($response->getStatusCode() >= 500) {
            // Server failure: nothing useful to replay, let the client retry for real.
            $record->delete();
        } else {
            $record->update([
                'response_status' => $response->getStatusCode(),
                'response_body' => $response->getContent(),
            ]);
        }

        return $response;
    }

    /**
     * INSERT first, ask questions later. The unique (user_id, key) index makes
     * the INSERT the lock: of two simultaneous requests exactly one succeeds.
     * (SELECT-then-INSERT would let both see "no row" and both run.)
     */
    private function claim(int $userId, string $key, string $fingerprint): IdempotencyKey
    {
        try {
            return IdempotencyKey::create(['user_id' => $userId, 'key' => $key, 'fingerprint' => $fingerprint]);
        } catch (UniqueConstraintViolationException) {
            $existing = IdempotencyKey::where('user_id', $userId)->where('key', $key)->firstOrFail();

            $abandoned = $existing->response_status === null
                && $existing->created_at->lt(now()->subSeconds(self::STALE_AFTER_SECONDS));

            if ($abandoned && $existing->fingerprint === $fingerprint) {
                // Only one retry can take over: the DELETE matches the old row once.
                if (IdempotencyKey::whereKey($existing->id)->whereNull('response_status')->delete() === 1) {
                    return $this->claim($userId, $key, $fingerprint);
                }

                return $existing->refresh();
            }

            return $existing;
        }
    }

    private function respondToDuplicate(IdempotencyKey $record, string $fingerprint): Response
    {
        if ($record->fingerprint !== $fingerprint) {
            return response()->json([
                'message' => 'This Idempotency-Key was already used for a different request.',
            ], 422);
        }

        if ($record->response_status === null) {
            return response()->json([
                'message' => 'A request with this Idempotency-Key is still being processed. Retry shortly.',
            ], 409)->header('Retry-After', '1');
        }

        return response($record->response_body, $record->response_status, [
            'Content-Type' => 'application/json',
            'Idempotent-Replayed' => 'true',
        ]);
    }
}
