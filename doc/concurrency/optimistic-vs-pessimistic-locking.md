# Optimistic vs Pessimistic Locking — Interview Questions

**Feature:** each product has a `version` column, and every write increments it.
- `PUT /api/products/{id}/stock` with `{"stock": 40, "version": 7}` only succeeds if the version is still 7.
- If not, it returns **409 with the current product**.

**Code under discussion:**
- [ProductStockController::set()](../../app/Http/Controllers/Api/ProductStockController.php)
- [StaleProductException](../../app/Exceptions/StaleProductException.php)
- [Product::booted()](../../app/Models/Product.php)
- [OrderService::cancel()](../../app/Services/OrderService.php) (pessimistic)
- [RaceDemo](../../app/Console/Commands/RaceDemo.php)

```php
$updated = Product::whereKey($id)->where('version', $sentVersion)
    ->update(['stock' => $stock, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);

if ($updated === 0) throw new StaleProductException($product->refresh(), $sentVersion); // 409
```

```bash
# Read the current version
curl -s $BASE/api/products/1 -H "Accept: application/json" | jq '.data.version'
# Set stock using it → 200, version + 1
curl -X PUT $BASE/api/products/1/stock -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer $TOKEN" -d '{"stock": 40, "version": 0}'
# Same version again → 409 + current data
```

---

### Q1. Explain optimistic vs pessimistic locking to a junior.
**Level:** 🟢 Junior → 🟡 Mid

**Strong answer:**
- **Pessimistic:** "Conflicts are likely, so lock first." `SELECT ... FOR UPDATE` blocks others until commit. Used in `OrderService::cancel()`.
- **Optimistic:** "Conflicts are rare, so don't lock; detect them at write time." Read a `version`, then write `WHERE version = ?`. 0 rows means someone else changed it, so retry or report a 409.
- Optimistic locking holds **no database lock** between read and write. That is why it works across HTTP requests (edit form opened at 10:00, saved at 10:15). Pessimistic locking only works inside one transaction.

---

### Q2. Two admins edit the same product's stock in two browser tabs. Which approach, and why can't the other one work?
**Level:** 🟡 Mid

**Strong answer:**
- **Optimistic.** A DB lock can't be held between two HTTP requests: the transaction ends when the first request ends.
- Even if you could, a lock held while a human thinks would block every order on that product.
- With a version, admin B gets a 409 containing the current data. The UI says "changed by someone else, here's the new value". That is a much better result than silently losing admin A's change.

**Red flags:** "Last write wins is fine." For stock it means warehouse counts silently disappear.

---

### Q3. Under heavy contention — 10 buyers, 1 SKU — optimistic vs pessimistic: which performs better?
**Level:** 🔴 Senior

**Strong answer:**
- **Pessimistic** (or atomic). Under optimistic locking, every conflict means the loser wasted a read, then retries and may lose again. With N contenders the number of retries grows quickly. `demo:race optimistic` needed up to 20 attempts with jitter.
- Pessimistic makes processes queue on the row lock: no wasted work, but throughput is limited to one at a time, and you risk lock waits and deadlocks.
- Rule of thumb: **low contention or long think-time → optimistic. High contention on a hot row → atomic statement or pessimistic.**

---

### Q4. Laravel's `PATCH /products/{id}` goes through Eloquent, not the versioned endpoint. How does the version stay honest?
**Level:** 🔴 Senior: real issue in this repo

**Strong answer:**
- Optimistic locking only works if **every writer bumps the version**. One writer that forgets breaks it: the optimistic client's version still matches, and it overwrites a change it never saw.
- In this repo, writes bump the version in three places:
  - **Eloquent writes:** a `Product::updating` hook does it.
  - **`OrderService` decrements and increments:** they pass `['version' => DB::raw('version + 1')]`, because query-builder writes skip model events.
  - **The adjust endpoint:** passes the same extra column.
- Test: `test_eloquent_update_and_orders_also_bump_the_version`.
- Caveat: the Eloquent hook does `original + 1` in PHP. Two simultaneous PATCHes both write N+1, so PATCH itself stays last-write-wins. The guarantee is only that an optimistic client never overwrites a newer change.

**Follow-up:** *"How would you make PATCH optimistic too?"* Accept an `If-Match: "7"` header (an ETag holding the version) and add `WHERE version = 7`. Return **412 Precondition Failed** on mismatch, or **428 Precondition Required** if the header is missing. That is the HTTP-native form.

---

### Q5. Version number vs `updated_at` as the optimistic token?
**Level:** 🔴 Senior

**Strong answer:**
- `updated_at` has 1-second resolution in MySQL `TIMESTAMP` by default. Two writes in the same second have the same token, so a conflict goes unnoticed.
- `updated_at` also changes for unrelated reasons (`touch()`), and clock skew between app servers makes it non-monotonic.
- An integer version is monotonic, compact, and easy to compare. A content hash (ETag) is an alternative when there is no version column.
