# Login, Session & Logout — Situation-Based Q&A

**Endpoints:**
- `POST /api/auth/login` (public, throttled 6/min)
- `GET /api/auth/me` (Bearer token)
- `POST /api/auth/logout` (Bearer token)

**Code:** [AuthController](../../app/Http/Controllers/Api/AuthController.php), [LoginRequest](../../app/Http/Requests/Auth/LoginRequest.php)

---

### 1. A user logs in with the correct password

**Situation:** Valid email and password.

**Question:** What does the client get, and how does it use it?

**Answer:** `200` with `user` and `token`. Send the token on every protected request:

```
Authorization: Bearer 3|xYz...
```

---

### 2. A user types the wrong password

**Situation:** The email exists but the password is wrong.

**Question:** What is returned? Does it say whether the email or the password was wrong?

**Answer:** `422` with `"errors": { "email": ["The provided credentials are incorrect."] }`.
It returns the **same message** for "no such email" and "wrong password", so an attacker can't tell which emails are registered. The error sits on the `email` key so forms can show it in one place.

---

### 3. The same user logs in on a phone and a laptop

**Situation:** The user logs in from two devices.

**Question:** Does logging in on the laptop log out the phone?

**Answer:** No. Every login creates a **new, separate token**, so both devices stay logged in. Pass `device_name` (e.g. `"iphone"`, `"chrome-laptop"`) so tokens can be told apart in the `personal_access_tokens` table. If you leave it out, it defaults to `"api"`.

---

### 4. The user logs out on the phone

**Situation:** The phone calls `POST /api/auth/logout`.

**Question:** Is the laptop logged out too?

**Answer:** No. Logout deletes **only the token used for that request** (`currentAccessToken()->delete()`). The laptop's token still works.

**Follow-up:** How do we log the user out everywhere?
Resetting the password does this already (all tokens are deleted). For a dedicated "log out all devices" button, add an endpoint that runs `$request->user()->tokens()->delete()`.

---

### 5. The app reuses a token after logout

**Situation:** The app keeps the old token and calls `/api/auth/me`.

**Question:** What happens?

**Answer:** `401` with `{"message":"Unauthenticated."}`. The app should catch any `401`, clear its stored token, and send the user to the login screen.

---

### 6. A user stays logged in for six months

**Situation:** A token was created months ago and is still being used.

**Question:** Do tokens expire?

**Answer:** **Not at the moment.** `config/sanctum.php` has `'expiration' => null`, so tokens are valid until logout or password reset. To add expiry, set it in minutes, e.g. `'expiration' => 60 * 24 * 30` for 30 days. To remove expired rows from the database, schedule `php artisan sanctum:prune-expired`.

---

### 7. Someone tries to guess passwords

**Situation:** A script tries many passwords against one account.

**Question:** What stops it?

**Answer:** The `throttle:6,1` limit: 6 attempts per minute per IP, then `429`. The limit is shared with the other guest auth endpoints. This slows attacks but does not lock accounts, and an attacker with many IPs can get around it. For stronger protection, add a per-email limiter (e.g. `RateLimiter::for('login', ...)` keyed on email + IP).

---

### 8. The frontend needs the logged-in user's details on page refresh

**Situation:** The SPA reloads and only has the token in storage.

**Question:** How does it get the user back?

**Answer:** Call `GET /api/auth/me` with the token. It returns `{"user": {...}}`. A `401` means the token is no longer valid.

---

### 9. The old `GET /api/user` endpoint stopped working

**Situation:** An older client still calls `/api/user`.

**Question:** Where did it go?

**Answer:** It was replaced by `GET /api/auth/me`, which returns the user wrapped as `{"user": {...}}`. Update the client to the new URL.

---

## curl

```bash
# Login
curl -X POST http://localhost:8000/api/auth/login \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"john@example.com","password":"password123","device_name":"postman"}'

# Me
curl http://localhost:8000/api/auth/me \
  -H "Accept: application/json" -H "Authorization: Bearer YOUR_TOKEN"

# Logout
curl -X POST http://localhost:8000/api/auth/logout \
  -H "Accept: application/json" -H "Authorization: Bearer YOUR_TOKEN"
```
