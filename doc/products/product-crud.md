# Product CRUD — Situation-Based Q&A

| Method | URL | Auth |
|---|---|---|
| GET | `/api/products` | Public |
| GET | `/api/products/{id}` | Public |
| POST | `/api/products` | Bearer token |
| PUT / PATCH | `/api/products/{id}` | Bearer token |
| DELETE | `/api/products/{id}` | Bearer token |

**Code:** [ProductController](../../app/Http/Controllers/Api/ProductController.php), [StoreProductRequest](../../app/Http/Requests/Product/StoreProductRequest.php), [UpdateProductRequest](../../app/Http/Requests/Product/UpdateProductRequest.php), [Product model](../../app/Models/Product.php)

**Fields:** `name` (required, max 255), `description` (optional), `price` (required, 0 – 99,999,999.99), `stock` (optional integer ≥ 0, defaults to 0)

---

### 1. A visitor browses the shop without logging in

**Situation:** A guest opens the product listing.

**Question:** Can they see products?

**Answer:** Yes. `index` and `show` are public. Only create, update and delete need a token.

---

### 2. A guest tries to add a product

**Situation:** `POST /api/products` with no `Authorization` header.

**Question:** What happens?

**Answer:** `401` with `{"message":"Unauthenticated."}`. Nothing is saved.

---

### 3. Any logged-in customer can delete products

**Situation:** A normal registered user calls `DELETE /api/products/5` and it works.

**Question:** Is that a bug?

**Answer:** It's a **current limitation**, not a bug. Right now "logged in" is the only check: there are no roles or ownership. Before going live, restrict writes to admins. For example, add an `is_admin` column and a `ProductPolicy`, or a Gate checked in the request's `authorize()` method (which currently returns `true`).

---

### 4. The shop has 5,000 products — does the list return all of them?

**Situation:** The frontend calls `GET /api/products`.

**Question:** How much data comes back?

**Answer:** It's paginated: **15 per page** by default, newest first. Use `?page=2` and `?per_page=50`. `per_page` is capped between 1 and 100, so `?per_page=1000` returns 100. The response includes `total`, `last_page`, `next_page_url`, etc. for building pagination controls.

---

### 5. A customer searches for "laptop"

**Situation:** `GET /api/products?search=laptop`.

**Question:** What does it match?

**Answer:** Products whose **name** contains "laptop" (`LIKE %laptop%`). It's case-insensitive on MySQL with the default collation. It does **not** search `description`. `search` can be combined with `page` and `per_page`, and the pagination links keep the search term.

---

### 6. The price comes back as a string

**Situation:** You sent `"price": 999.5` and got back `"price": "999.50"`.

**Question:** Why a string?

**Answer:** The model casts `price` as `decimal:2`. Laravel returns decimals as strings so no precision is lost (floats can't represent money exactly). On the frontend, format it for display, or parse it only when you need to calculate. `stock` is cast to `integer`, so it comes back as a number.

---

### 7. The admin only wants to change the price

**Situation:** `PUT /api/products/1` with only `{"price": 899.99}`.

**Question:** Will name and stock be wiped?

**Answer:** No. Update rules use `sometimes`, so only the fields you send are validated and changed. `PUT` and `PATCH` behave the same. An empty body returns `200` and changes nothing.

**Follow-up:** Can you clear the name by sending `"name": ""`?
No. If `name` is sent, it must be a non-empty string, so you get a `422`. `description` *can* be cleared with `"description": null`.

---

### 8. Someone sets stock to -5 or price to -10

**Situation:** A buggy admin form sends negative numbers.

**Question:** Are they saved?

**Answer:** No. Both have `min:0`, so you get a `422` with errors on `price` and/or `stock`.

---

### 9. The app requests a product that was deleted

**Situation:** `GET /api/products/42`, but product 42 is gone, or the ID is just wrong (even `/api/products/abc`).

**Question:** What does the client get?

**Answer:** A clean `404`:

```json
{ "success": false, "message": "Product not found." }
```

The same response comes back for `PUT` and `DELETE` on a missing product. See [api-errors.md](../error-handling/api-errors.md).

---

### 10. The admin double-clicks "Delete"

**Situation:** Two `DELETE /api/products/7` requests in a row.

**Question:** What do they return?

**Answer:** The first gets `200` `{"message":"Product deleted successfully."}`. The second gets `404` "Product not found." because the row is already gone. Treat a `404` on delete as "already deleted".

---

### 11. A deleted product needs to be restored

**Situation:** Someone deleted a product by mistake.

**Question:** Can it be recovered?

**Answer:** Not through the API. Deletes are **permanent** (no soft deletes). If you need an undo, add a `softDeletes()` column and the `SoftDeletes` trait to the model; then deleted rows are only hidden, and can be restored.

---

### 12. Two customers buy the last item at the same time

**Situation:** Stock is 1 and two purchase requests arrive together.

**Question:** Does the API prevent overselling?

**Answer:** There's no purchase logic yet (`PurchaseController` is empty), and `stock` is just a field that admins edit by hand. When you build purchasing, decrease stock **inside the database**, e.g. `Product::whereKey($id)->where('stock', '>', 0)->decrement('stock')`, and check the number of affected rows. Don't read the stock, subtract in PHP, and save it back: two requests doing that at once can both succeed.

---

## curl

```bash
# List (public)
curl "http://localhost:8000/api/products?per_page=15&search=laptop" -H "Accept: application/json"

# Show (public)
curl http://localhost:8000/api/products/1 -H "Accept: application/json"

# Create
curl -X POST http://localhost:8000/api/products \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -d '{"name":"Laptop","description":"14 inch, 16GB RAM","price":999.99,"stock":10}'

# Update (partial)
curl -X PUT http://localhost:8000/api/products/1 \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -d '{"price":899.99,"stock":8}'

# Delete
curl -X DELETE http://localhost:8000/api/products/1 \
  -H "Accept: application/json" -H "Authorization: Bearer YOUR_TOKEN"
```
