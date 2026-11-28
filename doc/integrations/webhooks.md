# Webhook Handling — Interview Questions

**Feature:** `POST /api/webhooks/payments`, called by the payment provider.

1. **Verify** `X-Signature: t=<unix>,v1=<HMAC-SHA256("t.rawBody", secret)>`, with a 5-minute window and a constant-time compare.
2. **Deduplicate:** insert into `webhook_events` with unique `(provider, event_id)`. A redelivery → 200 "Event already received."
3. **Acknowledge fast, process later:** queue `ProcessPaymentWebhook` on the `webhooks` queue. It has 5 tries and a backoff of 10 s / 1 min / 5 min / 15 min.

**Code under discussion:** [WebhookSignature](../../app/Webhooks/WebhookSignature.php), [PaymentWebhookController](../../app/Http/Controllers/Api/PaymentWebhookController.php), [ProcessPaymentWebhook](../../app/Jobs/ProcessPaymentWebhook.php), [PaymentService::markSucceeded/markFailed](../../app/Services/PaymentService.php)

**Tests:**
- [WebhookTest](../../tests/Feature/WebhookTest.php): bad, missing, old and tampered signatures; redelivery processed once; a late "failed" can't overwrite "succeeded"; the endpoint only queues.
- [WebhookSignatureTest](../../tests/Unit/WebhookSignatureTest.php)

```bash
# Send a signed fake event yourself (PAYMENT_DRIVER=fake). PI = provider_payment_id from /pay
SECRET=$(grep ^PAYMENT_WEBHOOK_SECRET .env | cut -d= -f2)
BODY='{"id":"evt_'$(date +%s)'","type":"payment.succeeded","data":{"payment_id":"'$PI'"}}'
TS=$(date +%s); SIG=$(printf '%s' "$TS.$BODY" | openssl dgst -sha256 -hmac "$SECRET" | awk '{print $2}')
curl -X POST $BASE/api/webhooks/payments -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "X-Signature: t=$TS,v1=$SIG" -d "$BODY"
php artisan queue:work --queue=webhooks,default --stop-when-empty   # process it → order becomes "paid"
```

> Verified end to end on this machine: a real HTTP server, MySQL and the database queue. The order went `placed → paid`, and `PaymentReceivedNotification` was queued and sent.

---

### Q1. Anyone on the internet can POST to this URL. How do you know the provider sent it?
**Level:** 🟡 Mid

**Strong answer:**
- An **HMAC signature** with a shared secret. Only someone who knows the secret can compute `HMAC(t.body)`.
- It must be computed over the **raw body bytes** (`$request->getContent()`). Re-encoding the parsed JSON changes whitespace and key order, so the signature never matches.
- Compare with `hash_equals`, which is constant-time, so the comparison doesn't leak how many leading characters matched.
- Failures → 401 and **nothing is stored**.

**Red flags:** IP allowlisting only, a secret in the URL query string, or `==` comparison.

---

### Q2. An attacker captures one genuine webhook and replays it a thousand times. What stops them?
**Level:** 🔴 Senior

**Strong answer:**
- The **timestamp is inside the signed string**. Requests older than 5 minutes fail (`test_bad_missing_or_old_signatures_are_rejected`), and changing `t` breaks the signature.
- Inside the window, the **unique `(provider, event_id)`** row turns any replay into a no-op 200.
- Business logic is also idempotent: `markSucceeded` ignores a payment that's already succeeded.

---

### Q3. Why return 200 for a duplicate instead of 409?
**Level:** 🟡 Mid

**Strong answer:**
- Providers deliver **at least once**, and anything other than 2xx means "retry". A 409 for a duplicate would make the provider keep retrying an event we already have, for days, and possibly disable the endpoint.
- "I already have it" is a success from the provider's point of view.

---

### Q4. Why queue the processing instead of doing it in the request?
**Level:** 🔴 Senior

**Strong answer:**
- Providers time out after a few seconds and retry. Slow processing (sending mail, locking rows) leads to duplicate deliveries and a growing backlog.
- Once the event is stored, **we** own the retries: `$tries = 5` plus backoff, `failed()` logging, and the job visible in `failed_jobs` for `queue:retry`. The raw payload stays in `webhook_events` for replays and audits.
- `dispatch(...)->afterCommit()` means the job never runs before the event row is committed.
- It runs on a dedicated `webhooks` queue, so a backlog of emails can't delay payment confirmation.

---

### Q5. `payment.failed` arrives AFTER `payment.succeeded`. What happens?
**Level:** 🔴 Senior

**Strong answer:**
- Webhooks have **no ordering guarantee**. `markFailed()` only changes a payment that is still `pending`. A late failure for a succeeded payment is ignored (`test_a_late_failed_event_does_not_overwrite_success`).
- In general, model statuses as a **state machine with allowed transitions** (pending→succeeded, pending→failed). Never "set status = whatever the event says".
- For extra safety, re-fetch the object from the provider API and act on its current state instead of the event body.

---

### Q6. You rotate the webhook secret. How do you avoid downtime?
**Level:** 🔴 Senior

**Strong answer:**
- During rotation the provider signs with **both** secrets, so the header has two `v1=` values. `WebhookSignature::verify` accepts any matching `v1`.
- On our side, accept the old and new secrets for the overlap window, then remove the old one.
