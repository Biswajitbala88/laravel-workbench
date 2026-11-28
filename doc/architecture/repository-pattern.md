# Repository Pattern — Interview Questions

**Feature:** `ProductRepository` (interface), `EloquentProductRepository` (queries) and `CachedProductRepository` (a decorator that adds caching). `ProductController::index` and `show` go through the repository.

**Code under discussion:** [Contracts/ProductRepository](../../app/Repositories/Contracts/ProductRepository.php), [EloquentProductRepository](../../app/Repositories/EloquentProductRepository.php), [CachedProductRepository](../../app/Repositories/CachedProductRepository.php)

---

### Q1. Eloquent already is a data-access layer. Why add a repository?
**Level:** 🔴 Senior

**Strong answer:**
- Often you shouldn't. A repository that re-exposes `find`, `where` and `create` one-to-one is just another layer to maintain. It still leaks Eloquent models, so you can't really swap storage.
- It pays off when:
  - **Queries are reused and named** (`paginate($search, $perPage)` instead of the same `when()->latest()->paginate()` copied into three controllers).
  - **You want to decorate storage** (caching, metrics, read replicas) without touching callers. That's the reason in this repo.
  - **Tests** need to replace storage entirely.
- Being pragmatic is part of the answer: only reads that benefit go through it. Writes stay on Eloquent with observers.

**Red flags:** "Repositories let us switch from MySQL to MongoDB." Nobody does that, and the interface returns Eloquent models anyway.

---

### Q2. Why is caching a decorator instead of `if (cache)...` inside the Eloquent repository?
**Level:** 🔴 Senior

**Strong answer:**
- **Single responsibility:** `EloquentProductRepository` only knows SQL, and `CachedProductRepository` only knows caching.
- Caching can be removed or swapped in **one line** in the provider.
- Each piece can be tested on its own: the decorator with a fake inner repository, the Eloquent repository with a real DB.
- Reports that must not see stale data can get the undecorated repository through contextual binding.

---

### Q3. Why does `show` take `int $product` instead of route-model binding `Product $product`?
**Level:** 🟡 Mid

**Strong answer:**
- Implicit binding runs `SELECT * FROM products WHERE id = ?` **before** the controller runs, so the cache could never save that query.
- With `int`, the controller asks the repository, which can answer from the cache. `ArchitectureTest` asserts **0 queries** on the second read.
- 404s still work: `findOrFail` throws `ModelNotFoundException` → "Product not found."
- The route `where('[0-9]+')` constraint still guards the parameter.

---

### Q4. What breaks if a repository returns query builders instead of results?
**Level:** 🔴 Senior

**Strong answer:**
- Callers start chaining `->where()` on it, the query logic spreads back into controllers, and the decorator can't cache a builder.
- Repository methods should return **results** (a model, collection or paginator) or throw. That is the contract that makes decoration possible.
