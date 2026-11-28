# Laravel Caching — Interview Questions

**Feature:** two caching strategies, picked per use case.

| What | Strategy | Invalidation |
|---|---|---|
| `GET /api/products/{id}` | Cache-aside, 10 min TTL ([CachedProductRepository](../../app/Repositories/CachedProductRepository.php) + [ProductCache](../../app/Services/ProductCache.php)) | **Explicit on every write**: observer (Eloquent), stock controller (query builder), order event listener |
| `GET /api/reports/top-products` | `Cache::flexible([300, 600])`, stale-while-revalidate ([SalesReport](../../app/Services/SalesReport.php)) | **Time-based only**: reports tolerate 5 min of staleness |

**Tests:**
- [ArchitectureTest](../../tests/Feature/ArchitectureTest.php): second read = **0 queries**; every kind of write invalidates.
- [PerformanceTest](../../tests/Feature/PerformanceTest.php): the report is cached, then refreshed after the TTL.

---

### Q1. We cached products. A customer sees "5 in stock", orders 3, and the page still says 5. What did you miss?
**Level:** 🔴 Senior: real issue in this repo (✅ Fixed in this repo)

**Strong answer:**
- Invalidation was hooked to the **model observer**, but orders change stock with **query-builder** `decrement()`, which **doesn't fire model events**. The stock adjust endpoint has the same problem.
- The fix: one class (`ProductCache`) owns the keys, and **every write path** calls `forget()`:
  - Eloquent saves and deletes → `ProductObserver`
  - `PUT /stock` and `/stock/adjust` → explicit call
  - orders → the `ForgetCachedProducts` listener on `OrderPlaced` / `OrderCancelled`. It runs **sync, after commit**: before the response, so it's read-your-writes, and never for a rolled-back order.
- `test_every_kind_of_write_invalidates_the_cached_product` covers all five paths.

**Red flags:** "Just use a 30-second TTL." That's still wrong for 30 seconds on a field people buy against.

---

### Q2. Why invalidate (delete) instead of updating the cached value on write?
**Level:** 🔴 Senior

**Strong answer:**
- With write-through, two concurrent writers can put values in the cache **in the opposite order** from their DB commits. The cache then keeps the older value until the TTL expires.
- Delete-on-write plus lazy reload on the next read is simpler and self-healing.
- A small race remains: a reader loads the old row, a writer commits and deletes the key, then the reader writes the old value into the cache. The TTL (10 min) bounds it. Strict systems use versioned keys or short leases.

---

### Q3. Why not cache the product **list** too?
**Level:** 🔴 Senior

**Strong answer:**
- The key space is `search × page × per_page`, which is unbounded. Every write would have to invalidate **all** list pages. Tags (Redis or Memcached only; this app's database store doesn't support them) or a version-counter key would be needed.
- The list query is already 0.3 ms with the `created_at` index (see [database-indexing.md](database-indexing.md)). Caching something that cheap adds staleness bugs for no gain.

---

### Q4. What is `Cache::flexible()` and why use it for the report?
**Level:** 🔴 Senior

**Strong answer:**
- Stale-while-revalidate:
  - for 0–5 min the value is fresh
  - from 5–10 min the **stale** value is returned instantly and a refresh runs **after the response** (deferred)
  - after 10 min it's a normal miss
- It prevents a **cache stampede**. With plain `remember`, the moment the key expires, every concurrent request runs the expensive aggregate at the same time. With flexible, one background refresh happens and nobody waits.

---

### Q5. Cache driver choice. Dev uses `database`. Production?
**Level:** 🟡 Mid

**Strong answer:**
- **Redis**: shared across servers, fast, atomic `INCR` and locks, tags, and it's the natural queue and rate-limit backend.
- The `database` driver works, but it adds load to the same DB you're trying to protect.
- `file` / `array` are per server or per process, so each server has its own cache and invalidation breaks with multiple servers.
- Also use **cache prefixes per environment**, so staging and production sharing one Redis can't read each other's keys.

---

### Q6. Tests were green. Production threw `__PHP_Incomplete_Class` from the cache. Why?
**Level:** 🔴 Senior: real issue in this repo (✅ Fixed in this repo)

**Strong answer:**
- The first version cached the **Eloquent model object**. Laravel 13's `cache.serializable_classes => false` makes the database and Redis stores call `unserialize()` with **no allowed classes**. That's a defence against PHP object-injection gadgets if someone can write to your cache. The model came back as `__PHP_Incomplete_Class`, and the endpoint returned a 500.
- Tests used the `array` store with `serialize => false`. It keeps PHP objects in memory, so the bug was invisible. We only found it by running the API against the real database cache.
- Fixes:
  1. Cache **plain arrays** (`getAttributes()`, then rehydrate with `newFromBuilder()`). The report caches an array, not a Collection.
  2. Make the test cache serialize like production (`CACHE_ARRAY_SERIALIZE=true` in phpunit.xml). With that, the old code fails 2 tests.
  3. **Version the key** (`products:v2:{id}`). Entries already cached in the old format are never read again, so no flush is needed at deploy time.
