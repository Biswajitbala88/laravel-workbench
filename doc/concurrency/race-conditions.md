# Race Conditions — Interview Questions

**Feature:** `php artisan demo:race {naive|atomic|pessimistic|optimistic}` starts N **real, separate PHP processes**. Each one tries to buy 1 unit of a product that has fewer units than there are buyers.

**Code under discussion:** [RaceDemo](../../app/Console/Commands/RaceDemo.php), [OrderService::place()](../../app/Services/OrderService.php)

## Measured on MySQL 8: 10 buyers, 3 units in stock

| Mode | Successful buys | Final stock | Oversold |
|---|---|---|---|
| `naive` (read → sleep 100 ms → write) | **10** | **2** | **7** ❌ |
| `atomic` (`UPDATE ... WHERE stock >= 1`) | 3 | 0 | 0 ✅ |
| `pessimistic` (`SELECT ... FOR UPDATE`) | 3 | 0 | 0 ✅ |
| `optimistic` (`WHERE version = ?` + retry) | 3 | 0 | 0 ✅ |

In naive mode, all 10 processes read `stock = 3` and wrote `stock = 2`, so 10 sales left a stock of 2. That is a **lost update**: the database never reported an error, and the data is still wrong.

```bash
php artisan demo:race naive --buyers=10 --stock=3
php artisan demo:race atomic
```

---

### Q1. Define a race condition, using this codebase.
**Level:** 🟢 Junior

**Strong answer:**
- A race condition is when the result depends on the **timing** of concurrent operations. Classic shape: **check-then-act**, with the check and the act in separate steps.
- Naive buy: `$stock = SELECT stock` → `if ($stock >= 1)` → `UPDATE stock = $stock - 1`. Between the read and the write, other buyers read the same `$stock`.
- Each statement is correct on its own. The bug is the gap between them, and every PHP-FPM worker is a separate process running the same code at the same time.

**Red flags:** "PHP is single-threaded, so there are no race conditions." Each request runs in a separate process, and they all share one database.

---

### Q2. Your tests are green. QA can't reproduce it. Production oversold 40 units on Black Friday. Why didn't you catch it?
**Level:** 🟡 Mid

**Strong answer:**
- Feature tests send requests **one after another**, in one process, against an in-memory SQLite database. There is no concurrency, so the race window never opens.
- SQLite locks the **whole database** for writes and `:memory:` isn't shared between processes. Even a parallel test against it would serialize.
- To reproduce it you need: a real server DB, **multiple processes** (like `demo:race`, or `ab`/`k6` against a multi-worker server), and a widened window (`usleep`) so it happens every time instead of 1 run in 1,000.
- Traffic matters: 10 requests/second rarely collide; 2,000 requests/second on one hot SKU always do.

**Follow-up:** *"How would you test it in CI?"* Run a MySQL service container and a test that spawns processes (`Symfony\Process`, like `demo:race`), then assert on the final invariant (`sold + stock == initial`), not on the timing.

---

### Q3. Name the four ways to fix the oversell and when you'd pick each.
**Level:** 🔴 Senior

**Strong answer:**

| Fix | How | Pick it when |
|---|---|---|
| **Atomic statement** | `UPDATE ... SET stock = stock - 1 WHERE id = ? AND stock >= 1` and check affected rows | The decision fits in one `WHERE`. Fastest, with no lock held across statements. This is what `OrderService::place()` uses. |
| **Pessimistic lock** | `lockForUpdate()` inside a transaction | The decision needs several reads or rows. Example: cancel reads the order status, then restocks N products. |
| **Optimistic lock** | `WHERE version = ?`, then retry or 409 | Conflicts are rare, or a human holds the data for a long time (edit forms). See `PUT /products/{id}/stock`. |
| **Unique constraint** | Let the DB reject the second INSERT | "Only once" rules: one review per user, idempotency keys, webhook event ids. |

There is also a fifth one, a distributed lock (`Cache::lock`), for work that spans systems with no single row to lock, such as "generate this report once". It is slower, and you have to think about lock expiry.

**Red flags:** "Wrap it in `DB::transaction()`." A transaction gives atomicity, not isolation from this race. Under REPEATABLE READ, two transactions still both read `3` with a plain SELECT.

---

### Q4. Is `DB::transaction()` alone enough to stop the naive oversell? Prove it.
**Level:** 🔴 Senior

**Strong answer:**
- No. In InnoDB a plain `SELECT` inside a transaction is a **consistent non-locking read** (a snapshot). Both transactions read `stock = 3`, both write `2`, and the second UPDATE simply waits for the first to commit, then overwrites it.
- Proof: wrap the `naive` branch of `demo:race` in `DB::transaction` and run it. It still oversells.
- What fixes it is making the read a **locking read** (`FOR UPDATE`) or removing the read entirely (an atomic `UPDATE`).

**Follow-up:** *"Would SERIALIZABLE isolation fix it?"* Yes. InnoDB turns plain SELECTs into `LOCK IN SHARE MODE`, both transactions take S locks, and both then want X locks, which is a deadlock. One gets rolled back. So it's correct, but you pay with deadlocks and retries for every reader.

---

### Q5. Where else in a typical Laravel app do races hide?
**Level:** 🔴 Senior

**Strong answer:**
- **`firstOrCreate` / `updateOrCreate`**: SELECT then INSERT, so two requests create two rows. Fix it with a unique index plus `createOrFirst` (INSERT first, catch the unique violation).
- **Counters**: `$post->views++; $post->save();` loses increments. Use `increment('views')`.
- **Cache stampede**: 500 requests miss the cache at once and all rebuild it. Use `Cache::lock` or `flexible()` / stale-while-revalidate.
- **Double submit / client retry**: the same "place order" request arrives twice. Use an Idempotency-Key (see [idempotency.md](idempotency.md)).
- **Queue jobs**: two workers process the same logical task. Use `ShouldBeUnique` or `WithoutOverlapping` middleware.
- **Scheduled tasks on several servers**: use `onOneServer()`.
- **Validation `unique:` rule**: it is check-then-act. Two requests can pass validation and then both INSERT. The DB unique index is the real guarantee; the rule only makes the error message nice.
