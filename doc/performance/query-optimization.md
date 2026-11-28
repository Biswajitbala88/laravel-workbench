# Query Optimization — Interview Questions

**Feature:** `GET /api/reports/top-products?limit=10&days=30` (admin). It returns best sellers computed in **one aggregate query**, and the result is cached with stale-while-revalidate.

**Code under discussion:** [SalesReport](../../app/Services/SalesReport.php), [ReportController](../../app/Http/Controllers/Api/ReportController.php)
**Tests:** [PerformanceTest](../../tests/Feature/PerformanceTest.php): correct aggregation, cancelled orders excluded, ≤ 3 queries in total (including auth), caching, admin only.

```sql
SELECT order_items.product_id, MAX(product_name), SUM(quantity) AS units, SUM(line_total) AS revenue,
       COUNT(DISTINCT order_id) AS orders
FROM order_items JOIN orders ON orders.id = order_items.order_id
WHERE orders.status <> 'cancelled' AND orders.created_at >= ?
GROUP BY order_items.product_id ORDER BY units DESC LIMIT 10
```

```bash
curl "$BASE/api/reports/top-products?limit=5&days=30" -H "Accept: application/json" -H "Authorization: Bearer $TOKEN"
```

---

### Q1. Why `DB::table()` (query builder) instead of Eloquent here?
**Level:** 🟡 Mid

**Strong answer:**
- The result is an **aggregate row**, not a model. Hydrating Eloquent models for `SUM()` rows adds overhead (casts, events, attributes) for nothing.
- Eloquent is right for entities you'll change. Query builder or `toBase()` is right for read-only projections and reports.

---

### Q2. Why group by `product_id` and use `MAX(product_name)`, instead of joining `products` for the name?
**Level:** 🔴 Senior

**Strong answer:**
- Order items keep a **snapshot** of the name. A deleted product has `product_id = NULL` (`nullOnDelete`), so a JOIN to `products` would drop or break those rows. A renamed product would show the new name for old sales.
- It's also one fewer join.
- `MAX()` is needed because under `ONLY_FULL_GROUP_BY` (MySQL's default) you can't select a non-aggregated column that isn't in `GROUP BY`. If the product was renamed, it picks one deterministic name.

---

### Q3. Your process for a slow endpoint?
**Level:** 🔴 Senior

**Strong answer:**
1. **Measure** first: the slow query log, Telescope/Pulse, `DB::listen`. Find out *which* query is slow and *how often* it runs. Often the problem is 300 fast queries, not one slow one.
2. `EXPLAIN` / `EXPLAIN ANALYZE`. Look for `type=ALL`, `Using filesort`, `Using temporary`, and a big `rows` estimate.
3. Fix in this order:
   1. don't run it (cache, or remove it)
   2. run it once (fix the N+1)
   3. make it cheaper (index, select fewer columns, aggregate in SQL, keyset pagination)
   4. move it off the request (queue, precompute)
4. Re-measure, and add a test that locks the result in: a query-count assertion.

**Red flags:** Adding cache first. That hides the slow query until the cache is cold, under peak load.

---

### Q4. Small wins you'd look for in a code review?
**Level:** 🟡 Mid

**Strong answer:**
- `->exists()` instead of `->count() > 0`; `->value('col')` / `->pluck()` instead of loading models.
- Select only the columns you need for big rows (`description` is TEXT).
- `whereIn` with 50,000 ids → use a join or chunks.
- No queries inside loops: use `upsert` or `insert` in batches, and `increment` instead of load-and-save.
- Paginate everything that can grow. `per_page` is capped at 100 in this repo.
