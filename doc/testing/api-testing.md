# API Testing — Questions

**Code under discussion:** [AuthApiTest](../../tests/Feature/AuthApiTest.php), [ProductApiTest](../../tests/Feature/ProductApiTest.php), [ProductFactory](../../database/factories/ProductFactory.php), `phpunit.xml`

---

### Q1. Feature test vs unit test: which did we write and why?
**Level:** 🟢 Junior

**Strong answer:**
- **Feature tests**: they send real HTTP requests through routes, middleware, validation, the controller and the DB, and check the response. For a thin CRUD API, almost all the risk is in that wiring, so feature tests give the best confidence for the effort.
- Unit tests make sense when there's real domain logic, e.g. a price or discount calculator, or a stock reservation service.

---

### Q2. How do the tests avoid touching your real MySQL database?
**Level:** 🟢 Junior → 🟡 Mid

**Strong answer:**
- `phpunit.xml` sets `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`, and `RefreshDatabase` runs the migrations and wraps each test in a transaction that's rolled back.
- **The catch:** SQLite ≠ MySQL. Case sensitivity of emails ([registration Q6](../auth/registration.md#q6-johnexamplecom-and-johnexamplecom)), string-to-number comparisons ([product Q8](../products/product-crud.md#q8-apiproducts1abc-returns-product-1--explain)), and some `ALTER TABLE` behaviour all differ. A senior answer: run CI against the **same engine as production** (a MySQL service container), and keep SQLite for fast local runs if you like.

**Red flags:** Not knowing what `RefreshDatabase` does.

---

### Q3. How do you test forgot-password without sending email?
**Level:** 🟡 Mid

**Strong answer:**
- `Notification::fake()`, then `Notification::assertSentTo($user, ResetPassword::class, fn ($n) => ...)`. The callback can grab `$n->token` and use it to call `reset-password`, which tests the **whole flow** with no mail server and no log scraping.
- The test also checks that the reset URL uses the frontend format, and that all API tokens are revoked afterwards.

**Follow-up:** "What would you add?" → Tests for an expired token (`$this->travel(61)->minutes()`), a token reused after a reset, and the throttled case.

---

### Q4. How do you test an authenticated endpoint without logging in?
**Level:** 🟡 Mid

**Strong answer:**
- `Sanctum::actingAs($user)` (optionally with abilities) skips token creation. This is fast and makes the test about the endpoint, not about logging in.
- But keep **at least one** test that does the real flow (login → Bearer token → `/me` → logout → 401), because `actingAs` bypasses the token guard entirely. `test_user_can_login_and_access_me_and_logout` covers this.

---

### Q5. The test suite passes. The rate limiter is broken. How?
**Level:** 🔴 Senior

**Interviewer:** "We found the shared throttle bucket by hand, not through a test. Why didn't the tests catch it, and should they?"

**Strong answer:**
- Each test makes only a few requests, and the cache-based limiter (array cache in testing) is **reset between tests**, so nothing ever reaches 6.
- To test it: fire N requests in one test and assert the next one returns 429 with a `Retry-After` header. Better still, test the **intended** behaviour: "failed logins don't block forgot-password". That test would have failed and exposed the shared-bucket design.
- That test now exists: `test_failed_logins_do_not_block_password_reset_or_other_accounts`.
- Treat security behaviour (limits, authorization, 403s) as features that need tests, not as infrastructure.

---

### Q6. What's missing from this test suite before you'd ship?
**Level:** 🔴 Senior

**Strong answer (any good subset):**
- **Authorization:** a non-admin gets 403 on writes. ✅ Now covered.
- **Rate limits:** see Q5. ✅ Now covered.
- **Contract tests:** `assertJsonStructure` on every endpoint, so response-shape changes are caught (partly covered now) ([api-errors Q6](../error-handling/api-errors.md#q6-the-frontend-team-says-your-api-is-inconsistent)).
- **Concurrency:** purchase or stock decrements under parallel requests (hard to unit test; use a DB-level test or load test).
- **MySQL in CI** (Q2).
- **Mutation testing** (Infection) or coverage checks on the validation rules. Do the tests fail if someone removes `min:0`?
