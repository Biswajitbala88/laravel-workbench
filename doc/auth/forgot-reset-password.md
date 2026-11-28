# Password Reset — Interview Questions

**Code under discussion:** [AuthController](../../app/Http/Controllers/Api/AuthController.php) (`forgotPassword`, `resetPassword`), [AppServiceProvider](../../app/Providers/AppServiceProvider.php) (reset URL), `config/auth.php` → `passwords.users` (`expire: 60`, `throttle: 60`)

---

### Q1. Design a password reset flow from scratch, then compare it with this one
**Level:** 🟡 Mid → 🔴 Senior

**Interviewer:** "Whiteboard a secure reset flow. Then tell me what Laravel does differently, if anything."

**Strong answer — the properties that matter:**
1. Token is **random and high-entropy** (Laravel: 64 hex characters from a secure random source).
2. Token is **stored hashed**: Laravel stores a bcrypt hash in `password_reset_tokens`, so a DB leak doesn't hand over working links.
3. Token is **bound to one email**, valid for **one use**, and **expires** (60 min here).
4. **Only one active token** per user: a new request replaces the old one.
5. Requests are **rate-limited** per email (one per 60 s) to stop email bombing.
6. The response **doesn't reveal** whether the account exists.
7. A successful reset **ends all existing sessions/tokens**. This code calls `$user->tokens()->delete()`, which is done explicitly because Laravel's broker doesn't revoke Sanctum tokens for you.

**Follow-up:** "Why does the link carry the email as well as the token?" → The stored token is hashed with bcrypt, so it can't be looked up by token. The email finds the row, then `Hash::check` compares the tokens.

---

### Q2. Why do we revoke all API tokens on reset? Isn't that annoying?
**Level:** 🟡 Mid

**Strong answer:**
- The usual reason someone resets is "I think I've been compromised". If the attacker's stolen token survived the reset, the reset would be pointless.
- Yes, every device gets logged out. That's the right default. A "keep this device logged in" option is a product decision, not a security default.

**Red flags:** "Changing the password invalidates tokens automatically." With Sanctum it doesn't: tokens don't depend on the password hash.

---

### Q3. The reset link points to `localhost:8000/reset-password`, which 404s
**Level:** 🟢 Junior → 🟡 Mid

**Interviewer:** "QA says the email link is broken. The backend has no web pages. What's going on?"

**Strong answer:**
- Laravel's `ResetPassword` notification links to a web route named `password.reset` by default. This app overrides that with `ResetPassword::createUrlUsing()` to point at `config('app.frontend_url')`, which falls back to `APP_URL` while `FRONTEND_URL` is unset.
- So: set `FRONTEND_URL` per environment, and make sure the frontend has a `/reset-password` page that reads `token` and `email` from the URL and POSTs them to the API.

**Follow-up:** "Any security concern with putting the token in a URL?"
→ URLs end up in browser history, server logs and `Referer` headers. Mitigations: short expiry, single use, and having the frontend page move the token into memory and clean the URL with `history.replaceState`. Also set `Referrer-Policy: no-referrer` on that page.

---

### Q4. Host-header injection: could an attacker make us email *their* link?
**Level:** 🔴 Senior

**Interviewer:** "Some frameworks build reset links from the request's Host header. Is this app vulnerable?"

**Strong answer:**
- The attack: send forgot-password for the victim with `Host: evil.com`. If the link is built from the request host, the victim gets a genuine email linking to `evil.com/reset?token=...`. One click and the attacker has the token.
- Here the URL comes from **config** (`FRONTEND_URL` / `APP_URL`), not the request, so it isn't vulnerable. Any code that uses `url()` / `route()` for emails should also configure `TrustHosts` so a forged host is rejected.

**Red flags:** Never having heard of it. (Missing it is OK for mid level; for senior it's expected.)

---

### Q5. The forgot-password message is identical. Is enumeration really solved?
**Level:** 🔴 Senior · **✅ Fixed in this repo**

**Interviewer:** "We return the same message whether or not the email exists. Can I still tell the difference?"

**Strong answer — there are two side channels:**
1. **Timing:** `ResetPassword` is **not queued** (it doesn't implement `ShouldQueue`). For a real user, the request writes a token, bcrypt-hashes it and **sends email over SMTP during the request**, which can take hundreds of milliseconds. Unknown emails return almost instantly. Fix: queue the notification (a custom notification implementing `ShouldQueue`, or `sendPasswordResetNotification()` on `User` dispatching to a queue).
2. **The throttle response:** a second request within 60 s returns **422 "Please wait before retrying."**, but only for emails that exist, because no throttle entry is created for unknown ones. Fix: return the same 200 message for the throttled case too, or keep a throttle entry for unknown emails as well.

**Follow-up:** "Is queuing alone enough for timing?" → It removes the SMTP delay, but there's still DB work (a token insert and a bcrypt hash) that only happens for real users. To fully close it, return the response first and do all the work after it (`dispatch()->afterResponse()`).

**How this repo fixed it:** `forgotPassword()` validates the email, then wraps the whole `Password::sendResetLink()` in `dispatch(fn () => ...)->afterResponse()`. The response is sent **before** the user lookup, token write or email. Every request gets the same 200 body with no difference in timing, and the resend window still works but silently. It needs no queue worker. Test: `test_forgot_password_response_is_identical_for_unknown_known_and_resend`.

**Trade-off to discuss:** after-response work runs in the same PHP process, so there are no retries. A mail failure is logged, and the user simply never gets the email. A queued job with retries is more reliable (see Q8), but needs a worker running in every environment.

**Red flags:** "Same JSON, so it's secure."

---

### Q6. A user clicks the link after 2 hours, or for the second time
**Level:** 🟢 Junior

**Strong answer:**
- Both return **422 "This password reset token is invalid."**: the first because it's past `expire: 60` minutes, the second because the token row is deleted after a successful reset.
- The UI should offer "send a new link". Bonus point: the error deliberately doesn't say *which* of the two happened.

---

### Q7. The reset fails validation (password too short). Is the token used up?
**Level:** 🟡 Mid

**Strong answer:**
- No. The FormRequest rejects it with a 422 **before** `Password::reset()` runs, so the token is still valid and the user can try again.
- Edge case: if the token is wrong, Laravel doesn't delete the row. An attacker can't brute-force it anyway: 64 hex characters, a bcrypt check per attempt, and the route throttle.

---

### Q8. Email delivery is down for an hour. What happens to forgot-password?
**Level:** 🔴 Senior

**Strong answer:**
- Before the fix it was synchronous: the mailer threw inside the request, so the user got a **500**. Now (after-response, Q5) the user always gets the 200, and the failure only shows in the logs. That's better for the user, but **silent**: you need log alerting on mail exceptions.
- With a **queued** notification, the job retries with backoff and failed jobs go to `failed_jobs` for replay. That's the next step if delivery reliability matters more than having no worker to run.
- Monitoring: alert on mail failures and a growing queue.
