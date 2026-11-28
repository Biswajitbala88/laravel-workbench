# Database Transactions (Order Placement) — Interview Questions

**Feature:** `POST /api/orders` places an order. It reduces stock for every line, creates the order, and creates its items **as one unit of work**.

**Code under discussion:** [OrderService::place()](../../app/Services/OrderService.php), [OrderController](../../app/Http/Controllers/Api/OrderController.php), [InsufficientStockException](../../app/Exceptions/InsufficientStockException.php), [orders](../../database/migrations/2026_11_28_071313_create_orders_table.php) / [order_items](../../database/migrations/2026_11_28_071315_create_order_items_table.php) migrations
**Tests:** [OrderApiTest](../../tests/Feature/OrderApiTest.php)

```php
return DB::transaction(function () use ($user, $lines) {
    foreach ($products as $product) {
        $updated = Product::whereKey($product->id)
            ->where('stock', '>=', $quantity)
            ->decrement('stock', $quantity);          // atomic check + write
        if ($updated === 0) {
            throw new InsufficientStockException(...); // → ROLLBACK everything
        }
        ...
    }
    $order = $user->orders()->create([...]);
    $order->items()->createMany($orderItems);
    return $order->load('items');
}, attempts: 3);
```

---

### Q1. Why does placing an order need a transaction at all?
**Level:** 🟢 Junior

**Interviewer:** "An order has three items. We reduce stock for each, then insert the order and its items. What goes wrong without a transaction?"

**Strong answer:**
- Those are **several separate writes**. If anything fails halfway (item 3 out of stock, a DB error, the PHP process killed, a deploy restart), the earlier writes stay. Stock for items 1 and 2 is gone, but no order exists: the inventory is **corrupted without any visible error**.
- A transaction makes them **atomic**: either all of them are saved (COMMIT), or none are (ROLLBACK).
- This is the **A in ACID**. The others: Consistency (constraints hold), Isolation (concurrent transactions don't see each other's half-done work), Durability (once committed, the data survives a crash).

**Proven by:** `test_out_of_stock_rolls_back_the_whole_order`. Item 1 is reduced first, item 2 fails, and afterwards item 1's stock is back to 5, with 0 orders and 0 order items.

**Red flags:** "We'd just add the stock back in a `catch` block." That's manual compensation: it misses crashes, and it's itself a separate write that can fail.

---

### Q2. How does `DB::transaction()` decide to commit or roll back?
**Level:** 🟢 Junior → 🟡 Mid

**Strong answer:**
- It runs `BEGIN`, runs the closure, then:
  - the closure **returns** → `COMMIT`, and the return value is passed back to the caller;
  - the closure **throws** → `ROLLBACK`, and the exception is **re-thrown**.
- So in this code, throwing `InsufficientStockException` *is* the rollback mechanism. There's no manual `rollBack()` call. The exception then bubbles up to Laravel, and its `render()` method turns it into a **409** JSON response.
- Manual version: `DB::beginTransaction()` / `DB::commit()` / `DB::rollBack()` in a try/catch. It's easy to forget the rollback on one code path, and that leaves the connection inside an open transaction.

**Follow-up:** "What if I catch the exception *inside* the closure and return normally?" → Then it **commits**, including whatever partial writes happened. Only an exception that escapes the closure causes a rollback.

**Proven by:** `test_failure_after_writes_rolls_back_stock_and_order`. It throws from an `Order::created` model event, *after* stock was reduced and the order row was inserted, and both are undone.

---

### Q3. What does `attempts: 3` do? Is it a general retry?
**Level:** 🟡 Mid → 🔴 Senior

