# Deadlock Prevention & Handling — Interview Questions

**Feature:** order placement and cancellation are deadlock-safe in two ways:
- **Prevention:** rows are always locked in the same order (by product id).
- **Handling:** a deadlock is retried by `DB::transaction(attempts: 3)`. If all attempts deadlock, the client gets **503 + `Retry-After: 1`**, not a 500.

**Code under discussion:**
- [OrderService](../../app/Services/OrderService.php)
- [ConcurrencyErrors](../../app/Support/ConcurrencyErrors.php)
- [bootstrap/app.php](../../bootstrap/app.php) (503 renderer)

**Tests:** [DeadlockHandlingTest](../../tests/Feature/DeadlockHandlingTest.php). It simulates a MySQL 1213 deadlock and proves one retry succeeds with stock decremented only once, and that three deadlocks produce a 503 with nothing written.

---

### Q1. What is a deadlock, with this schema?
**Level:** 🟡 Mid

**Strong answer:**
- Transaction A locks product 1 and wants product 2. Transaction B locks product 2 and wants product 1. Each waits for the other forever.
- InnoDB detects the cycle immediately. It **rolls back one transaction** (the victim) with `1213 Deadlock found` (SQLSTATE 40001), and the other proceeds.
- With orders, this happens when cart A = [1, 2] and cart B = [2, 1] are processed in cart order.

**Red flags:** Confusing a deadlock with a lock wait timeout (1205), which is just waiting too long on a lock with no cycle.

---

### Q2. How does `OrderService` prevent deadlocks?
**Level:** 🔴 Senior

**Strong answer:**
- **Consistent lock ordering.**
  - `place()` loads products `orderBy('id')` and decrements in that order.
  - `cancel()` restocks items `orderBy('product_id')`.
  - Every transaction acquires product locks in ascending id order. Ascending order can't form a cycle.
- **Short transactions.** There are no HTTP calls or emails inside the closure, so locks are held for milliseconds.
- **Lock less.** Atomic UPDATEs lock only the rows they touch. An index on the `WHERE` column matters too: without one, InnoDB locks every row it scans.

**Follow-up:** *"Can deadlocks still happen?"* Yes. Gap locks, foreign-key checks (inserting `order_items` takes S locks on `orders`), or another code path that locks in a different order. Prevention lowers the rate; you still need handling.

---

### Q3. What exactly does `attempts: 3` do, and what does it NOT do?
**Level:** 🔴 Senior

**Strong answer:**
- On an exception, Laravel rolls back. If the error is a **concurrency error** (deadlock, serialization failure, SQLite "database is locked"), it re-runs the **whole closure**, up to 3 times in total.
- It does NOT retry:
  - lock wait timeouts (1205)
  - lost connections
  - any other exception
- It never retries a **nested** transaction. There it throws `DeadlockException` so the outermost transaction can decide, because a deadlock rolls back the entire outer transaction, not just the savepoint.
- That is also why `DeadlockHandlingTest` uses `DatabaseMigrations`: `RefreshDatabase` would make the app's transaction nested, and it would never retry.
- Because the closure re-runs, it must be **free of side effects outside the DB**. A charge or email sent inside it would be repeated.

---

### Q4. All 3 attempts deadlocked. What should the client see?
**Level:** 🔴 Senior: real issue in this repo (✅ Fixed in this repo)

**Strong answer:**
- Before the fix, the user got a **500 Internal Server Error**. Clients and monitoring treat that as a bug, and clients usually don't retry it.
- It is a **temporary, retry-able condition**, so: **503 Service Unavailable + `Retry-After: 1`**. Nothing was written, because the transaction rolled back, so a retry is safe.
- The repo renders that only for concurrency errors. It still **reports** (logs) them, because a rising deadlock rate is a signal you want to alert on.
- Combined with an `Idempotency-Key`, the client can retry blindly with zero risk.

---

### Q5. Production logs show 50 deadlocks per hour. How do you investigate?
**Level:** 🔴 Senior

**Strong answer:**
- Run `SHOW ENGINE INNODB STATUS` and look at the **LATEST DETECTED DEADLOCK** section. It shows both transactions, the locks they held and wanted, the index, and the SQL.
- Set `innodb_print_all_deadlocks = ON` to log every deadlock, not only the last one.
- Common causes:
  - inconsistent lock order across code paths
  - missing index → locks on scanned rows
  - long transactions doing HTTP calls
  - gap locks from range queries under REPEATABLE READ
- Fixes: same ordering, add the index, shrink the transaction, or use READ COMMITTED for that workload (fewer gap locks).
