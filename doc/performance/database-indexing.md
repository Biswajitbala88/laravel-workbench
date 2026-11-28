# Database Indexing — Interview Questions

**Feature:** the [performance indexes migration](../../database/migrations/2026_11_28_100000_add_performance_indexes.php) adds:
- `products(created_at)` for `GET /products`, which runs `ORDER BY created_at DESC LIMIT 15`
- `orders(status, created_at)` for the report and `orders:expire-unpaid`

## Measured on MySQL 8: 200,000 products (temporary table)

| Query | Plan | Avg time |
|---|---|---|
| `ORDER BY created_at DESC LIMIT 15`, **no index** | `ALL` (full scan), 199,529 rows, **Using filesort** | **176 ms** |
| same, **with `index(created_at)`** | `index`, **15 rows**, Backward index scan | **0.34 ms** (≈500× faster) |
| `WHERE name LIKE '%Product 1999%'`, with `index(name)` | name index **not used**; walks created_at and filters | 58 ms |
| `WHERE name LIKE 'Product 1999%'` (prefix) | `range` on `index(name)`, 111 rows | **0.40 ms** |
| `ORDER BY created_at LIMIT 15 OFFSET 190000` | optimizer gives up on the index: full scan + filesort | **270 ms** |

---

### Q1. Why did one index make the product list 500× faster?
**Level:** 🟡 Mid

**Strong answer:**
- Without an index, MySQL has to read **all 200 k rows**, sort them (filesort), then return 15.
- A B-tree on `created_at` is already sorted. MySQL reads the **last 15 entries backwards** and stops. EXPLAIN shows `rows=15, Backward index scan`.
- Indexes serve `ORDER BY ... LIMIT`, not only `WHERE`. People forget this.

---

### Q2. Search uses `LIKE '%term%'` and there's an index on `name`. Why is it still slow?
**Level:** 🟡 Mid → 🔴 Senior: real trade-off in this repo

**Strong answer:**
- A B-tree is sorted by the **prefix** of the value. `'%term'` could start anywhere, so the index can't narrow the search. We measured it: 58 ms with the name index unused, versus **0.40 ms** for a prefix `LIKE 'term%'`.
- Options:
  - prefix search only (autocomplete)
  - a `FULLTEXT` index with `whereFullText()`
  - a search engine (Meilisearch or Typesense through Laravel Scout) for typo tolerance and ranking
- This repo keeps "contains" semantics for UX and would move to Scout at scale. That's a deliberate trade-off.

---

### Q3. Why is the orders index `(status, created_at)` and not `(created_at, status)`?
**Level:** 🔴 Senior

**Strong answer:**
- Composite index rule: **equality columns first, then range or sort columns**. `orders:expire-unpaid` runs `WHERE status = 'placed' AND created_at < ?`. With `(status, created_at)` that's one contiguous range in the index.
- With `(created_at, status)` the range on `created_at` comes first, and `status` can only be filtered row by row inside that range.
- The **leftmost prefix** rule: the index also serves `WHERE status = ?` alone, but not `WHERE created_at > ?` alone.

---

### Q4. Why not index every column?
**Level:** 🟡 Mid

**Strong answer:**
- Every INSERT, UPDATE and DELETE has to update every index. Order placement decrements stock constantly, and indexes on `stock` would slow down the hot path.
- Indexes take memory in the buffer pool and compete with data pages.
- The optimizer may pick a poor index. Low-selectivity columns (a boolean `is_admin`) rarely help.
- Index the queries you **actually run**. Find them with the slow query log, `EXPLAIN`, and `performance_schema`.

---

### Q5. Page 12,000 of the product list takes 270 ms even with the index. Why, and what's the fix?
**Level:** 🔴 Senior

**Strong answer:**
- `OFFSET 190000` means: read 190,015 entries and throw away 190,000. The optimizer decided a full scan plus sort was cheaper than that many index lookups.
- Fix it with **keyset (cursor) pagination**: `WHERE (created_at, id) < (?, ?) ORDER BY created_at DESC, id DESC LIMIT 15`. Every page is ~0.3 ms. Laravel has `cursorPaginate()`.
- Trade-off: no "jump to page 500" and no total count. That's fine for feeds and infinite scroll, but not for admin tables that need page numbers.