**Strong answer:**
- **No.** Laravel retries the closure **only for concurrency errors** (`ConcurrencyErrorDetector`): MySQL "Deadlock found when trying to get lock", SQLSTATE `40001` serialization failures, Postgres "deadlock detected", and SQLite "database is locked". Everything else is thrown at once with no retry: our out-of-stock exception, a validation bug, even MySQL's **"Lock wait timeout exceeded"** (error 1205).
- **It never retries a nested transaction.** If `place()` were called inside another `DB::transaction()`, a deadlock throws `DeadlockException` straight away, because MySQL has already rolled back the *whole* outer transaction, and re-running only the inner closure would be wrong. Retries only work at the **outermost** transaction. (This also means our tests never exercise a retry: `RefreshDatabase` wraps every test in an outer transaction.)
- Deadlocks happen when two transactions each hold a lock the other needs. MySQL InnoDB detects this, **kills one transaction** (error 1213), and the other continues. Retrying the killed one usually succeeds.
- Because the closure can run **more than once**, it must have **no side effects outside the database**: no charging a card, sending an email, or calling an HTTP API inside it. Those can't be rolled back, and a retry would do them twice.

**Follow-up:** "How does this code make deadlocks less likely in the first place?" → Products are loaded with `orderBy('id')` and updated in that order. Two orders for products {1, 2} and {2, 1} lock rows in the **same order**, so neither ends up waiting on the other in a cycle. (This is covered in depth in the upcoming *Deadlock Prevention* feature.)

**Red flags:** "attempts retries anything that fails." Sending an email inside the transaction.

---

### Q4. Why is the stock decrement a conditional `UPDATE` instead of check-then-save?
**Level:** 🔴 Senior

**Interviewer:** "A junior wrote this inside the transaction. The transaction protects us, right?"

```php
$product = Product::find($id);
if ($product->stock < $qty) throw ...;
$product->stock -= $qty;
$product->save();
```

**Strong answer:**
- **No. A transaction gives atomicity, not protection against concurrent writes.** Under MySQL's default isolation level (REPEATABLE READ), a plain `SELECT` doesn't lock the row. Two requests can both read `stock = 1`, both pass the check, and both save `0`. Two units are sold, but stock only drops by one (a **lost update**, i.e. overselling).
- This code does the check and the write in **one statement**:
  `UPDATE products SET stock = stock - 2 WHERE id = 7 AND stock >= 2`
  The database locks the row while it evaluates the `WHERE`, so the second request sees the **already-reduced** value, matches 0 rows, and gets a 409. `decrement()` returns the number of affected rows.
- The other correct option is `lockForUpdate()` (`SELECT ... FOR UPDATE`). That's the next feature: *Row-Level Locking*.
- There's also a database-level safety net: `stock` is `UNSIGNED`, so a bug that tries to go below zero fails in MySQL strict mode instead of silently storing a negative number.

**Proven by:** `test_stock_can_reach_exactly_zero_but_never_below`.

**Red flags:** "Wrapping it in a transaction prevents race conditions."

---

### Q5. Why copy the name and price into `order_items` instead of joining to `products`?
**Level:** 🟡 Mid

**Strong answer:**
- An order is a **historical record**. If an admin changes the price from 10.00 to 99.00 next week, last week's invoice must still say 10.00.
- `product_id` is `nullOnDelete()`: deleting a product keeps the order lines and only clears the link. Without that, the delete would either fail on the foreign key or (with cascade) **wipe order history**.
- This is deliberate denormalisation: we duplicate data on purpose, because the copy has a different meaning (the price *then*, not the price *now*).

**Proven by:** `test_order_keeps_price_snapshot_when_product_changes_or_is_deleted`.

---

### Q6. Why calculate money in integer cents?
**Level:** 🟡 Mid

**Strong answer:**
- Floats can't represent most decimal fractions exactly: `0.1 + 0.2 = 0.30000000000000004`. Add up enough lines and the total can be off by a cent, and finance will notice.
- `OrderService` converts each price to **integer cents** once, does all the maths in integers (`unit × qty`, then the sum), and formats back to `"2000.28"` only at the end. The test buys 3 × `0.10` alongside 2 × `999.99` and asserts an exact `"2000.28"`.
- Alternatives: `bcmath` / `brick/money` for arbitrary precision. Or store minor units in the DB (`price_cents BIGINT`) throughout.

---

### Q7. A request sends the same product twice: `[{id:1, qty:3}, {id:1, qty:2}]`. Stock is 4
**Level:** 🔴 Senior

