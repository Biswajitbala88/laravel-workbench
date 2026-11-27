# Registration — Situation-Based Q&A

**Endpoint:** `POST /api/auth/register` (public, throttled 6/min)
**Code:** [AuthController@register](../../app/Http/Controllers/Api/AuthController.php), [RegisterRequest](../../app/Http/Requests/Auth/RegisterRequest.php)

---

### 1. A new user signs up successfully

**Situation:** The mobile app sends name, email, password and password_confirmation.

**Question:** What comes back, and does the user need to log in afterwards?

**Answer:** `201 Created` with the user and a token. The user is **already logged in**: the app should store `token` and use it straight away. No separate login call is needed.

```json
{
  "message": "Registration successful.",
  "user": { "id": 1, "name": "John Doe", "email": "john@example.com", "...": "..." },
  "token": "1|abc123...",
  "token_type": "Bearer"
}
```

---

### 2. The user forgets to fill the "confirm password" field

**Situation:** The request has `password` but no `password_confirmation`.

**Question:** What error does the frontend get?

**Answer:** `422 Unprocessable Content`. The `password` field uses the `confirmed` rule, so the error is reported on `password`, not on `password_confirmation`:

```json
{
  "message": "The password field confirmation does not match.",
  "errors": { "password": ["The password field confirmation does not match."] }
}
```

Show this message under the password field.

---

### 3. Someone tries to register with an email that already exists

**Situation:** `john@example.com` is already registered and someone tries again.

**Question:** What happens?

**Answer:** `422` with `"errors": { "email": ["The email has already been taken."] }`. No new user is created.

**Follow-up:** Does this reveal that the email is registered?
Yes. Registration has to tell the user the email is taken, so it does reveal this. The forgot-password endpoint is designed **not** to reveal it (see [forgot-reset-password.md](forgot-reset-password.md#2-someone-requests-a-reset-for-an-email-that-isnt-registered)). Rate limiting (6/min) slows down anyone trying to check emails in bulk.

---

### 4. A user picks a 5-character password

**Situation:** `password = "abc12"`.

**Question:** Is it accepted?

**Answer:** No. The rule is `Password::defaults()`, which currently means **at least 8 characters**. You get a `422` on `password`.

To make the rule stricter (mixed case, numbers, symbols, breached-password check), set it once in `AppServiceProvider::boot()`:

```php
Password::defaults(fn () => Password::min(8)->mixedCase()->numbers()->uncompromised());
```

Both register and reset-password pick up the change, because both use `Password::defaults()`.

---

### 5. The frontend sends an empty body

**Situation:** A bug in the form sends `{}`.

**Question:** What does the API return?

**Answer:** `422` with errors for `name`, `email` and `password` together, so the form can highlight all of them at once.

---

### 6. Is the password stored safely?

**Situation:** A reviewer asks whether passwords are stored in plain text.

**Question:** How is the password saved?

**Answer:** Hashed. The `User` model casts `password` to `hashed`, so `User::create()` hashes it automatically (bcrypt by default). The `password` and `remember_token` fields are also `#[Hidden]`, so they never appear in JSON responses.

---

### 7. A tester hits register 10 times in a minute

**Situation:** A QA script loops the register endpoint.

**Question:** Why does it start failing?

**Answer:** The auth routes use `throttle:6,1`, which allows 6 requests per minute per IP. **The limit is shared** by register, login, forgot-password and reset-password, so 4 logins followed by 3 registers also hits it. The 7th request gets `429 Too Many Requests` with a `Retry-After` header. Wait a minute, or use the feature tests (`php artisan test --filter=AuthApiTest`), which don't run into this limit.

---

### 8. Does the user need to verify their email?

**Situation:** Product asks whether unverified emails can use the app.

**Question:** Is email verification enforced?

**Answer:** No. `MustVerifyEmail` is commented out on the `User` model, and no route uses the `verified` middleware. Any registered user can use the API immediately. Enforcing verification would need `MustVerifyEmail`, verification routes, and `verified` middleware on the protected routes.

---

## curl

```bash
curl -X POST http://localhost:8000/api/auth/register \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"name":"John Doe","email":"john@example.com","password":"password123","password_confirmation":"password123"}'
```
