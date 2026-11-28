# Service Layer Pattern — Interview Questions

**Feature:** [OrderService](../../app/Services/OrderService.php) owns the "place order" and "cancel order" use cases: transactions, stock rules, money math and domain events. [OrderController](../../app/Http/Controllers/Api/OrderController.php) only translates HTTP to the service and back.

```php
public function store(StoreOrderRequest $request): JsonResponse
{
    $order = $this->orders->place($request->user(), $request->validated('items'));   // that's all
    return response()->json(['message' => 'Order placed successfully.', 'data' => new OrderResource($order)], 201);
}
```

---

### Q1. What belongs in the controller and what belongs in the service?
**Level:** 🟡 Mid

**Strong answer:**

| Controller (HTTP) | Service (business) |
|---|---|
| Validation (FormRequest), auth (`$request->user()`) | Transactions, locking, retries |
| Status codes, JSON shape (Resources) | Stock rules, totals in cents, snapshots |
| Reading query parameters | Firing domain events |

- The test: could you call it from an artisan command or a queue job **without a Request**? `OrderService::place(User, array)` can, and the scheduled `orders:expire-unpaid` command reuses `cancel` logic the same way.

---

### Q2. The service throws `InsufficientStockException`, which renders a 409. Isn't that HTTP leaking into the domain?
**Level:** 🔴 Senior

**Strong answer:**
- Partly. The exception carries **domain data** (product, requested, available), and its `render()` method maps it to HTTP. Laravel calls `render()` only in an HTTP context. A CLI caller just catches the exception.
- A stricter design keeps the exceptions pure and maps them in `bootstrap/app.php` (`$exceptions->render(...)`). That's cleaner with several delivery mechanisms. `render()` on the exception is the pragmatic middle.
- What must **not** happen: the service returning `response()->json()`, or reading `request()`.

---

### Q3. When does a service layer become an anti-pattern?
**Level:** 🔴 Senior

**Strong answer:**
- "Anemic" services that just wrap `Model::create($data)`. That adds a hop and no value.
- **God services** (`OrderService` with 40 methods). Split them per use case (`PlaceOrder`, `CancelOrder` action classes) when a class grows past a few cohesive operations.
- Services that call each other in circles. That usually means domain events are needed (see [events-listeners.md](events-listeners.md)).

---

### Q4. How do you test a service versus a controller?
**Level:** 🟡 Mid

**Strong answer:**
- **Service:** call it directly with models from factories and assert DB state and exceptions. It's faster and the failures are more precise. See [OrderServiceTest](../../tests/Unit/OrderServiceTest.php).
- **Controller:** feature tests over HTTP that assert status, JSON shape and auth, the contract the frontend relies on.
- Both are needed: the service test proves the rule, and the feature test proves the wiring.
