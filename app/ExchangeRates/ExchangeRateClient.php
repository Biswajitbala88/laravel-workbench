<?php

namespace App\ExchangeRates;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\RequestException;

/**
 * Third-party API client (Frankfurter, ECB reference rates, no API key).
 *
 * Production habits shown here:
 *  - short connect/total timeouts: a slow provider must not tie up PHP workers
 *  - retry only transient failures (network, 5xx), with a small backoff
 *  - cache the answer (rates change once a day)
 *  - keep a long-lived "last known good" copy and serve it when the API is down
 *  - translate vendor errors into OUR exceptions (422 unsupported, 503 unavailable)
 */
class ExchangeRateClient
{
    private const FRESH_SECONDS = 3600;

    private const LAST_GOOD_SECONDS = 7 * 86400;

    public function __construct(
        private readonly Http $http,
        private readonly Cache $cache,
        private readonly string $baseUrl,
    ) {}

    /** @return array{rate: float, date: string, stale: bool} */
    public function rate(string $from, string $to): array
    {
        if ($from === $to) {
            return ['rate' => 1.0, 'date' => now()->toDateString(), 'stale' => false];
        }

        $fresh = "fx:{$from}:{$to}";
        $lastGood = "fx:last-good:{$from}:{$to}";

        if ($cached = $this->cache->get($fresh)) {
            return $cached + ['stale' => false];
        }

        try {
            $response = $this->http->baseUrl($this->baseUrl)
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(4)
                // throw: false → after the last attempt we get the response back and
                // decide ourselves. (With the default, a 404 "unknown currency" would
                // throw and be mistaken for an outage.)
                ->retry(2, 150, fn ($e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && $e->response->serverError()), throw: false)
                ->get('/latest', ['base' => $from, 'symbols' => $to]);
        } catch (ConnectionException|RequestException $e) {
            return $this->fallback($lastGood, $e);
        }

        if ($response->notFound() || $response->unprocessableEntity()) {
            throw new UnsupportedCurrencyException($to);
        }

        $rate = $response->json("rates.{$to}");
        if (! $response->successful() || ! is_numeric($rate)) {
            return $this->fallback($lastGood);
        }

        $value = ['rate' => (float) $rate, 'date' => (string) $response->json('date')];
        $this->cache->put($fresh, $value, self::FRESH_SECONDS);
        $this->cache->put($lastGood, $value, self::LAST_GOOD_SECONDS);

        return $value + ['stale' => false];
    }

    /** @return array{rate: float, date: string, stale: bool} */
    private function fallback(string $lastGoodKey, ?\Throwable $e = null): array
    {
        report(new \RuntimeException('Exchange rate API failed', previous: $e));

        if ($value = $this->cache->get($lastGoodKey)) {
            return $value + ['stale' => true];
        }

        throw new ExchangeRateUnavailableException;
    }
}
