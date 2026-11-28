# Row-Level Locking (`lockForUpdate`) — Interview Questions

**Feature:** `POST /api/orders/{id}/cancel` cancels an order and puts its stock back **exactly once**, even when two cancel requests arrive at the same moment.

**Code under discussion:** [OrderService::cancel()](../../app/Services/OrderService.php), [OrderNotCancellableException](../../app/Exceptions/OrderNotCancellableException.php), [OrderController::cancel()](../../app/Http/Controllers/Api/OrderController.php)
**Tests:** [OrderCancellationTest](../../tests/Feature/OrderCancellationTest.php)

```php
return DB::transaction(function () use ($user, $orderId) {
    $order = $user->orders()->lockForUpdate()->findOrFail($orderId); // SELECT ... FOR UPDATE

    if ($order->status !== Order::STATUS_PLACED) {
        throw new OrderNotCancellableException($order);               // 409
    }

    foreach ($items as $item) {
        Product::whereKey($item->product_id)->increment('stock', $item->quantity);
    }

    $order->update(['status' => Order::STATUS_CANCELLED, 'cancelled_at' => now()]);
}, attempts: 3);
```

## Measured on MySQL 8 (InnoDB, REPEATABLE READ)

We ran two cancels of the same order in parallel processes. There's a 1 s pause between reading the status and writing, to make the race window visible. The stock started at 7 after an order for 3 units, so the correct result after cancelling is **10**.

| Version | What happened | Final stock |
|---|---|---|
| No lock (plain `SELECT`) | Both read `placed` at once, both put stock back | **13** ❌ (+3 phantom units) |
| `lockForUpdate()` | Process B **blocked 1.06 s** on the row until A committed, then read `cancelled` and stopped | **10** ✅ |
| Real `OrderService::cancel()` | One `200 cancelled`, one `409 already cancelled` | **10** ✅ |

---

### Q1. What does `lockForUpdate()` actually do?
**Level:** 🟢 Junior → 🟡 Mid

**Strong answer:**
- It adds `FOR UPDATE` to the SELECT. In InnoDB, that takes an **exclusive row lock** (X lock) on every row the query reads, and holds it **until the transaction commits or rolls back**.
- While it's held, other transactions that try to `SELECT ... FOR UPDATE`, `UPDATE` or `DELETE` that row **wait**. Plain `SELECT`s **don't wait**: they read a consistent snapshot (MVCC).
- That's exactly why the no-lock version fails: both plain reads see `placed`, because nothing makes either of them wait.

**Follow-up:** "What's `sharedLock()`?" → `LOCK IN SHARE MODE` / `FOR SHARE`: many readers can hold it at once, but nobody can write while it's held. Use it when you need the row to *stay the same* while you read it, but won't change it yourself. Example: checking that a parent row exists before inserting a child.

**Red flags:** "It locks the table." (InnoDB locks rows, or index ranges. MyISAM locks tables.)

---

### Q2. Why does `lockForUpdate()` have to be inside a transaction?
**Level:** 🟡 Mid

**Strong answer:**
- With autocommit on, every statement is its own transaction. The lock is taken and **released as soon as the SELECT finishes**, before your PHP code even looks at the result. It protects nothing.
- Inside `DB::transaction()`, the lock lasts until COMMIT, so it covers the whole read → decide → write sequence.

**Red flags:** Using `lockForUpdate()` outside a transaction and thinking you're protected. (It runs without error, which is why this is a common bug.)

---

### Q3. Order placement used a conditional `UPDATE`, but cancel uses `lockForUpdate`. Why the difference?
**Level:** 🔴 Senior

**Strong answer:**
- **Placement** has to do "decrement if there's enough". That fits in **one statement**: `UPDATE ... SET stock = stock - 2 WHERE id = ? AND stock >= 2`. The database checks and writes in a single step. No lock is held across PHP code, and it's as fast as it gets.
- **Cancel** has to "read the status, and *if* it's placed, write to N product rows plus the order row". The decision affects **several different rows**, so it can't be one conditional UPDATE on a single row. You need to **hold** the decision steady while doing the other writes, and that's what the lock is for.
- Rule of thumb: **use an atomic statement when the check and the write are on the same row. Use `lockForUpdate` when what you read decides what you write elsewhere.**

**Follow-up:** "Could cancel avoid the lock?" → Yes, with a status transition used as a guard: `UPDATE orders SET status='cancelled' WHERE id=? AND status='placed'`. If it affects 1 row, you won the race and can restock; if 0, someone else did. That's also correct, and is effectively **optimistic** concurrency (the *Optimistic vs Pessimistic Locking* feature). The lock version is easier to read and to extend, e.g. if you add "can't cancel after it shipped" checks.

---

### Q4. Why don't the product rows need `lockForUpdate` during cancel?
**Level:** 🔴 Senior

**Strong answer:**
- We never **read and then decide** on product stock during cancel. We only add to it: `increment()` is `UPDATE ... SET stock = stock + 3`, which is atomic on its own (InnoDB locks the row for the length of the UPDATE).
- The order's **items** can't change underneath us either: nothing changes order items, and the order row is locked.
- Locking more than you need adds waiting and raises the risk of deadlocks. **Lock the row your decision depends on, and nothing else.**

---

### Q5. Could cancel and place deadlock each other?
**Level:** 🔴 Senior

