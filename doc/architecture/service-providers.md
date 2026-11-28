# Service Providers — Interview Questions

**Feature:** [RepositoryServiceProvider](../../app/Providers/RepositoryServiceProvider.php) is a **deferred** provider that binds `ProductRepository`. [AppServiceProvider](../../app/Providers/AppServiceProvider.php) does boot-time configuration: rate limiters, the reset-URL builder, resource wrapping and lazy-loading protection. Both are listed in [bootstrap/providers.php](../../bootstrap/providers.php).

### Measured in this repo

| Kernel | `RepositoryServiceProvider` loaded after boot? |
|---|---|
| HTTP | **No**. It loads on the first `make(ProductRepository::class)`. |
| Console (artisan, tests) | **Yes**. The console kernel calls `loadDeferredProviders()` at bootstrap. |

---

### Q1. `register()` vs `boot()`. What goes where?
**Level:** 🟢 Junior → 🟡 Mid

**Strong answer:**
- **`register()`**: only bind things into the container. It runs for every provider **before any boot**, so another provider's services may not exist yet. Don't resolve services here.
- **`boot()`**: runs after **all** providers have registered, so everything is available. Use it to configure: `RateLimiter::for`, `ResetPassword::createUrlUsing`, `Model::preventLazyLoading`, macros, observers, routes.

**Red flags:** Calling `Cache::get()` or `config()`-dependent services inside `register()`, then being surprised by "Class cache does not exist" or by order-dependent bugs.

---

### Q2. What does making a provider deferred buy you, and why did the test have to change?
**Level:** 🔴 Senior: real issue in this repo

**Strong answer:**
- A deferred provider (`implements DeferrableProvider` + `provides()`) is recorded in `bootstrap/cache/services.php`. Laravel **doesn't call `register()`** until something asks for one of the services in `provides()`. HTTP requests that never touch products skip it.
- The first test asserted `getDeferredServices()` still had the binding, and it failed. Reason: **the console kernel loads all deferred providers at bootstrap**, and PHPUnit boots through the console kernel. Laziness only exists on the HTTP kernel; we verified it with a script (table above).
- Lesson: deferring only helps providers that do **nothing but bindings**. A deferred provider's `boot()` side effects (event listeners, routes) won't happen until something resolves it. That's a classic bug when people defer the wrong provider.

---

### Q3. Your provider changed, but production still behaves as before. Why?
**Level:** 🔴 Senior

**Strong answer:**
- The provider **manifest** is cached in `bootstrap/cache/services.php`. Laravel recompiles it when the provider list changes, but a deploy that copies a stale `bootstrap/cache` can keep the old one.
- `config:cache`, `route:cache` and `event:cache` have the same "deploy forgot to rebuild" failure. The deploy script runs `php artisan optimize` (all caches) after code is in place. See [deployment.md](../deployment/deployment.md).

---

### Q4. Where would you register a third-party SDK client, such as Stripe?
**Level:** 🟡 Mid

**Strong answer:**
- Register it in a provider's `register()` as a singleton, built from config (`config('services.stripe.secret')`, never `env()` directly, because `env()` returns null after `config:cache`).
- Bind it behind your own interface (`PaymentGateway`), so tests can use a fake and the vendor stays swappable. This repo does that for payments ([payment-gateway.md](../integrations/payment-gateway.md)).
