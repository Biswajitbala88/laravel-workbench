# Atomic Database Operations — Interview Questions

**Feature:** `POST /api/products/{id}/stock/adjust` with `{"delta": 10}` or `{"delta": -3}`. Stock changes by a relative amount, in one SQL statement.

**Code under discussion:** [ProductStockController::adjust()](../../app/Http/Controllers/Api/ProductStockController.php), [OrderService::place()](../../app/Services/OrderService.php)

```php
// delta > 0
Product::whereKey($id)->increment('stock', $delta, ['version' => DB::raw('version + 1')]);
// delta < 0: guarded decrement, 0 affected rows = not enough stock → 409
Product::whereKey($id)->where('stock', '>=', -$delta)->decrement('stock', -$delta, [...]);
```

```bash
curl -X POST $BASE/api/products/1/stock/adjust -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer $TOKEN" -d '{"delta": 10}'
curl -X POST $BASE/api/products/1/stock/adjust -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer $TOKEN" -d '{"delta": -999}'   # → 409 Cannot remove 999 units: only N in stock.
```

---

### Q1. What makes `UPDATE products SET stock = stock - 3 WHERE id = 1 AND stock >= 3` safe under concurrency, without any explicit lock?
**Level:** 🟡 Mid

**Strong answer:**
- A single UPDATE is atomic. InnoDB takes an X lock on the row, **re-reads the latest committed value** (a "current read", not the snapshot), evaluates the `WHERE`, writes, and keeps the lock until commit.
- A second concurrent UPDATE on the same row waits. Then it re-evaluates `stock >= 3` against the **new** value. If that is false, it affects 0 rows.
- The check and the write can't be separated, so there is no window. `demo:race atomic` proves it: 10 buyers, 3 sold.

**Red flags:** Doing `$p->stock -= 3; $p->save();`. That is read-modify-write in PHP, and it's a lost update.

---

### Q2. Why does the code branch on the sign of `delta` instead of always running `SET stock = stock + ?`?
**Level:** 🔴 Senior: real issue in this repo

**Strong answer:**
- `stock` is `UNSIGNED`. On MySQL, `stock + (-5)` when stock is 3 does not clamp to 0. It throws **error 1690, "BIGINT UNSIGNED value is out of range"**, so the user would get a 500.
- A guard `WHERE stock + ? >= 0` doesn't help, because the guard expression overflows too.
- The fix is to express removal as `stock - 5` with `WHERE stock >= 5`. Both sides then stay non-negative.
- Takeaway: an unsigned column is a nice extra invariant, but it changes the arithmetic you are allowed to write.

---

### Q3. The adjust endpoint returns the new stock. How do you get it? Isn't the follow-up SELECT a race?
**Level:** 🔴 Senior

**Strong answer:**
- `$product->refresh()` runs after the UPDATE, so another request could change stock in between. The returned number is **"a recent value"**, not necessarily the exact result of *this* write.
- For a UI that is fine. If you need the exact value (an audit log or ledger):
  - PostgreSQL: `UPDATE ... RETURNING stock`.
  - MySQL: do UPDATE + SELECT in one transaction with `lockForUpdate`, or store a ledger row with the delta and compute the balance from it.
- The real point: **the correctness decision was made inside the UPDATE**, and the response is only informational.

---

### Q4. When is an atomic statement NOT enough?
**Level:** 🔴 Senior

**Strong answer:**
- When the decision needs data from **more than one row or table**. "Cancel only if the order is still `placed`, then restock 3 products" is one example; that is why `cancel()` uses `lockForUpdate`.
- When the business rule can't be written as SQL, such as calling a fraud API before deciding.
- When several statements must succeed together. Each one is atomic, but the group needs `DB::transaction()`. `place()` uses both: atomic decrements inside a transaction.

**Follow-up:** *"`increment()` skips Eloquent events. Does that matter?"* Yes. No `updating` hooks run, observers don't fire, and `updated_at` only changes because Laravel adds it. That's why `version` is bumped explicitly in the `$extra` array.

---

### Q5. Other atomic primitives you'd use in Laravel?
**Level:** 🟡 Mid

**Strong answer:**
- `increment`/`decrement`, and `incrementEach(['views' => 1, 'likes' => 1])`.
- `upsert()`: `INSERT ... ON DUPLICATE KEY UPDATE`, atomic create-or-update.
- `insertOrIgnore()`, and the **unique index** itself as an atomic "only once".
- `Cache::increment()` / Redis `INCR` for counters and rate limits. That is what `RateLimiter` uses.
- `Cache::add()`: set only if the key is missing. It is the building block of `Cache::lock`.
