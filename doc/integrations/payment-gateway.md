# Payment Gateway Integration — Interview Questions

**Feature:** `POST /api/orders/{id}/pay` starts a payment and returns a `client_secret`. The frontend uses it to complete payment with the provider. The order becomes `paid` **only when the signed webhook arrives** ([webhooks.md](webhooks.md)).

| Driver (`PAYMENT_DRIVER`) | What it does |
|---|---|
| `fake` (default) | No network. A deterministic `pi_fake_...` id per idempotency key. |
| `stripe` | `POST https://api.stripe.com/v1/payment_intents` with the `Idempotency-Key` header, timeouts, and retries on 5xx and 429 only |

**Code under discussion:**
- [PaymentGateway](../../app/Payments/PaymentGateway.php) interface
- [StripePaymentGateway](../../app/Payments/StripePaymentGateway.php), [FakePaymentGateway](../../app/Payments/FakePaymentGateway.php)
- [PaymentService](../../app/Services/PaymentService.php)
- [IntegrationServiceProvider](../../app/Providers/IntegrationServiceProvider.php)

**Tests:** [PaymentTest](../../tests/Feature/PaymentTest.php). They cover:
- reusing the pending payment
- 409 for cancelled orders
- Stripe getting cents plus the idempotency key
- an outage → 502, then a retry reuses the payment
- 4xx not retried

```bash
curl -X POST $BASE/api/orders/$ORDER/pay -H "Accept: application/json" -H "Authorization: Bearer $TOKEN" \
  -H "Idempotency-Key: $(uuidgen)"
# 201 {"message":"Payment started...","data":{"payment":{"status":"pending","provider_payment_id":"pi_fake_..."},"client_secret":"..."}}
```

---

### Q1. Why doesn't `/pay` mark the order as paid when the gateway call returns 200?
**Level:** 🟡 Mid

**Strong answer:**
- Creating an intent only means the provider is ready to take money. The customer still has to enter the card, pass 3-D Secure, and so on. That happens **between the browser and the provider**, not through our API.
- The source of truth is the provider's **signed webhook** (`payment.succeeded`).
- Never trust the client saying "it's paid": a user can call your "confirm" endpoint without paying.

---

### Q2. Walk me through `PaymentService::start()`. Why two phases?
**Level:** 🔴 Senior

**Strong answer:**
- **Phase 1, inside a short transaction with the order row locked:**
  - the order must be `placed` (else 409)
  - reuse an existing `pending` payment, or create one
  - the lock means two concurrent `/pay` calls can't create two payments
- **Phase 2, after commit:** call the provider.
  - **Never hold a DB lock or transaction across an HTTP call.** A provider that takes 10 s would block every request touching that order for 10 s, and burn a connection.
- If phase 2 fails (timeout), the pending payment remains. A retry goes back to phase 1, finds it, and calls the provider again with the **same idempotency key**.

---

### Q3. Our HTTP call to Stripe timed out. Did the customer get charged twice when we retried?
**Level:** 🔴 Senior

**Strong answer:**
- A timeout is ambiguous: Stripe may have created the intent. The `Idempotency-Key: payment-{id}` header makes Stripe return the **original** result for the same key, so retries are safe. The key comes from our payment row, so it's stable across retries and across processes.
- The retry policy is deliberately narrow:
  - connection errors, 5xx and 429 → retry with backoff (200 ms, 400 ms)
  - **4xx → never**, because the request itself is wrong (`test_stripe_4xx_is_not_retried` asserts exactly 1 request)
- When everything fails, the client gets **502 Bad Gateway + Retry-After**. An upstream failure is not our 500, and nothing about the order changed.

**Red flags:** Retrying payment calls without an idempotency key, or retrying 402/400 responses.

---

### Q4. Money: why does the gateway get `2500` and not `25.00`?
**Level:** 🟡 Mid

**Strong answer:**
- Payment APIs take the **smallest currency unit** as an integer: cents for USD. Floats can't represent 0.1 exactly.
- The amount comes from the **server-side order total**, never from the request. The client can't choose the price.
- Watch out for zero-decimal currencies (JPY: 2500 means ¥2500) and three-decimal ones (KWD). Production code needs a per-currency exponent table.

---

### Q5. The payment succeeds, but the order was cancelled one second earlier. What now?
**Level:** 🔴 Senior: real edge case handled in this repo

**Strong answer:**
- `markSucceeded()` locks the payment and the order. It only moves the order to `paid` if it's still `placed`. Otherwise it records the payment as succeeded and logs **"refund needed"**. Money was taken, so it must be accounted for, never silently ignored.
- In production that log would be a refund job or an alert.
- The reverse case is blocked: a `paid` order can't be cancelled through the cancel endpoint (409). That would need a refund flow.
