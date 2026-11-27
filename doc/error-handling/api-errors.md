# API Errors — Situation-Based Q&A

**Code:** `withExceptions()` in [bootstrap/app.php](../../bootstrap/app.php)

## Status codes at a glance

| Status | When | Body |
|---|---|---|
| 401 | Missing, invalid or revoked token | `{"message":"Unauthenticated."}` |
| 404 | Missing record or unknown API URL | `{"success":false,"message":"Product not found."}` |
| 405 | Wrong HTTP method for a URL | `{"message":"The PATCH method is not supported..."}` |
| 422 | Validation failed / wrong credentials / bad reset token | `{"message":"...","errors":{"field":["..."]}}` |
| 429 | Rate limit hit (guest auth routes share 6/min per IP) | `{"message":"Too Many Attempts."}` + `Retry-After` header |
| 500 | Server error | Generic message when `APP_DEBUG=false` |

---

### 1. A record isn't found

**Situation:** `GET /api/products/999`.

**Question:** What does the client get, and why not Laravel's default error?

**Answer:**

```json
{ "success": false, "message": "Product not found." }
```

A custom handler for `NotFoundHttpException` on `api/*` builds the message from the model name. So a future `Order` model automatically returns "Order not found.", with no extra code. Laravel's default body (with `APP_DEBUG=true`) included the exception class, file paths and a full stack trace, which shouldn't be shown to clients.

---

### 2. The client calls a URL that doesn't exist

**Situation:** A typo: `GET /api/prodcts`.

**Question:** What's returned?

**Answer:** `404` `{"success": false, "message": "Resource not found."}`. Web routes (non-`/api`) still use Laravel's normal 404 page.

---

### 3. The form needs field-level error messages

**Situation:** The frontend wants to show errors under each input.

**Question:** What shape are validation errors?

**Answer:** Always `422` in Laravel's standard format. `errors` is keyed by field name, with a list of messages for each:

```json
{
  "message": "The name field is required. (and 1 more error)",
  "errors": {
    "name": ["The name field is required."],
    "price": ["The price field must be at least 0."]
  }
}
```

Loop over `errors` and show `errors[field][0]` under each input.

---

### 4. How should the client decide what went wrong?

**Situation:** A frontend dev asks whether they should read `message` or the status code.

**Question:** What is the contract?

**Answer:** **Use the HTTP status code** for the logic (401 → log in again, 404 → show "not found", 422 → show field errors, 429 → wait and retry). Use `message` only for display. Note that only 404 responses include `"success": false` today; other errors don't, so don't rely on `success`.

---

### 5. A request without `Accept: application/json` hits a protected route

**Situation:** A client calls `GET /api/auth/me` with no `Accept` header and no valid token.

**Question:** Does it still get a proper 401?

**Answer:** Yes: `401 {"message":"Unauthenticated."}`. This used to crash with `500 "Route [login] not defined."`. Laravel's auth middleware tried to redirect guests to a web `login` route, which this API-only app doesn't have. It's fixed in `bootstrap/app.php`, which tells the middleware not to redirect `api/*` requests:

```php
$middleware->redirectGuestsTo(
    fn (Request $request) => $request->is('api/*') ? null : route('login'),
);
```

Sending `Accept: application/json` is still good practice: it makes every response, including validation errors, predictable JSON.

---

### 6. Errors in staging show file paths and stack traces

**Situation:** A 500 error on staging shows the full exception.

**Question:** Why, and how do we stop it?

**Answer:** `APP_DEBUG=true` is set on that server. Debug mode is useful locally but leaks internal paths (and sometimes config values) to anyone. On staging and production, set:

```env
APP_DEBUG=false
```

Clients then get a generic `{"message":"Server Error."}`, and the details go to `storage/logs/laravel.log`.

---

### 7. The client sends PATCH to `/api/products`

**Situation:** The client sends `PATCH /api/products` without an ID.

**Question:** What happens?

**Answer:** `405 Method Not Allowed`. Update and delete only exist on `/api/products/{id}`.