**Strong answer:**
- If each line were checked separately, `3 ≤ 4` passes, reduces stock to 1, then `2 ≤ 1` fails. The transaction still rolls back, so it's *safe*. But the error message is confusing, and the client wasted a round trip.
- Worse, without a transaction, the first line would be saved.
- The code **merges duplicate lines first** (`mergeDuplicateLines` → `[1 => 5]`), checks `5 ≤ 4` once, and stores a single order line with quantity 5.

**Proven by:** `test_duplicate_lines_are_merged_and_checked_together`.

---

### Q8. Out of stock: 409 or 422?
**Level:** 🟡 Mid

**Strong answer:**
- **422** means the request itself is invalid: wrong types, missing fields, a product that doesn't exist. Validation catches these before the transaction even starts.
- **409 Conflict** means the request is valid, but conflicts with the **current state** of the server. The same request might succeed a minute later, after a restock.
- The exception carries the product, the quantity requested and the quantity available, so the client can show "Only 1 left".

---

### Q9. Bob requests `/api/orders/{alice's id}`. 403 or 404?
**Level:** 🟡 Mid → 🔴 Senior

**Strong answer:**
- **404.** The query is **scoped to the current user** (`$request->user()->orders()->findOrFail($id)`), so other people's orders simply don't exist as far as Bob can tell.
- A 403 would confirm "this order ID exists, it's just not yours", which lets someone measure order volume or probe IDs one by one (an IDOR-style leak).
- Scoping the query is also safer than "load the order, then check the owner": you can't forget the check, because the unscoped query is never written.

**Proven by:** `test_users_only_see_their_own_orders`.

---

### Q10. Our tests run on SQLite. Do they really prove transactions work on MySQL?
**Level:** 🔴 Senior

**Strong answer:**
- Partly. `RefreshDatabase` already wraps each test in a transaction, so `DB::transaction()` inside the app becomes a **savepoint** (a nested transaction). Rolling back to a savepoint behaves the same for these checks, so atomicity is tested.
- What SQLite **can't** prove: MySQL's row locks, gap locks, deadlock detection, and REPEATABLE READ behaviour. SQLite locks the whole database for writes, so race conditions simply don't happen in its tests.
- For this feature we also ran the failure scenario against the **real MySQL** dev database, inside an outer transaction that was rolled back afterwards. Stock was restored and no order was written.
- Proper fix: run CI against MySQL, and test concurrency with real parallel connections (coming in *Race Conditions*).

---

### Q11. Where would you put "send order confirmation email"?
**Level:** 🔴 Senior

**Strong answer:**
- **Not inside the transaction.** If the transaction rolls back after the email was sent, the customer gets a confirmation for an order that doesn't exist. And with `attempts: 3`, a deadlock retry would send it twice.
- Dispatch it **after commit**: `dispatch(new SendOrderConfirmation($order))->afterCommit()`, or `ShouldDispatchAfterCommit` on the event or job, or `DB::afterCommit(fn () => ...)`. Laravel holds it until the outermost transaction commits, and drops it on rollback.
- For guaranteed delivery (no lost emails if the process dies right after commit), use the **outbox pattern**: write an `outbox` row *inside* the transaction, and have a worker send it afterwards.

---

## curl

```bash
BASE=http://localhost:8000
TOKEN=$(curl -s -X POST $BASE/api/auth/login -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"12345678"}' | jq -r '.data.token')

# Place an order (any logged-in user)
curl -X POST $BASE/api/orders \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"items":[{"product_id":1,"quantity":2},{"product_id":2,"quantity":1}]}'

# Try to order more than is in stock → 409, nothing saved
curl -X POST $BASE/api/orders \
  -H "Accept: application/json" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" \
  -d '{"items":[{"product_id":1,"quantity":1},{"product_id":2,"quantity":99999}]}'

# My orders (paginated, items included)
curl $BASE/api/orders -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"

# One of my orders (someone else's → 404)
curl $BASE/api/orders/1 -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```