**Strong answer — check the order in which locks are taken:**
- **place():** locks product rows (via the UPDATEs, sorted by `id`), then *inserts* a new order. It never waits on an existing order's lock.
- **cancel():** locks the order row, then product rows (sorted by `product_id`).
- A deadlock needs a **cycle**: A holds X and waits for Y, while B holds Y and waits for X. place never waits for an order lock, so there's no cycle between place and cancel. Two cancels on the **same** order queue up on the order row. Two cancels on **different** orders lock products in the same sorted order, so there's no cycle there either.
- `attempts: 3` is the safety net in case it happens anyway (e.g. gap locks we didn't think of). Deadlock Prevention, the next-but-one feature, covers this properly.

---

### Q6. The second request waited 1.06 s. What if the first one takes a minute?
**Level:** 🔴 Senior

**Strong answer:**
- The waiting request blocks until `innodb_lock_wait_timeout` (**50 s by default**), then fails with error **1205 "Lock wait timeout exceeded"**. Laravel does **not** retry that one (it isn't counted as a concurrency error), so the client gets a 500.
- So: **keep locked transactions short.** No HTTP calls, emails or file uploads while holding a lock: do those after the commit. The lock time here is a few milliseconds of SQL.
- For "fail fast" behaviour on MySQL 8: `SELECT ... FOR UPDATE NOWAIT` (error at once if the row is locked) or `SKIP LOCKED` (skip locked rows, great for job-queue-style "grab the next free row"). In Laravel: `->lock('for update nowait')`.
- Watch for it in production: `SHOW ENGINE INNODB STATUS`, `performance_schema.data_lock_waits`, and slow-query logs.

---

### Q7. Why is cancelling twice a 409, and not a 200 "already cancelled"?
**Level:** 🟡 Mid

**Strong answer:**
- Both are defensible. The state the client wants (cancelled) is already true, so a 200 would make cancel **idempotent** from the client's point of view.
- We return **409** because "cancel" here is an **action with side effects** (restocking, and later a refund). Telling the client "this didn't do anything just now" avoids double-processing in client logic, such as showing two "refund issued" messages.
- What's *not* acceptable: doing the side effects twice. Whichever status code you pick, the lock makes sure the side effects happen exactly once.
- Proper idempotency (the same request sent twice gets the same response) is its own feature: *Idempotency & Duplicate Request Prevention*.

---

### Q8. Our tests run on SQLite. Do they test the lock?
**Level:** 🔴 Senior

**Strong answer:**
- **No.** Laravel's SQLite grammar compiles `lockForUpdate()` to **nothing**, because SQLite locks the whole database for writes and has no row locks. The test `test_cancelling_twice_restores_stock_only_once` proves the **status check** works when requests run one after another, but not what happens with real parallel requests.
- Proving the lock needs **real concurrency on the real engine**: two processes or connections, MySQL, and a forced overlap. That's the experiment in the table at the top. In CI, you'd run it against a MySQL service container, using `pcntl_fork`, parallel `curl`s, or a dedicated concurrency test.
- Interview takeaway: a passing test suite can't show that concurrency control works unless the test actually runs things concurrently.

---

### Q9. Bob tries to cancel Alice's order. What happens, and are any rows locked?
**Level:** 🟡 Mid

**Strong answer:**
- `$user->orders()->lockForUpdate()->findOrFail($id)` adds `WHERE user_id = bob` to the query. No row matches, so the result is **404 "Order not found."**, and Alice's order stays `placed`.
- Locking detail: InnoDB locks the index records it **scans**, not just the rows it returns. With the `(user_id, created_at)` index plus the primary key, the scan for a non-matching user is tiny. Without a good index, `FOR UPDATE` with a WHERE clause can lock **far more rows than it returns**, including gap locks. That's a classic production surprise: *always make sure locking reads use an index.*

---

## curl

```bash
BASE=http://localhost:8000
TOKEN=$(curl -s -X POST $BASE/api/auth/login -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"12345678"}' | jq -r '.data.token')

# Place an order, then cancel it
ORDER=$(curl -s -X POST $BASE/api/orders \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"items":[{"product_id":1,"quantity":1}]}' | jq -r '.data.id')

curl -X POST $BASE/api/orders/$ORDER/cancel \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"

# Cancel again → 409, stock not restored twice
curl -X POST $BASE/api/orders/$ORDER/cancel \
  -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"

# Fire two cancels at the same time (on a fresh order) and check the product's stock
ORDER=$(curl -s -X POST $BASE/api/orders -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer $TOKEN" -d '{"items":[{"product_id":1,"quantity":1}]}' | jq -r '.data.id')
curl -s -X POST $BASE/api/orders/$ORDER/cancel -H "Accept: application/json" -H "Authorization: Bearer $TOKEN" &
curl -s -X POST $BASE/api/orders/$ORDER/cancel -H "Accept: application/json" -H "Authorization: Bearer $TOKEN" &
wait; echo
curl -s $BASE/api/products/1 -H "Accept: application/json" | jq '.data.stock'
```

> `php artisan serve` handles **one request at a time**, so the two parallel curls simply run one after the other there. To see real blocking, use `PHP_CLI_SERVER_WORKERS=4 php artisan serve`, or Nginx/PHP-FPM.
