# Middleware & Request Lifecycle — Interview Questions

**Feature:** three custom middleware, each at a different layer:

| Middleware | Registered as | Purpose |
|---|---|---|
| [AssignRequestId](../../app/Http/Middleware/AssignRequestId.php) | **global**, prepended | Gives every request an `X-Request-Id` and adds it to logs + queued jobs through `Context` |
| [SecurityHeaders](../../app/Http/Middleware/SecurityHeaders.php) | **api group** | Adds `nosniff`, `no-store` and HSTS headers ([secure-api.md](../api/secure-api.md)) |
| [EnsureIdempotency](../../app/Http/Middleware/EnsureIdempotency.php) | **alias** `idempotent`, per route | Makes POST /orders safe to retry |

```bash
curl -i $BASE/api/products -H "Accept: application/json" -H "X-Request-Id: my-trace-12345" | grep -i x-request-id
# X-Request-Id: my-trace-12345
```

---

### Q1. Walk me through a request to `POST /api/orders`, from `public/index.php` to the JSON.
**Level:** 🟡 Mid → 🔴 Senior

**Strong answer:**
1. `public/index.php` → `bootstrap/app.php` builds the Application. `handleRequest()` runs the HTTP Kernel.
2. Kernel bootstrap: load env and config, register exception handling, **register providers** (deferred ones only recorded), then **boot** them.
3. **Global middleware** (`AssignRequestId`, TrustProxies, HandleCors, ValidatePostSize, TrimStrings, ...).
4. Router matches the route, then **route middleware**: the api group (`SecurityHeaders`, `SubstituteBindings`), then `auth:sanctum`, then `idempotent`.
5. The container builds `OrderController` (injecting `OrderService`). The `StoreOrderRequest` FormRequest validates and authorizes, and returns 422/403 early if that fails.
6. Controller → service → JSON response. It travels back **out** through the same middleware in reverse; that is where `X-Request-Id` and the idempotency record get set.
7. Exceptions anywhere are caught by the pipeline and rendered (`bootstrap/app.php`). Then `terminate()` runs on terminable middleware and `afterResponse()` jobs, after the response is sent.

---

### Q2. Why is `AssignRequestId` global and not in the `api` group?
**Level:** 🟡 Mid

**Strong answer:**
- Route middleware only runs when a route **matches**. A 404 for `/api/nope` never reaches the api group, so it would have no request id. That's exactly the kind of error you want to trace.
- Global middleware runs before routing. `ArchitectureTest` asserts the 404 has the header.

---

### Q3. Why validate the incoming `X-Request-Id` instead of trusting it?
**Level:** 🔴 Senior

**Strong answer:**
- It's echoed into **response headers and logs**. A value with `\n` enables header/log injection (fake log lines), and a 10 KB value bloats every log line.
- The middleware accepts `[A-Za-z0-9._-]{8,128}` and otherwise generates a UUID. Keeping a sane caller id lets a gateway or frontend correlate across services.

---

### Q4. What does `Context::add()` give you over `Log::withContext()`?
**Level:** 🔴 Senior

**Strong answer:**
- Both add `request_id` to every log line of this request.
- `Context` also **serializes into queued jobs** dispatched during the request and restores them on the worker. One id then follows HTTP → `SendOrderConfirmation` job → mail log, across processes. You can grep a single id end to end.

---

### Q5. Middleware vs FormRequest vs Policy: where does each check go?
**Level:** 🟡 Mid

**Strong answer:**
- **Middleware:** cross-cutting, route-level, and independent of the specific resource: auth, rate limiting, request id, idempotency, headers.
- **FormRequest:** the shape of the input, plus `authorize()` for "may this user do this action".
- **Policy:** rules about a specific model instance ("may this user delete *this* product"), reused from FormRequests, `Gate::authorize` and controllers.
- Putting "is admin" checks in middleware for one route works, but it scatters authorization. Policies keep it in one place.
