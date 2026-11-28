# SMS & Email Notifications — Interview Questions

**Feature:**

| Notification | Channels | Sent when | Queued |
|---|---|---|---|
| `OrderPlacedNotification` | mail + SMS if the user has a `phone` | `OrderPlaced` (after commit) | through the queued listener `SendOrderConfirmation` |
| `PaymentReceivedNotification` | mail + SMS | webhook job marks the payment succeeded | `ShouldQueue` (one job **per channel**), `afterCommit` |

- **SMS** goes through a custom [SmsChannel](../../app/Notifications/Channels/SmsChannel.php) and the `SmsSender` interface:
  - `SMS_DRIVER=log` writes to `storage/logs/laravel.log`
  - `SMS_DRIVER=twilio` calls Twilio's Messages API
- **Email** uses Laravel's mailer (`MAIL_MAILER=log` in dev).
- **Phone numbers** are optional at registration and validated as E.164 (`+919876543210`).

**Tests:** [NotificationTest](../../tests/Feature/NotificationTest.php):
- channels depend on the phone
- the SMS reaches the sender and fits in 160 chars
- the Twilio request shape
- phone validation

```bash
curl -X POST $BASE/api/auth/register -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"name":"Asha","email":"asha@example.com","phone":"+919876543210","password":"secret123","password_confirmation":"secret123"}'
php artisan queue:work --stop-when-empty && tail -n 20 storage/logs/laravel.log   # see the "SMS" log line + mail
```

---

### Q1. How does a custom channel plug into Laravel notifications?
**Level:** 🟡 Mid

**Strong answer:**
- `via()` returns `SmsChannel::class`. Laravel resolves it from the container, so its `SmsSender` dependency is injected, and calls `send($notifiable, $notification)`.
- The channel asks the notifiable for its address with `routeNotificationFor('sms')` (`User::routeNotificationForSms()` → `phone`) and the notification for content with `toSms()`.
- The driver (log or Twilio) is chosen in `IntegrationServiceProvider`. Tests swap it with `$this->app->instance(SmsSender::class, ...)`.

---

### Q2. Why queue notifications, and why per channel?
**Level:** 🟡 Mid → 🔴 Senior

**Strong answer:**
- SMTP and SMS APIs are slow (100 ms – several seconds) and fail sometimes. The customer shouldn't wait for them, and an outage shouldn't fail the order.
- A queued notification becomes **one job per channel**. If SMS fails, only the SMS job is retried, so the customer doesn't get the email twice.
- `$tries = 3`, `$backoff = [30, 120]`. `TwilioSmsSender` calls `->throw()`, so a failure raises and the job retries.

---

### Q3. What does `afterCommit()` protect against here?
**Level:** 🔴 Senior

**Strong answer:**
- `PaymentReceivedNotification` is created right after the transaction that marks the payment succeeded. With `afterCommit`, the job is only pushed once that commit happens. A worker can't pick it up and read the **old** state, and a rolled-back payment never sends "payment received".
- It's the same idea as `ShouldDispatchAfterCommit` on events ([events-listeners.md](../architecture/events-listeners.md)).

---

### Q4. Production concerns for SMS specifically?
**Level:** 🔴 Senior

**Strong answer:**
- **Cost and segments:** over 160 GSM-7 characters (or 70 with emoji/Unicode) means multiple billed segments. The test asserts the message length.
- **Validation:** store E.164 so the provider doesn't reject it. Verify ownership with an OTP before trusting the number.
- **Abuse:** SMS pumping fraud (bots registering premium numbers). Rate-limit sends per user and per destination prefix.
- **Compliance:** opt-out (STOP), quiet hours, and regional sender-id rules (India DLT templates).
- Never log full message bodies containing OTPs.
