# Product CRUD — Questions

**Code under discussion:** [ProductController](../../app/Http/Controllers/Api/ProductController.php), [StoreProductRequest](../../app/Http/Requests/Product/StoreProductRequest.php), [UpdateProductRequest](../../app/Http/Requests/Product/UpdateProductRequest.php), [Product model](../../app/Models/Product.php), [routes/api.php](../../routes/api.php)

```php
$productId = ['product' => '[0-9]+'];
Route::apiResource('products', ProductController::class)->only(['index', 'show'])->where($productId);
Route::middleware('auth:sanctum')->group(function () use ($productId) {
    Route::apiResource('products', ProductController::class)->except(['index', 'show'])->where($productId);
});
```

---

### Q1. Why register the same resource twice?
**Level:** 🟢 Junior

**Interviewer:** "Explain these two `apiResource` lines. Could you do it in one?"

**Strong answer:**
- `apiResource` = index, store, show, update, destroy (no `create`/`edit` form routes). The first line makes reads public; the second puts writes behind `auth:sanctum`.
- Alternatives: one `apiResource` plus `$this->middleware()` in the controller, or the controller's `HasMiddleware` interface with `except: ['index','show']`. All are fine; the route-file version shows the auth boundary in one place.

---

### Q2. A customer just deleted your whole catalogue
**Level:** 🟡 Mid → 🔴 Senior · **✅ Fixed in this repo**

**Interviewer:** "Any registered user can call `DELETE /api/products/5`. Walk me through fixing it properly."

**Strong answer:**
- **Authentication ≠ authorization.** `auth:sanctum` answers "who are you?", not "are you allowed?". Before the fix, both FormRequests returned `true` from `authorize()`.
- Fix:
  1. Add a role (`is_admin` boolean, or a roles table / spatie-permission if roles will grow).
  2. Write a `ProductPolicy` (`create`, `update`, `delete`).
  3. Enforce it with `->can('update', 'product')` on routes, `Gate::authorize()` in the controller, or `$this->user()->can(...)` in the FormRequest's `authorize()`.
  4. The result is **403** (not 401) for logged-in users without permission.
- Bonus: Sanctum token **abilities** (`createToken('admin', ['products:write'])`) limit what a *token* can do, which is useful for third-party integrations.
- Add tests proving a non-admin gets 403.

**How this repo fixed it:**
- Migration `add_is_admin_to_users_table` (default `false`). It's **not** fillable, so nobody can register as an admin.
- `App\Policies\ProductPolicy` (`create`/`update`/`delete` → `$user->is_admin`), found automatically by naming convention.
- `StoreProductRequest` / `UpdateProductRequest` `authorize()` call `$this->user()->can(...)`, and `destroy()` calls `Gate::authorize('delete', $product)`.
- `php artisan app:make-admin you@example.com` promotes a user. The seeder creates `admin@example.com` as an admin.
- Test: `test_non_admin_cannot_create_update_or_delete`.

**Bug found while fixing it (a good follow-up question):** the first version returned **500, not 403**. `User::factory()->create()` (and `User::create()` at registration) leaves `is_admin` **unset on the in-memory model**, even though the DB default is `false`, so the policy's `bool` return type got `null`. Fixed with `protected $attributes = ['is_admin' => false]` on the model. *Lesson: a DB default doesn't reach the model you already have in memory until it's reloaded.*

**Follow-up:** "401 vs 403?" → 401: we don't know who you are. 403: we know who you are, and the answer is no.

**Red flags:** Checking `if ($user->email === 'admin@...')` in the controller. Mixing up authentication and authorization.

---

### Q3. Why is price returned as `"999.50"`, a string?
**Level:** 🟡 Mid

**Strong answer:**
- `decimal(10,2)` column plus `decimal:2` cast. Laravel returns decimals as **strings** so no precision is lost on the way to JSON.
- Never store money as a float: `0.1 + 0.2 !== 0.3`. Options: DECIMAL columns, or integers in minor units (`99950` paise/cents), which many payment systems prefer. Multi-currency needs a currency column and a library like `brick/money`.
- The frontend should format it for display, not do arithmetic on JS floats.

**Red flags:** "Just use float, it's two decimals."

---

### Q4. The products table grows to 2 million rows. What breaks first?
**Level:** 🔴 Senior

**Strong answer:**
- **Search:** `where('name', 'like', "%{$search}%")`: the leading `%` means **no index can be used**, so every search is a full table scan. Options: a MySQL `FULLTEXT` index with `whereFullText()`, Laravel Scout with Meilisearch/Typesense/Algolia, or prefix-only search (`term%`), which can use an index.
- **Pagination:** `paginate()` runs a `COUNT(*)` on every request, and `OFFSET 1,000,000` scans and throws away a million rows. Use `cursorPaginate()` (keyset pagination on `id`/`created_at`) for infinite scroll, or `simplePaginate()` to skip the count.
- **Sorting:** `latest()` orders by `created_at`, which has no index. Add one, or order by `id`.
- The `per_page` cap of 100 is already in place, so a client can't request every row at once.

