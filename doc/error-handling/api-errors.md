# API Error Handling — Questions

**Code under discussion:** `withMiddleware()` and `withExceptions()` in [bootstrap/app.php](../../bootstrap/app.php)

```php
$middleware->redirectGuestsTo(fn (Request $r) => $r->is('api/*') ? null : route('login'));

$exceptions->shouldRenderJsonWhen(fn (Request $r) => $r->is('api/*') || $r->expectsJson());
$exceptions->render(function (NotFoundHttpException $e, Request $r) { /* {"message":"Product not found."} */ });
```

---

### Q1. 400, 401, 403, 404, 409, 422, 429: pick the right one
**Level:** 🟢 Junior → 🟡 Mid

**Interviewer:** "For each situation, which status code?"

| Situation | Answer | Why |
|---|---|---|
| Malformed JSON body | **400** | Request can't be parsed at all |
| No token / expired token | **401** | We don't know who you are |
| Logged in, but not an admin | **403** | We know who you are; the answer is no |
| Product ID doesn't exist | **404** | |
| Registering an email that already exists | **422** (Laravel) or **409** | Laravel treats it as validation. 409 Conflict is also defensible |
| Out of stock at checkout | **409** or **422** | A conflict with the current state of the resource |
| 7th login in a minute | **429** + `Retry-After` | |

**Red flags:** Returning 200 with `"success": false` for errors. Using 500 for validation.

---

### Q2. Why does a missing product show `{"message":"Product not found."}` instead of Laravel's default?
**Level:** 🟡 Mid

**Strong answer:**
- Route model binding throws `ModelNotFoundException`, which Laravel converts to `NotFoundHttpException` (keeping the original as `getPrevious()`).
- The custom renderer reads the model name from the previous exception, so any future model automatically gets "Order not found." and similar.
- With `APP_DEBUG=true`, the default body included the exception class, **server file paths** and a full **stack trace**. That's information disclosure.

**Follow-up:** "Why `NotFoundHttpException` and not `ModelNotFoundException` in the renderer?" → By the time renderers run, the framework has already converted it. Catching the HTTP exception also covers unknown routes ("Resource not found.").

---

### Q3. Why did an unauthenticated request without `Accept: application/json` return a 500?
**Level:** 🔴 Senior (debugging)

**Interviewer:** "Before our fix, `curl /api/auth/me` with no headers gave `500 Route [login] not defined`. Explain it end to end."

**Strong answer:**
- The `auth:sanctum` middleware fails and builds an `AuthenticationException`. If the request **doesn't expect JSON**, it calculates a redirect target by calling `route('login')`.
- This is an API-only app with no `login` route, so `route()` throws **while the exception is being built**. That's a new, unrelated error, and it becomes a 500.
- `shouldRenderJsonWhen` didn't help, because it only affects *rendering*, and the crash happened before rendering.
- Fix: `redirectGuestsTo()` returns `null` for `api/*`, so there's no redirect and the normal JSON 401 is rendered.

**Follow-up:** "How would you have found this in production?" → 500s with `RouteNotFoundException` in logs or Sentry, coming only from clients that don't send `Accept`: webhooks, curl scripts, some HTTP libraries.

---

### Q4. `APP_DEBUG=true` on staging. Why does it matter if staging isn't public?
**Level:** 🟡 Mid

**Strong answer:**
- Staging is usually reachable (from a VPN, by partners, or by accident), and it often has **real credentials** or a copy of production data.
- Debug pages show file paths, SQL, environment variables and stack traces, a map for attackers. With debug off, clients get `{"message":"Server Error."}` and the details go to logs.
- The 429 response in this app shows it: with debug on, even a rate-limit response includes the full stack trace.

**Red flags:** "It's only staging."

---

### Q5. A 500 happens in production. What does the client see, and what do *you* see?
**Level:** 🟡 Mid → 🔴 Senior

**Strong answer:**
- Client: a generic message, plus ideally a **request/correlation ID** they can send to support.
- You: a structured log with the same ID, the user ID and the route, sent to Sentry/Bugsnag/Flare with alerting. Use `$exceptions->context()` to add the user and request ID to every log entry.
- Not every exception needs reporting: `dontReport` / `throttle` noisy ones so real alerts aren't drowned out.

---

### Q6. The frontend team says your API is inconsistent
**Level:** 🔴 Senior · **✅ Fixed in this repo**

**Interviewer:** "Look at the responses: register returns `{user, token}`, `me` returns `{user}`, products return `{data}`, 404 has `success`, 422 doesn't. What would you do?" *(This is how the API looked before the fix.)*

**Strong answer:**
- Agree it's inconsistent. It happens when each endpoint is written separately.
- Standardise:
  - **Success:** use **API Resources** (`ProductResource`, `UserResource`) for the `{data: ...}` envelope, control over which fields are exposed (instead of dumping the model), and `ProductResource::collection($paginator)` for consistent pagination `meta` and `links`.
  - **Errors:** pick one shape for every error (e.g. `{message, errors?, code?}`) and either drop `success` everywhere or add it everywhere. RFC 9457 (`application/problem+json`) is a standard option.
- Roll it out under `/api/v2`, or change one endpoint at a time alongside the frontend, because it's a breaking change.
- Write the contract down (OpenAPI) and test it.

**How this repo fixed it:**
- `UserResource` and `ProductResource` choose exactly which fields are exposed (no more dumping the model), with `JsonResource::withoutWrapping()` so controllers set the envelope explicitly.
- Every success is `{message?, data}`. Login and register put the user and token under `data`. Lists use `ProductResource::collection($paginator)`, which gives `{data, links, meta}`.
- Every error is `{message, errors?}`. `success` was removed from the 404 body, so no error response has it.
- Tests use `assertJsonStructure` to pin the shapes down (`test_product_response_shape`, `test_user_can_register`).
- **This was a breaking change for clients:** `token` moved to `data.token`, `me` returns `data` instead of `user`, and pagination `total` moved to `meta.total`. In a real team it would have gone out as `/api/v2`, or in step with the frontend release.

**Red flags:** "The frontend should just handle it."

---

### Q7. A webhook provider sends `PATCH /api/products` and gets 405
**Level:** 🟢 Junior

**Strong answer:** `apiResource` only registers PATCH on `/api/products/{product}`. There's no update route for the whole collection, so Laravel returns **405 Method Not Allowed**, which correctly says the URL exists but not that method. The integration needs to include the ID.
