# Laravel API — Senior Interview Question Bank

Situation-based interview questions built on **this codebase**: a Laravel 13 API with Sanctum auth, products, orders, payments, webhooks, queues and caching.
Every question starts from something real in the code, so you can open the file and point to the line during an interview.

## How each question is structured

| Part | What it is |
|---|---|
| **Level** | 🟢 Junior · 🟡 Mid · 🔴 Senior: the level at which a candidate is expected to answer well |
| **Interviewer** | The question, framed as a real situation |
| **Strong answer** | What a good candidate says |
| **Follow-up** | Where the interviewer pushes next |
| **Red flags** | Answers that lose points |

## Question bank

| Topic | File | Qs | Focus |
|---|---|---|---|
| Registration | [auth/registration.md](auth/registration.md) | 7 | Validation, hashing, mass assignment, enumeration |
| Login & tokens | [auth/login-logout.md](auth/login-logout.md) | 9 | Sanctum internals, token lifecycle, timing attacks, brute force |
| Password reset | [auth/forgot-reset-password.md](auth/forgot-reset-password.md) | 8 | Reset flow design, token security, side channels |
| Product CRUD | [products/product-crud.md](products/product-crud.md) | 10 | Authorization, money, pagination, race conditions, route binding |
| Database transactions | [orders/database-transactions.md](orders/database-transactions.md) | 11 | Atomicity, rollback, deadlock retries, price snapshots, side effects |
| Row-level locking | [orders/row-level-locking.md](orders/row-level-locking.md) | 9 | `FOR UPDATE`, lock scope, lock waits, atomic vs locked, MySQL proof |
| Race conditions | [concurrency/race-conditions.md](concurrency/race-conditions.md) | 5 | Check-then-act, lost updates, `demo:race` MySQL proof |
| Atomic operations | [concurrency/atomic-operations.md](concurrency/atomic-operations.md) | 5 | Single-statement updates, UNSIGNED arithmetic |
| Optimistic vs pessimistic | [concurrency/optimistic-vs-pessimistic-locking.md](concurrency/optimistic-vs-pessimistic-locking.md) | 5 | Version column, 409 vs lock, contention |
| Deadlocks | [concurrency/deadlocks.md](concurrency/deadlocks.md) | 5 | Lock ordering, retries, 503 on exhaustion |
| Idempotency | [concurrency/idempotency.md](concurrency/idempotency.md) | 5 | Idempotency-Key, unique-index claim, replay |
| Service container & DI | [architecture/service-container.md](architecture/service-container.md) | 5 | Auto-wiring, bind/singleton/scoped, facades vs contracts |
| Service providers | [architecture/service-providers.md](architecture/service-providers.md) | 4 | register vs boot, deferred providers (measured), manifests |
| Repository pattern | [architecture/repository-pattern.md](architecture/repository-pattern.md) | 4 | When it pays off, caching decorator |
| Service layer | [architecture/service-layer.md](architecture/service-layer.md) | 4 | Controller vs service boundaries, testing |
| Events & listeners | [architecture/events-listeners.md](architecture/events-listeners.md) | 5 | After-commit dispatch, sync vs queued listeners |
| Middleware & lifecycle | [architecture/middleware-lifecycle.md](architecture/middleware-lifecycle.md) | 5 | Request lifecycle, global vs group, Context |
| N+1 queries | [performance/n-plus-one.md](performance/n-plus-one.md) | 4 | preventLazyLoading, query-count tests, resources |
| Eager vs lazy loading | [performance/eager-lazy-loading.md](performance/eager-lazy-loading.md) | 3 | with/load/loadMissing, lazyById streaming |
| Database indexing | [performance/database-indexing.md](performance/database-indexing.md) | 5 | Measured EXPLAIN on 200k rows, composite order, keyset |
| Query optimization | [performance/query-optimization.md](performance/query-optimization.md) | 4 | Aggregate in SQL, process for slow endpoints |
| Caching | [performance/caching.md](performance/caching.md) | 5 | Invalidation on every write path, flexible(), stampede |
| Payment gateway | [integrations/payment-gateway.md](integrations/payment-gateway.md) | 5 | Intents, no locks across HTTP, idempotent retries, cents |
| Webhooks | [integrations/webhooks.md](integrations/webhooks.md) | 6 | HMAC over raw body, replay window, dedupe, ordering |
| SMS & email | [integrations/notifications.md](integrations/notifications.md) | 4 | Custom channel, per-channel queueing, afterCommit |
| Third-party APIs | [integrations/third-party-api.md](integrations/third-party-api.md) | 5 | Timeouts, retries, stale fallback, Http::fake |
| API errors | [error-handling/api-errors.md](error-handling/api-errors.md) | 7 | Status semantics, exception rendering, debug leaks |
| Testing | [testing/api-testing.md](testing/api-testing.md) | 6 | Feature tests, fakes, test isolation |

