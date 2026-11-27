# Forgot & Reset Password — Situation-Based Q&A

**Endpoints:**
- `POST /api/auth/forgot-password` (public, throttled 6/min)
- `POST /api/auth/reset-password` (public, throttled 6/min)

**Code:** [AuthController](../../app/Http/Controllers/Api/AuthController.php), reset link URL in [AppServiceProvider](../../app/Providers/AppServiceProvider.php)
**Config:** `config/auth.php` → `passwords.users` (`expire: 60`, `throttle: 60`)

## How the flow works

1. The user submits their email to `forgot-password`.
2. Laravel stores a **hashed** token in `password_reset_tokens` and emails a link:
   `{FRONTEND_URL}/reset-password?token=...&email=...`
3. The frontend page reads `token` and `email` from the URL and asks for a new password.
4. The frontend posts `token`, `email`, `password` and `password_confirmation` to `reset-password`.
5. The password is updated, the token is used up, and **all API tokens for the user are revoked**.

---

### 1. A user says "I never received the reset email" (local development)

**Situation:** Testing on your machine, no email arrives.

**Question:** Where is it?

**Answer:** `.env` has `MAIL_MAILER=log`, so emails are written to `storage/logs/laravel.log` and never actually sent. Get the token with:

```bash
grep -o 'reset-password?token=[a-f0-9]*' storage/logs/laravel.log | tail -1
```

On staging or production, set a real mailer (SMTP, SES, Mailgun, etc.) in `.env`.

---

### 2. Someone requests a reset for an email that isn't registered

**Situation:** `forgot-password` with `nobody@example.com`.

**Question:** Does the API say "email not found"?

**Answer:** No. It returns `200` with the same message as for a real account:

```json
{ "message": "If that email is registered, a password reset link has been sent." }
```

This is deliberate: it stops attackers from using this endpoint to find out which emails have accounts.

---

### 3. The user clicks "Send reset link" twice in a row

**Situation:** Two requests for the same email within a few seconds.

**Question:** What happens to the second one?

**Answer:** `422` with `"errors": {"email": ["Please wait before retrying."]}`. Laravel allows one reset email per address every **60 seconds** (`throttle: 60`). The frontend should disable the button for a minute after sending.

**Follow-up:** Does a *new* email cancel the old link?
Yes. Only one token is stored per email. A new request replaces the old one, so only the **latest** link works.

---

### 4. The user opens the reset link the next day

**Situation:** The link is 2 hours old.

**Question:** Does it still work?

**Answer:** No. Tokens expire after **60 minutes** (`expire: 60`). `reset-password` returns:

```json
{ "message": "This password reset token is invalid.", "errors": { "email": ["This password reset token is invalid."] } }
```

The frontend should offer a "send a new link" button when it sees this.

---

### 5. The user uses the same reset link twice

**Situation:** The password is reset, then the user clicks the link again.

**Question:** Can the token be reused?

**Answer:** No. It is deleted after a successful reset, so the second try gets the same "token is invalid" `422`.

---

### 6. The reset link points to a page that doesn't exist

**Situation:** The email link opens `http://localhost:8000/reset-password?...` and shows a 404.

**Question:** Why?

**Answer:** This is an API-only backend, so there's no reset page in it. The link uses `FRONTEND_URL`, falling back to `APP_URL` when it isn't set, and `FRONTEND_URL` is not set in `.env` yet. Set it to your frontend app, which must have a `/reset-password` page:

```env
FRONTEND_URL=https://app.example.com
```

---

### 7. After resetting, the user's mobile app suddenly asks them to log in again

**Situation:** The user reset their password on the web, and the mobile app gets `401`.

**Question:** Is that a bug?

**Answer:** No, it's intended. A successful reset runs `$user->tokens()->delete()`, logging out **every device**. If someone else had stolen a token, the reset locks them out too. The user just logs in again with the new password.

---

### 8. Someone tries to reset another user's password with their own token

**Situation:** An attacker gets a valid token for `a@x.com` and submits it with `email = b@x.com`.

**Question:** Does it work?

**Answer:** No. The token is checked against the stored hash for **that specific email**. A token for one email is invalid for any other, and the result is a `422`.

---

### 9. The new password is too short or doesn't match the confirmation

**Situation:** `password = "abc"`, or the two fields differ.

**Question:** What is returned?

**Answer:** `422` on `password`. The rules are the same as registration (`confirmed` + `Password::defaults()`, minimum 8 characters). The token is **not** used up, so the user can fix the password and submit again.

---

## curl

```bash
# 1. Request link
curl -X POST http://localhost:8000/api/auth/forgot-password \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"john@example.com"}'

# 2. Grab token (local, MAIL_MAILER=log)
grep -o 'reset-password?token=[a-f0-9]*' storage/logs/laravel.log | tail -1

# 3. Reset
curl -X POST http://localhost:8000/api/auth/reset-password \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"token":"RESET_TOKEN","email":"john@example.com","password":"newpassword123","password_confirmation":"newpassword123"}'
```
