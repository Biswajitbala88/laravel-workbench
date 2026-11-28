# Registration — Questions

**Code under discussion:** [AuthController@register](../../app/Http/Controllers/Api/AuthController.php), [RegisterRequest](../../app/Http/Requests/Auth/RegisterRequest.php), [User model](../../app/Models/User.php)

Register as originally written (today it returns `{message, data: {user, token, token_type, expires_at}}` through a shared `tokenResponse()` helper):

```php
public function register(RegisterRequest $request): JsonResponse
{
    $user = User::create($request->validated());
    $token = $user->createToken('api')->plainTextToken;
    return response()->json([... 'user' => $user, 'token' => $token], 201);
}
```

---

### Q1. Walk me through what happens between the request arriving and `User::create()` running
**Level:** 🟢 Junior

**Interviewer:** "A POST hits `/api/auth/register`. Before your controller's first line runs, what has Laravel already done?"

**Strong answer:**
- The request goes through global middleware, then route middleware: the `throttle:register` limiter (5/min per IP) is checked first, and over the limit it returns a 429.
- Laravel sees the `RegisterRequest` type-hint, builds the form request, runs `authorize()` (returns `true` here: anyone may register), then `rules()`.
- If validation fails, it throws a `ValidationException`. Because the route is under `api/*`, this renders as **422 JSON**, and the controller **never runs**.
- So the controller can assume `$request->validated()` holds clean data.

**Follow-up:** "Why use a FormRequest instead of `$request->validate()` in the controller?"
→ It keeps the controller thin, the rules can be reused and tested, it has an `authorize()` hook, and `prepareForValidation()` can normalise input (e.g. lowercasing the email).

**Red flags:** "The controller checks if validation passed." Not knowing that failure skips the controller.

---

### Q2. Is `User::create($request->validated())` safe from mass assignment?
**Level:** 🟡 Mid

**Interviewer:** "A junior on your team says 'we pass the request straight into `create()`, so someone can send `is_admin: true`.' Are they right?"

**Strong answer:**
- Not today. There are **two layers** of protection:
  1. `validated()` returns only keys that have rules: `name`, `email`, `password`. Extra fields are dropped.
  2. The model's `#[Fillable(['name','email','password'])]` would block anything else anyway.
- The danger is `$request->all()`, or someone later adding `is_admin` to `$fillable` "to make a seeder work".
- This repo now **has** an `is_admin` column. It's deliberately **not** fillable, admins are promoted only with `php artisan app:make-admin` (which uses `forceFill`), and `test_register_cannot_self_assign_admin` proves that sending `is_admin: true` is ignored.

**Follow-up:** "Which layer would you trust if you could keep only one?"
→ `validated()` / explicit field lists at the boundary. `$fillable` is a model-wide setting that changes for unrelated reasons. Having both is defence in depth.

**Red flags:** Suggesting `$guarded = []` "for convenience". Not knowing the difference between `validated()` and `all()`.

---

### Q3. How is the password stored, and what would you check in a code review?
**Level:** 🟢 Junior → 🟡 Mid

**Interviewer:** "Show me where the password gets hashed. I don't see `Hash::make()` anywhere."

**Strong answer:**
- The `User` model casts `'password' => 'hashed'`, so the cast hashes the value when it is assigned (bcrypt by default, set in `config/hashing.php`).
- `#[Hidden(['password','remember_token'])]` keeps it out of JSON, which matters because `register` returns `$user`.
- Review risk: if someone *also* calls `Hash::make()`, the `hashed` cast detects an already-hashed value and won't hash it twice. But if someone removes the cast, passwords end up stored **in plain text** with no error.

**Follow-up:** "Why bcrypt and not SHA-256?"
→ Password hashes must be **slow** and **salted**. SHA-256 is fast, so GPUs can try billions of guesses per second. bcrypt and argon2 have a configurable cost factor.

**Red flags:** "We encrypt passwords." (Hashing is one-way; encryption can be reversed.) Thinking MD5 or SHA plus a salt is fine.

---

### Q4. Registration says "email already taken". Isn't that user enumeration?
**Level:** 🔴 Senior

**Interviewer:** "Your forgot-password endpoint carefully hides whether an email exists. But register says 'The email has already been taken.' So what was the point?"

**Strong answer:**
- Correct: **registration leaks existence by design**. You can't let someone register a duplicate email without telling them something.
- It's a trade-off, and it should be stated, not hidden. The current mitigation is rate limiting (`throttle:register`, 5/min per IP), which makes bulk checking slow.
- If enumeration really matters (e.g. a health or dating app): always respond with "Check your email to continue". Send a "you already have an account" email to existing users and a verification link to new ones. Then the UI never reveals anything.

**Follow-up:** "What does that design cost?"
→ Worse UX (an extra email step), it needs email verification, and support load goes up. Most products accept the leak.

**Red flags:** "That's fine, emails aren't secret." Or not seeing the inconsistency with forgot-password at all.

---

### Q5. Two requests register the same email in the same millisecond
**Level:** 🔴 Senior

**Interviewer:** "Validation runs `unique:users,email`. Two identical requests arrive at the same time. What happens?"

**Strong answer:**
- `unique` is a **check-then-act** race: both requests can pass the SELECT before either INSERTs.
- What saves us is the **database unique index** on `users.email` (in the default migration). The second INSERT fails with `QueryException` (integrity constraint violation), which becomes a **500**, not a nice 422.
- Fix: catch `UniqueConstraintViolationException` around `create()` and turn it into a 422. The rule exists for a nice message; the index is what actually guarantees uniqueness.

**Follow-up:** "Where else in this codebase does the same pattern apply?"
→ Stock changes in [product-crud.md Q9](../products/product-crud.md#q9-two-users-buy-the-last-item-at-the-same-time). Any time a PHP check is followed by a write.

**Red flags:** "Validation prevents duplicates." Not knowing that the DB constraint is what really protects you.

---

### Q6. `John@Example.com` and `john@example.com`
**Level:** 🟡 Mid

**Interviewer:** "A user registered as `John@Example.com` and now can't log in with lowercase. Or maybe they can? Tell me what actually happens here."

**Strong answer:**
- It depends on the **database collation**. On MySQL with the default `utf8mb4_unicode_ci`, comparisons ignore case, so `unique` blocks the second form and `where('email', ...)` finds the user. On SQLite (used in the tests) or Postgres, they are **different values**.
- So tests can pass on SQLite while production behaves differently, or the reverse.
- Fix: normalise at the boundary with `prepareForValidation()` (`strtolower(trim($email))`) in both register and login, and maybe a `citext` column on Postgres.

**Red flags:** Assuming emails are always case-insensitive.

---

### Q7. Register returns a token. Good or bad?
**Level:** 🟡 Mid

**Interviewer:** "We log the user in on registration. Product loves it. What's the security or design cost?"

**Strong answer:**
- Good UX, one fewer round trip.
- Cost: **no email verification**. `MustVerifyEmail` is commented out, so anyone can create accounts with emails they don't own and use the API at once.
- If verification matters: still issue the token, but protect sensitive routes with the `verified` middleware, or issue it only after verification.

**Follow-up:** "Where would bots attack this endpoint?" → Mass sign-ups. Add a CAPTCHA, a stricter per-IP limiter, and possibly a block on disposable email domains.
