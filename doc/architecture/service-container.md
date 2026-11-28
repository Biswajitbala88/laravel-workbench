# Service Container & Dependency Injection — Interview Questions

**Feature:** `ProductController` asks for a `ProductRepository` **interface** in its constructor. The container decides which object it gets. By default that's a `CachedProductRepository` wrapping an `EloquentProductRepository`.

**Code under discussion:**
- [ProductController](../../app/Http/Controllers/Api/ProductController.php)
- [RepositoryServiceProvider](../../app/Providers/RepositoryServiceProvider.php)
- [ProductCache](../../app/Services/ProductCache.php), which gets `Illuminate\Contracts\Cache\Repository` injected

**Tests:** [ArchitectureTest](../../tests/Feature/ArchitectureTest.php). It checks the binding and the singleton, then swaps in a fake repository and shows the controller doesn't notice.

```php
public function __construct(private readonly ProductRepository $products) {}   // controller

$this->app->singleton(ProductRepository::class, fn ($app) => new CachedProductRepository(
    $app->make(EloquentProductRepository::class),   // concrete class: auto-wired, no binding needed
    $app->make(ProductCache::class),
));
```

---

### Q1. Nobody calls `new ProductController(...)`. How does it get its repository?
**Level:** 🟢 Junior → 🟡 Mid

**Strong answer:**
- The router asks the container for the controller. The container reads the constructor with **reflection**, sees `ProductRepository $products`, and resolves that parameter. It does this recursively for every dependency.
- **Concrete classes** (`EloquentProductRepository`, `ProductCache`) are **auto-wired** without any binding.
- An **interface** can't be instantiated, so it needs a binding (`bind`/`singleton`) that says which implementation to use. Without one you get `BindingResolutionException: Target [ProductRepository] is not instantiable`.

---

### Q2. `bind` vs `singleton` vs `scoped` vs `instance`. Which did we use and why?
**Level:** 🟡 Mid

**Strong answer:**
- `bind`: a new object on every `make()`.
- `singleton`: one object for the lifetime of the application container. Used here, because the repository is stateless and there's no point building it twice.
- `scoped`: one per request/job. It is **reset between requests under Octane or queue workers**. Use it for anything holding per-request state (current tenant, current user).
- `instance`: register an object that already exists. Tests use it to swap in a fake.

**Follow-up:** *"Danger of `singleton` under Octane?"* The app boots once and serves thousands of requests. A singleton that captures the request or user in its constructor leaks it to the next request. Use `scoped`, or resolve per call.

---

### Q3. Why depend on an interface at all? "We'll never switch away from Eloquent."
**Level:** 🔴 Senior

**Strong answer:**
- It's not mainly about swapping databases. It gives you a **seam**:
  - **Decoration:** caching was added with zero changes to the controller or the Eloquent repository.
  - **Tests:** `$this->app->instance(ProductRepository::class, $fake)` replaces storage in one line. `ArchitectureTest` does it.
  - The controller states its needs in domain terms ("paginate, findOrFail") instead of being coupled to query builder calls.
- The honest counterpoint: an interface with exactly one implementation and no decorator is ceremony. In this repo the decorator is what justifies it.

**Red flags:** An interface for every class "because SOLID", or the opposite: `app()` / `resolve()` calls everywhere (a service locator), which hides dependencies.

---

### Q4. Facades vs injection: `Cache::remember()` or an injected `Cache` contract?
**Level:** 🔴 Senior

**Strong answer:**
- A facade is a static proxy to a container binding (`Cache` → `cache` → `CacheManager`). It's convenient and fakeable (`Cache::shouldReceive`).
- Injecting `Illuminate\Contracts\Cache\Repository` (as `ProductCache` does) makes the dependency **visible in the constructor**. The class is then testable without booting Laravel, and you can't hide 10 dependencies inside method bodies.
- Rule of thumb: facades in controllers and glue code are fine; domain services take contracts.

---

### Q5. Contextual binding: two classes need different implementations of the same interface.
**Level:** 🔴 Senior

**Strong answer:**
```php
$this->app->when(ReportController::class)
    ->needs(ProductRepository::class)
    ->give(EloquentProductRepository::class);   // reports must not see cached (stale) data
```
- Other tools: tagged bindings (`tag` / `tagged`) to inject "all payment gateways", and `extend()` to decorate a binding someone else registered.