## Response format (all endpoints)

```jsonc
// success
{ "message": "Product created successfully.", "data": { ... } }
// list
{ "data": [ ... ], "links": { ... }, "meta": { "current_page": 1, "per_page": 15, "total": 42, ... } }
// login / register
{ "message": "...", "data": { "user": { ... }, "token": "1|...", "token_type": "Bearer", "expires_at": "2026-12-28T..." } }
// any error
{ "message": "Product not found.", "errors": { "field": ["..."] } }   // "errors" only on 422
```

## How to use it

- **As a candidate:** read only the *Interviewer* line and answer out loud first. Then compare with *Strong answer*, and practise the follow-ups.
- **As an interviewer:** pick 2–3 questions per topic, mixing levels. The follow-ups separate mid from senior candidates more than the first question does.
- **Hands-on round:** give the candidate this repo and ask them to fix one of the 🔴 "real issue in this repo" questions live.

## Issues found and fixed in this repo

These were real weaknesses in this codebase. Each was found, then fixed, and the fix has a test. In the files they're marked **✅ Fixed in this repo**, with a "How this repo fixed it" note. In an interview, ask the question as if the bug were still there, then compare the candidate's fix with ours.

1. Login responded faster for unknown emails, which leaked whether an email exists through timing ([login-logout.md Q6](auth/login-logout.md#q6-the-login-endpoint-leaks-which-emails-exist--without-saying-so)).
2. Forgot-password leaked whether an email exists, through timing and the 60 s resend response ([forgot-reset-password.md Q5](auth/forgot-reset-password.md#q5-the-forgot-password-message-is-identical--is-enumeration-really-solved)).
3. All guest auth routes shared one rate-limit bucket ([login-logout.md Q7](auth/login-logout.md#q7-design-brute-force-protection-for-login)).
4. Sanctum tokens never expired ([login-logout.md Q5](auth/login-logout.md#q5-a-laptop-is-stolen--whats-the-blast-radius)).
5. Any logged-in user could edit or delete any product ([product-crud.md Q2](products/product-crud.md#q2-a-customer-just-deleted-your-whole-catalogue)).
6. `/api/products/1abc` returned product 1 on MySQL ([product-crud.md Q8](products/product-crud.md#q8-apiproducts1abc-returns-product-1--explain)).
7. Response shapes differed between endpoints ([api-errors.md Q6](error-handling/api-errors.md#q6-the-frontend-team-says-your-api-is-inconsistent)).
9. Cached products showed stale stock after orders, because query-builder writes skip observers ([caching.md Q1](performance/caching.md#q1-we-cached-products-a-customer-sees-5-in-stock-orders-3-and-the-page-still-says-5-what-did-you-miss)).
10. Cached models came back as `__PHP_Incomplete_Class` from the database cache store; tests missed it because the array store didn't serialize ([caching.md Q6](performance/caching.md#q6-tests-were-green-production-threw-__php_incomplete_class-from-the-cache-why)).
11. `Http::retry()` turned an unknown currency (404) into a 503 outage response ([third-party-api.md Q3](integrations/third-party-api.md#q3-a-bug-found-while-building-this-unknown-currencies-returned-503-why)).
8. A deadlock that survived all retries returned a 500 instead of a retry-able 503 ([deadlocks.md Q4](concurrency/deadlocks.md#q4-all-3-attempts-deadlocked-what-should-the-client-see)).
