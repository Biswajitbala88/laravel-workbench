# Events & Listeners — Interview Questions

**Feature:** `OrderService` dispatches `OrderPlaced` and `OrderCancelled` **inside** its transaction. Both events implement `ShouldDispatchAfterCommit`, so listeners run only after COMMIT.

| Listener | Event(s) | Sync / queued | Does |
|---|---|---|---|
| `ForgetCachedProducts` | both | **sync** | Invalidates cached products whose stock changed |
| `SendOrderConfirmation` | `OrderPlaced` | **queued** | Emails (and SMS) the customer |

**Code under discussion:** [Events/](../../app/Events), [Listeners/](../../app/Listeners), [OrderPlacedNotification](../../app/Notifications/OrderPlacedNotification.php)

**Tests:** [ArchitectureTest](../../tests/Feature/ArchitectureTest.php): events are dispatched, the listener is queued, a rolled-back order sends **no** email, and caches are invalidated.

```bash
php artisan event:list | grep Order   # auto-discovered listeners (type-hinted handle())
php artisan queue:work                # processes SendOrderConfirmation (QUEUE_CONNECTION=database)
```

---

### Q1. Why not just call `Mail::send()` at the end of `place()`?
**Level:** 🟡 Mid

**Strong answer:**
- **Coupling:** the order use case would know about email, SMS, analytics, cache and every future side effect. With events, `OrderService` announces a fact, and each listener handles one side effect.
- **Latency and failure isolation:** a queued listener means the customer doesn't wait for SMTP, and an SMTP outage doesn't fail the order.
- **Retries:** the queued listener retries on its own; see [job-retries.md](../queues/job-retries.md).

**Red flags:** Using events for **core** logic that must succeed together with the order (decrementing stock in a listener). That belongs in the transaction.

---

### Q2. What bug does `ShouldDispatchAfterCommit` prevent?
**Level:** 🔴 Senior

**Strong answer:**
- Without it, the event fires **inside** the transaction:
  1. A queued listener can be **picked up by a worker before COMMIT**. It loads `Order #42`, gets "not found" (or stale data), and fails.
  2. If the transaction later **rolls back** (the third item is out of stock), the email "Order #42 confirmed" has already gone out for an order that doesn't exist.
- With it, Laravel holds the event until the outermost transaction commits, and **drops it on rollback**. The test `test_customer_gets_a_confirmation_but_not_for_a_rolled_back_order` proves it.
- Related settings: `after_commit => true` on the queue connection, or `$afterCommit = true` on a job or listener, for direct dispatches.

---

### Q3. Why is `ForgetCachedProducts` synchronous but `SendOrderConfirmation` queued?
**Level:** 🔴 Senior

**Strong answer:**
- If cache invalidation were queued, the next `GET /products/1`, even from the same client, could read the old stock until a worker ran. **Read-your-writes** consistency needs it to happen before the response.
- Email is slow, unreliable and not needed for the response, so it goes to the queue.
- Rule: a listener that keeps **the response correct** runs sync. A listener that's a **notification or integration** gets queued.

---

### Q4. A listener throws. What happens to the order?
**Level:** 🟡 Mid

**Strong answer:**
- **Sync listener (after commit):** the order is already committed, but the exception becomes a 500 response. The client may think the order failed and retry. An Idempotency-Key makes that safe. Keep sync listeners trivial.
- **Queued listener:** the order and response are unaffected. The job retries (`$tries`, `backoff`), then lands in `failed_jobs` and `failed()` is called.

---

### Q5. The listener uses `$event->order->user`. Why `loadMissing('user', 'items')`?
**Level:** 🟡 Mid

**Strong answer:**
- A queued listener receives the event **serialized**. `SerializesModels` stores the model id and re-queries it on the worker. Relations that were loaded get re-loaded, but `user` wasn't loaded.
- This app enables `Model::preventLazyLoading()` outside production, so an implicit `->user` would **throw** instead of silently running an extra query (see [n-plus-one.md](../performance/n-plus-one.md)). `loadMissing` is explicit and only queries what's absent.
