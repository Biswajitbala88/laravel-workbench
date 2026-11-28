# Third-Party API Integration — Interview Questions

**Feature:** `GET /api/products/{id}/price?currency=EUR` converts the price using live ECB rates from [Frankfurter](https://frankfurter.dev). It's public and needs no key.

**Code under discussion:**
- [ExchangeRateClient](../../app/ExchangeRates/ExchangeRateClient.php)
- [ProductPriceController](../../app/Http/Controllers/Api/ProductPriceController.php)
- `config/services.php` → `exchange_rates.base_url`

**Tests:** [ExchangeRateTest](../../tests/Feature/ExchangeRateTest.php), all with `Http::fake()`, so there is no network in CI:
- conversion and rounding
- caching (1 HTTP call for 2 requests)
- outage → last known rate with `rate_is_stale: true`
- outage with no known rate → 503
- unknown currency → 422

```bash
curl "$BASE/api/products/1/price?currency=INR" -H "Accept: application/json"
# {"data":{"price":"7899.99","base_currency":"USD","currency":"INR","rate":93,"converted_price":"734699.07","rate_date":"2026-11-27","rate_is_stale":false}}
curl "$BASE/api/products/1/price?currency=XXX" -H "Accept: application/json"   # 422 Currency XXX is not supported.
```

---

### Q1. List everything that can go wrong when your request handler calls someone else's API.
**Level:** 🟡 Mid

**Strong answer:**
- It's **slow**. Without a timeout, a PHP-FPM worker waits ~60 s, and 50 slow calls means the whole site is down. The client sets `connectTimeout(2)` and `timeout(4)`.
- It's **down or erroring** → retry transient failures only (connection errors, 5xx), a couple of times with backoff.
- It **rate-limits** you → cache the answer. Rates change daily, so they're cached for 1 h.
- It **changes its response** → validate the shape (`is_numeric($rate)`) instead of trusting it.
- It returns **business errors** → map them to our own errors: an unknown currency (their 404) becomes our 422, not a 500.

---

### Q2. The API is down for an hour. What does the user see?
**Level:** 🔴 Senior

**Strong answer:**
- Graceful degradation: every success is also stored under a **"last known good"** key for 7 days. When the API fails, that rate is served with `rate_is_stale: true`, and the UI can show "rates as of 27 Nov".
- Only with no known rate at all → **503 + Retry-After**, our own message, and no vendor error text leaked.
- Each failure is still `report()`ed, so monitoring sees the outage even though users don't.

**Follow-up:** *"Hundreds of requests per second during an outage, each waiting 4 s × 3 attempts?"* Add a **circuit breaker**: after N failures, skip the call for 30 s and go straight to the fallback. Laravel doesn't ship one. Use `Cache::add`-based state or a package.

---

### Q3. A bug found while building this: unknown currencies returned 503. Why?
**Level:** 🔴 Senior: real issue in this repo (✅ Fixed in this repo)

**Strong answer:**
- `Http::retry()` **throws** `RequestException` for any non-2xx response after the last attempt by default, including 404. The catch block treated every exception as "API down" and served the 503 fallback.
- The fix was `retry(..., throw: false)`. We get the response back, check `notFound()` ourselves, and map it to 422. `test_unknown_currency_is_422_and_input_is_validated` failed first and caught it.

---

### Q4. How do you test this without hitting the real API?
**Level:** 🟡 Mid

**Strong answer:**
- `Http::fake([...])` for fixed responses, `Http::fakeSequence()` for "works, then fails", and `->whenEmpty(fn () => throw new ConnectionException)` to simulate timeouts.
- Assert the **outgoing request** too: `Http::assertSent(fn ($r) => $r['base'] === 'USD')` and `Http::assertSentCount(1)` to prove caching.
- Add `Http::preventStrayRequests()` in a base TestCase so a forgotten fake fails the test instead of calling production.
- Run one contract test against the real API in a nightly job, not on every push.

---

### Q5. Why inject `Illuminate\Http\Client\Factory` instead of using the `Http` facade?
**Level:** 🟡 Mid

**Strong answer:**
- The dependency is explicit in the constructor, and the client can be built in a provider with its config (base URL).
- `Http::fake()` still works, because the facade and the injected factory are the **same container singleton**. The tests use the facade to fake what the injected client uses.
