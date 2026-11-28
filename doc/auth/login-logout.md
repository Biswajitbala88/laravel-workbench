# Login, Tokens & Logout — Interview Questions

**Code under discussion:** [AuthController](../../app/Http/Controllers/Api/AuthController.php), [routes/api.php](../../routes/api.php), `config/sanctum.php`

Login as originally written (the version the questions below pick apart; see Q6 and Q7 for the fixed code):

```php
public function login(LoginRequest $request): JsonResponse
{
    $user = User::where('email', $request->email)->first();
    if (! $user || ! Hash::check($request->password, $user->password)) {
        throw ValidationException::withMessages(['email' => ['The provided credentials are incorrect.']]);
    }
    $token = $user->createToken($request->input('device_name', 'api'))->plainTextToken;
    ...
}
```

---

### Q1. Sanctum token vs session cookie vs JWT: why did we pick this?
**Level:** 🟡 Mid → 🔴 Senior

**Interviewer:** "Defend Sanctum personal access tokens for this API. Why not JWT?"

**Strong answer:**
- **Sanctum tokens** are opaque random strings stored (hashed) in `personal_access_tokens`. Every request does a DB lookup. In return you get **instant revocation**: delete the row and the token is dead.
- **JWT** is self-contained and signed, with no DB lookup. But you **can't revoke** one before it expires without adding a denylist, which brings back the DB lookup anyway.
- **Session cookies** (Sanctum's SPA mode) are best for a first-party SPA on the same domain: httpOnly, nothing for JS to steal. But they need CSRF handling and don't suit mobile apps.
- For a mobile plus third-party API with logout and password-reset revocation, Sanctum tokens are the simple, correct choice.

**Follow-up:** "When would JWT actually win?" → Many services verifying tokens without a shared DB, at very high request rates. Even then, use short-lived access tokens plus refresh tokens.

**Red flags:** "JWT is more secure." Not knowing that JWTs can't be revoked.

---

### Q2. The database gets leaked. Can the attacker use the tokens?
**Level:** 🔴 Senior

**Interviewer:** "Someone dumps `personal_access_tokens`. How bad is it?"

**Strong answer:**
- Sanctum stores **`hash('sha256', $token)`**, not the token itself. The client holds `id|plaintext`, and the server hashes the incoming plaintext and compares.
- So a DB dump gives you hashes of 40-character random strings. You can't reverse them or brute-force them in practice. Unlike passwords, they are high-entropy, so a fast hash is fine here.
- What *does* leak: user IDs, `last_used_at`, token names (device names), and abilities.

**Follow-up:** "Then why is a fast hash fine for tokens but not for passwords?"
→ Passwords are low-entropy and written by people, so attackers can guess them from a dictionary. Random 40-character tokens have nothing to guess from.

**Red flags:** "Tokens are stored encrypted" or "in plain text".

---

### Q3. The user logs out on their phone. Is their laptop logged out?
**Level:** 🟢 Junior

**Interviewer:** "Explain exactly what `logout` deletes."

**Strong answer:**
- `$request->user()->currentAccessToken()->delete()` deletes **only the token used for this request**. Each login creates its own token (named by `device_name`), so other devices stay logged in.
- "Log out everywhere" would be `$request->user()->tokens()->delete()`. Password reset already does this.

**Follow-up:** "What does the phone get on its next request with the old token?" → `401 Unauthenticated`. The client should clear its stored token and show the login screen.

---

### Q4. Where should the mobile app store the token? And the web SPA?
**Level:** 🟡 Mid

**Strong answer:**
- **Mobile:** Keychain (iOS) or Keystore / EncryptedSharedPreferences (Android). Never plain prefs or logs.
- **Web:** `localStorage` can be read by any injected script (XSS). For a first-party SPA, better to switch to Sanctum's **cookie/session mode** (httpOnly cookies plus CSRF). If you must keep a Bearer token in the browser, keep it in memory and keep it short-lived.

**Red flags:** "localStorage is fine, it's HTTPS." (HTTPS doesn't protect against XSS.)

---

### Q5. A laptop is stolen. What's the blast radius?
**Level:** 🔴 Senior · **✅ Fixed in this repo**

**Interviewer:** "A user's laptop with a stored token is stolen. How long can the thief use the API?"

**Strong answer:**
- Before the fix, `config/sanctum.php` had `'expiration' => null`, so **forever**, until the user logs out *from that device* (which they can't) or resets their password (which deletes all tokens).
- Fixes, from easiest to most complete:
  1. Set `expiration` (e.g. 30 days) and schedule `sanctum:prune-expired`.
  2. Use `$token->expiresAt` for sliding or per-device expiry.
  3. Add a "devices" screen: list `tokens()` with their name and `last_used_at`, and let the user revoke one.
  4. For high-risk apps: short-lived access tokens plus rotating refresh tokens.

**How this repo fixed it:** `'expiration' => env('SANCTUM_TOKEN_EXPIRATION', 60 * 24 * 30)` (30 days). Login and register pass the same `expiresAt` to `createToken()` and return `expires_at`, so clients know when to log in again. `routes/console.php` schedules `sanctum:prune-expired --hours=24` daily. Test: `test_tokens_expire`.

**Follow-up:** "How does expiry affect the mobile UX?" → Users get logged out unexpectedly unless you refresh before expiry. That's why refresh tokens exist.

---

### Q6. The login endpoint leaks which emails exist, without saying so
**Level:** 🔴 Senior · **✅ Fixed in this repo**

**Interviewer:** "Both failures return the same message. Is there still a way to tell 'unknown email' from 'wrong password'?"

**Strong answer:**
- **Timing.** When the user doesn't exist, the `!$user ||` short-circuit means `Hash::check()` **never runs**. bcrypt takes about 50–100 ms on purpose, so unknown emails respond noticeably faster. That's measurable over the network across many requests.
- Fix options:
  1. **Use the framework.** `Auth::guard('web')->validate($request->only('email', 'password'))` checks credentials **without** logging in, and Laravel's `SessionGuard` wraps the check in `Illuminate\Support\Timebox`, so every call takes at least the same minimum time. Then load the user and create the token as before.
  2. **Do it by hand:** always run `Hash::check()`, against a dummy bcrypt hash when the user doesn't exist.
- Knowing *why* `Auth::attempt()` / `validate()` uses a Timebox, and that this hand-written query doesn't, is the senior-level answer.

**How this repo fixed it, and why the Timebox wasn't enough:** we first switched to `Auth::guard('web')->validate()` and **measured**: 233 ms for unknown emails vs 313 ms for real ones. The Timebox only guarantees a **200 ms minimum**, and bcrypt at `BCRYPT_ROUNDS=12` takes longer than that on its own, so the gap remained. The final fix always runs **exactly one** `Hash::check()`, against a cached dummy hash (made with the current hashing config) when the user doesn't exist. Measured afterwards: about 250 ms on both paths.

> Senior takeaway: a timing defence that depends on a fixed time window breaks when hardware or cost settings change. Doing **equal work** on both paths doesn't. And measure it: don't assume the framework covers you.

**Follow-up:** "Is it worth fixing, given register already leaks emails?"
→ A good candidate weighs it: register is rate-limited and visible to monitoring, while timing attacks are quiet. Many teams fix it because it's cheap. Either way, the reasoning matters more than the verdict.

**Red flags:** "Same message, so no leak."

---

### Q7. Design brute-force protection for login
**Level:** 🔴 Senior · **✅ Fixed in this repo**

**Interviewer:** "We have `throttle:6,1` on all the guest auth routes. Is that enough?"

**Strong answer:**
- `throttle:6,1` keys **per IP** (`sha1(domain|ip)`), and the key **doesn't include the route**. So register, login, forgot and reset all share **one bucket of 6 per minute**. A user who mistypes a password 4 times and then clicks "forgot password" twice is now locked out of both.
- Per-IP alone also fails against botnets (many IPs, one account), and hurts NAT users (offices, mobile carriers: one IP, many people).
- Better design, using named limiters in `AppServiceProvider`:
  ```php
  RateLimiter::for('login', fn (Request $r) => [
      Limit::perMinute(5)->by(strtolower($r->email).'|'.$r->ip()),   // stops guessing one account
      Limit::perMinute(30)->by($r->ip()),                             // stops one IP spraying
  ]);
  ```
  Then use `->middleware('throttle:login')`, with separate limiters for register and forgot.

**How this repo fixed it:** `AppServiceProvider::configureRateLimiting()` defines three named limiters, each with its own key prefix so buckets never overlap: `login` and `password` (5/min per email+IP **and** 20/min per IP), and `register` (5/min per IP). Test: `test_failed_logins_do_not_block_password_reset_or_other_accounts` checks that the 6th wrong password for one account is throttled, another account from the same IP can still log in, and forgot-password still works.
- Beyond that: back off exponentially or require a CAPTCHA after N failures, alert on many accounts failing from one IP, and offer 2FA.

**Follow-up:** "Why not lock the account after 5 failures?" → Then anyone can lock **any** user out on purpose (a denial-of-service attack). Prefer delays or a CAPTCHA over hard lockouts.

---

### Q8. `/api/auth/me` returns 401 for a valid token, but only in production
**Level:** 🟡 Mid (debugging)

**Interviewer:** "Works locally. In production behind Nginx, every protected call is 401. Where do you look?"

**Strong answer:**
- Is the `Authorization` header reaching PHP? Apache/FastCGI setups sometimes **strip it**. Check `$request->header('Authorization')` in a debug log, or the server config.
- Are tokens being created in a different DB/connection than the one being read?
- Is the token being sent with the `id|` prefix? Some clients only keep the part after the pipe.
- Did a password reset or `tokens()->delete()` revoke it?
- Is the client sending `Bearer` with the right spelling and spacing?

**Red flags:** Starting by rewriting the auth code instead of checking the request.

---

### Q9. We changed `/api/user` to `/api/auth/me`. How do you roll that out?
**Level:** 🟡 Mid → 🔴 Senior

**Strong answer:**
- Removing a route breaks old mobile app versions that users haven't updated (you can't force updates).
- Keep the old route as an alias for a deprecation window. Return a `Deprecation` / `Sunset` header, track how much it's used, and remove it once traffic is near zero.
- Longer term: version the API (`/api/v1`), and treat response shapes as a contract.

**Red flags:** "Just tell the mobile team to update."
