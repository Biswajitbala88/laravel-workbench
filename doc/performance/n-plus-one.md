# N+1 Query Problem — Interview Questions

**Feature:** `Model::preventLazyLoading()` is on in local and testing, so any N+1 **throws** and fails the test suite. In production a violation is only **logged**. `GET /api/orders` eager-loads `items`. A test proves the query count is the same for 1 order and for 20.

**Code under discussion:** [AppServiceProvider::configureModels()](../../app/Providers/AppServiceProvider.php), [OrderController::index()](../../app/Http/Controllers/Api/OrderController.php), [SalesReport](../../app/Services/SalesReport.php)
**Tests:** [PerformanceTest](../../tests/Feature/PerformanceTest.php)

---

### Q1. Spot the bug: `foreach (Order::all() as $o) { echo $o->items->count(); }`
**Level:** 🟢 Junior

**Strong answer:**
- 1 query loads the orders, then **1 query per order** for `items`. 1,000 orders means 1,001 round trips, which is the N+1.
- Fix it with `Order::with('items')->get()`, which is 2 queries in total (`WHERE order_id IN (...)`).
- If you only need the count, use `withCount('items')`. That's one query with a subselect and no item rows in memory.

---

### Q2. How do you stop N+1s from reaching production in the first place?
**Level:** 🟡 Mid

**Strong answer:**
- `Model::preventLazyLoading()` makes lazy loading throw `LazyLoadingViolationException`. Feature tests hit every endpoint, so an N+1 fails CI. `test_lazy_loading_a_relation_throws_outside_production` demonstrates it.
- Production uses `handleLazyLoadingViolationUsing(fn → Log::warning)`. A missed case is **slower, not down**.
- Add **query-count assertions** for list endpoints: `test_orders_index_runs_the_same_number_of_queries_for_1_or_20_orders`. Asserting a fixed number is brittle; asserting that the count is **constant as N grows** is what actually matters.
- Telescope, Debugbar or Pulse slow-query reports help in development and staging.

**Follow-up:** *"`preventLazyLoading` didn't throw for `Order::first()->items`. Why?"* It only triggers when the model was loaded **as part of a collection with more than one model**. A single model lazy-loading is one query, not N+1.

---

### Q3. API Resources are a common N+1 source. Why, and how does this repo avoid it?
**Level:** 🔴 Senior

**Strong answer:**
- Writing `'items' => OrderItemResource::collection($this->items)` in a resource **lazy loads on every row** of a list.
- `OrderResource` uses `$this->whenLoaded('items')`. The resource only includes the relation if the **controller** chose to eager-load it, so loading stays a controller decision, which is visible and testable.

---

### Q4. A report shows "units sold per product". Junior version: `Product::all()->map(fn ($p) => $p->orderItems->sum('quantity'))`. Critique it.
**Level:** 🔴 Senior

**Strong answer:**
- It's an N+1, **and** every order item is pulled into PHP memory just to sum it. With 1 M items, the worker runs out of memory.
- Even `with('orderItems')` only fixes the query count; the memory problem remains.
- Aggregate in the database instead: `SalesReport::topProducts()` is a single `JOIN + GROUP BY + SUM + LIMIT` query. The test asserts that the query count stays the same.
