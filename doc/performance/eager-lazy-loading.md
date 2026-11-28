# Eager Loading & Lazy Loading — Interview Questions

**Feature:** relations are loaded explicitly everywhere:
- `with('items')` on order lists
- `load('items')` after creating an order
- `loadMissing('user', 'items')` in a queued listener
- `lazyById()` streaming in the CSV export job

**Code under discussion:** [OrderController](../../app/Http/Controllers/Api/OrderController.php), [OrderService](../../app/Services/OrderService.php), [SendOrderConfirmation](../../app/Listeners/SendOrderConfirmation.php), [ExportSalesChunk job](../../app/Jobs/ExportSalesChunk.php)

---

### Q1. `with()` vs `load()` vs `loadMissing()`. Where does this repo use each?
**Level:** 🟢 Junior → 🟡 Mid

**Strong answer:**

| Method | When | Repo example |
|---|---|---|
| `with('items')` | Building the query; you know up front | `OrderController::index` / `show` |
| `load('items')` | You already have the model or collection | `OrderService::place()` after `createMany` |
| `loadMissing(...)` | Load only if not loaded yet; safe to call repeatedly | Queued listener (model was re-hydrated on the worker) |

---

### Q2. Is eager loading always better?
**Level:** 🔴 Senior

**Strong answer:**
- No. Eager-loading a relation you **don't use** costs a query and memory on every request.
- `with('items')` on a 10,000-row page also loads every item. Paginate first; the eager load then only covers the page (15 orders).
- Selective loading: `with(['items:id,order_id,product_name,quantity'])`. Include the foreign key, or the relation can't be matched to its parent.
- Counts or existence only: `withCount('items')` or `withExists('items')`. Constrained: `with(['items' => fn ($q) => $q->where('quantity', '>', 1)])`.

---

### Q3. "Lazy" also means `lazy()` / `cursor()` / `chunkById()`. When do you need them?
**Level:** 🔴 Senior

**Strong answer:**
- `Order::all()` on 2 M rows builds 2 M models in memory. A worker running out of memory fails the job.
- `chunkById(1000)` / `lazyById(1000)` stream rows in pages using `WHERE id > last LIMIT 1000`. Memory stays flat. The export job uses it.
- `cursor()` streams with an unbuffered PDO cursor: one model at a time, but **no eager loading** and it holds the connection.
- Avoid `chunk()` (offset-based) when you **update the rows you filter on**. The offset skips rows, because the result set shrinks underneath it. `chunkById` is immune to that.
