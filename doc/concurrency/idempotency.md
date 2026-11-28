# Idempotency & Duplicate Request Prevention — Interview Questions

**Feature:** `POST /api/orders` accepts an `Idempotency-Key` header.

| Situation | Response |
|---|---|
| First request with this key | Runs normally, and the response is stored |
| Same key + same body | **The stored response is replayed** (header `Idempotent-Replayed: true`). No second order and no second stock decrement. |
| Same key + different body | **422** |
| Same key while the first request is still running | **409 + Retry-After** |
| The first request failed with a 5xx | The key is released, so the client can retry for real |

**Code under discussion:**
- [EnsureIdempotency middleware](../../app/Http/Middleware/EnsureIdempotency.php)
- [IdempotencyKey model](../../app/Models/IdempotencyKey.php) (pruned after 24h)
- [migration](../../database/migrations/2026_11_28_090100_create_idempotency_keys_table.php)

**Tests:** [IdempotencyTest](../../tests/Feature/IdempotencyTest.php) (10 tests)

```bash
KEY=$(uuidgen)
for i in 1 2; do
  curl -i -X POST $BASE/api/orders -H "Accept: application/json" -H "Content-Type: application/json" \
    -H "Authorization: Bearer $TOKEN" -H "Idempotency-Key: $KEY" \
    -d '{"items":[{"product_id":1,"quantity":1}]}'
done
# 1st: 201 Created
# 2nd: 201 Created + "Idempotent-Replayed: true" (same order id, stock decremented once)
```

---

### Q1. The mobile app times out on "Place order", and the user taps again. What happens without idempotency, and why can't you just "detect duplicates"?
**Level:** 🟡 Mid

**Strong answer:**
- A timeout doesn't tell the client whether the server **succeeded**. The first request may have committed. The retry places a **second order** and charges twice.
- "Same user, same items in the last 5 seconds" is a guess. It blocks legitimate repeat orders and misses retries after 6 seconds.
- An idempotency key comes from the **client's intent**: one checkout attempt = one UUID, reused for every retry of that attempt. The server can then tell "retry" from "new order" exactly.

---

### Q2. Walk me through the middleware. Why INSERT first instead of checking whether the key exists?
**Level:** 🔴 Senior

**Strong answer:**
- With SELECT-then-INSERT, two simultaneous retries both see "no row" and both run the order. That's a race condition (see [race-conditions.md](race-conditions.md)).
- The middleware INSERTs `(user_id, key)` first. The **unique index** guarantees exactly one INSERT wins. The loser gets `UniqueConstraintViolationException` and reads the existing row:
  - its fingerprint differs → **422**: the key was reused for a different request
  - its response is still NULL → **409**: the first request is in flight
  - otherwise → **replay** the stored status and body
- After the controller runs: if the status is ≥ 500, the key is deleted so a retry can actually run. Otherwise the response is stored.

**Follow-up:** *"Why store 4xx responses too?"* The same key must always mean the same answer. If an order got a 409 for no stock and a retry later succeeds because stock arrived, that's a surprise for the client. A new attempt should use a new key. Stripe works this way.

---

### Q3. Why is the key scoped by `user_id`, and why the fingerprint?
**Level:** 🔴 Senior

**Strong answer:**
- **Scope:** otherwise user B sending a key user A already used would get **user A's order replayed**. That's a data leak. Scoping by user also means a guessed key reveals nothing.
- **Fingerprint** (sha256 of method + path + body): it catches client bugs that reuse a key for a different cart. Without it, the second cart would silently get the first cart's response.

---

### Q4. The PHP worker crashes after claiming the key but before storing the response. Now what?
**Level:** 🔴 Senior

**Strong answer:**
- The row stays at `response_status = NULL` and every retry gets a 409. The key would be stuck forever.
- The middleware treats a NULL claim older than **60 s** as abandoned. One retry takes it over by running `DELETE ... WHERE id = ? AND response_status IS NULL` and claiming again. Only one concurrent retry can win that DELETE.
- Honest limitation: if the crash happened **after** the order committed but before the response was stored, the takeover runs the order again. A complete fix stores the idempotency record **inside the same DB transaction** as the order, so they commit or roll back together. That's a bigger refactor, because the middleware can't see the service's transaction.

**Follow-up:** *"Where does the 60 s come from?"* It must be longer than the worst-case request time. Otherwise a slow but alive request gets taken over and runs twice.

---

### Q5. Which HTTP methods need this?
**Level:** 🟢 Junior → 🟡 Mid

**Strong answer:**
- `GET`, `PUT` and `DELETE` are **idempotent by definition**: repeating them leaves the same state. `PUT /products/1/stock {stock: 40}` twice still means stock 40.
- `POST` (create) and relative changes like `stock/adjust {delta: -3}` are **not**: twice means −6.
- So the header goes on order placement and payments. Other options:
  - natural keys: unique `(provider, event_id)` for webhooks, see [webhooks.md](../integrations/webhooks.md)
  - DB constraints