**Follow-up:** "Is the LIKE search SQL-injectable?" → No. `$search` is sent as a **bound parameter**. But `%` and `_` typed by the user act as wildcards, so searching for `%` matches everything. Escape them if that matters.

---

### Q5. PUT with only `{"price": 899}`: does it wipe the other fields?
**Level:** 🟡 Mid

**Strong answer:**
- No. The update rules use `sometimes`, so only the fields sent are validated, and `validated()` contains only those, so `update()` changes only those.
- Strictly by REST, **PUT** means "replace the whole thing" and **PATCH** means "partial update". This API treats both as PATCH. That's common and pragmatic, but it should be documented.
- `"name": ""` → 422. `ConvertEmptyStringsToNull` turns it into `null`, which fails `required`. `"description": null` is allowed and clears it.

---

### Q6. A deleted product needs to come back, and old orders reference it
**Level:** 🔴 Senior

**Strong answer:**
- `delete()` here is a **hard delete**. Once orders exist, that's either impossible (FK constraint error, so a 500) or destructive (orphaned order lines).
- Options:
  - **Soft deletes** (`SoftDeletes` trait plus a `deleted_at` column): hidden from queries, restorable, history kept. Route model binding automatically excludes soft-deleted rows, so you get a 404.
  - An **is_active / archived** flag: clearer business meaning ("discontinued"), but every query must remember to filter on it.
  - **Snapshot** the name and price onto order lines, so orders never depend on the current product row. You should do this anyway: prices change.

**Red flags:** "Just use cascade delete."

---

### Q7. DELETE twice: the second returns 404. Is that correct?
**Level:** 🟡 Mid

**Strong answer:**
- Idempotency is about **server state**, not identical responses. After either call the product is gone, so DELETE is idempotent.
- The 404 on the second call is acceptable and common. Some APIs return 204 for both. Clients should treat a 404 on DELETE as "already deleted".

---

### Q8. `/api/products/1abc` returns product 1. Explain
**Level:** 🔴 Senior · **✅ Fixed in this repo (was MySQL-only)**

**Interviewer:** "QA found that `GET /api/products/1abc` returns product 1. How?"

**Strong answer:**
- Implicit route model binding runs `where('id', '1abc')`. **MySQL converts the string to a number** when comparing it with an integer column: `'1abc'` becomes `1`. (`SELECT '1abc' = 1` returns `1`.) `/api/products/abc` becomes `0`, so it 404s.
- SQLite in the tests behaves differently, so **tests won't catch it**.
- Impact: usually cosmetic, but it's a cache-key, logging and security smell (an "ID allowlist" check on the raw string could be bypassed).
- Fix: constrain the route parameter with `Route::pattern('product', '[0-9]+')` in a service provider, or `->whereNumber('product')` on the routes. Non-numeric IDs then don't match any route and get a 404.

**How this repo fixed it:** `->where(['product' => '[0-9]+'])` on both `apiResource` calls in `routes/api.php`. `/api/products/1abc` now returns `404 {"message":"Resource not found."}` (no route matched) instead of product 1. Test: `test_non_numeric_ids_do_not_resolve`. That test also passes on SQLite, because the route constraint applies before any query runs.

**Red flags:** "That's impossible, it must be a caching issue."

---

### Q9. Two users buy the last item at the same time
**Level:** 🔴 Senior

**Interviewer:** "Stock is 1. You're building `PurchaseController`. Two requests arrive together. Write the stock decrement."

**Strong answer:**
- Wrong (a race condition): read stock, check `> 0`, subtract in PHP, `save()`. Both requests read 1, and both sell.
- Right, as an atomic conditional update:
  ```php
  $affected = Product::whereKey($id)->where('stock', '>=', $qty)->decrement('stock', $qty);
  if ($affected === 0) { /* out of stock → 409/422 */ }
  ```
- Or inside `DB::transaction()` with `lockForUpdate()` when several rows or steps must change together (stock, order, payment).
- Also add a DB-level guard: `stock` is `UNSIGNED`, so going negative fails in MySQL strict mode.
- Mention the bigger picture: reserve stock, then confirm on payment, and release on timeout.

**Follow-up:** "Optimistic or pessimistic locking here?" → For a hot item with high contention, pessimistic locking or an atomic update. For low contention, optimistic locking with a version column and retries.

---

### Q10. We added columns with a new migration instead of editing the old one. Why?
**Level:** 🟡 Mid

**Interviewer:** "The original products migration only had `id` and timestamps. Why not just edit it?"

**Strong answer:**
- It had **already run**. Editing it does nothing on existing databases (they're recorded in the `migrations` table), and re-running it with `migrate:fresh` **wipes data**. Every environment must reach the same schema by moving forward.
- Production concern: adding `NOT NULL` columns with no default to a table that already has rows. MySQL fills them with implicit defaults (`''`, `0`); Postgres **fails**. Safer: add the column as nullable, backfill it, then add the constraint. For huge tables, consider online schema-change tools (gh-ost / pt-osc), because ALTER can lock the table.

**Red flags:** "Edit the migration and run `migrate:fresh` on prod."
