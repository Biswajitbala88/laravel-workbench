<?php

namespace App\Webhooks;

/**
 * Stripe-style signature:  X-Signature: t=1732780800,v1=<hex HMAC-SHA256("t.body", secret)>
 *
 *  - HMAC over the RAW body: re-encoding parsed JSON changes bytes → mismatch.
 *  - timestamp inside the signed string + tolerance window → replaying an old
 *    captured request fails even though its signature is genuine.
 *  - hash_equals → constant-time compare (no timing oracle on the signature).
 */
class WebhookSignature
{
    public function __construct(
        private readonly string $secret,
        private readonly int $toleranceSeconds = 300,
    ) {}

    public function sign(string $payload, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $this->secret);
    }

    public function verify(string $payload, ?string $header, ?int $now = null): bool
    {
        if ($header === null || $this->secret === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $header) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, null);
            if ($k !== null && $v !== null) {
                $parts[$k][] = $v;
            }
        }

        $timestamp = isset($parts['t'][0]) && ctype_digit($parts['t'][0]) ? (int) $parts['t'][0] : null;
        if ($timestamp === null || abs(($now ?? time()) - $timestamp) > $this->toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $this->secret);

        // Several v1 values are allowed: during secret rotation the provider signs with both.
        foreach ($parts['v1'] ?? [] as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
