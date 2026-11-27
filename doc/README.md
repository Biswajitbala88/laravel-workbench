# Laravel Workbench — Situation-Based Q&A

Feature-wise notes written as real situations you will hit while building, testing or supporting this API.
Every answer reflects how the code in this repo behaves today.

| Feature | File | Endpoints |
|---|---|---|
| Registration | [auth/registration.md](auth/registration.md) | `POST /api/auth/register` |
| Login, session & logout | [auth/login-logout.md](auth/login-logout.md) | `POST /api/auth/login`, `GET /api/auth/me`, `POST /api/auth/logout` |
| Forgot & reset password | [auth/forgot-reset-password.md](auth/forgot-reset-password.md) | `POST /api/auth/forgot-password`, `POST /api/auth/reset-password` |
| Product CRUD | [products/product-crud.md](products/product-crud.md) | `GET/POST /api/products`, `GET/PUT/PATCH/DELETE /api/products/{id}` |
| API errors | [error-handling/api-errors.md](error-handling/api-errors.md) | All `/api/*` routes |

## Quick facts

- Auth uses **Laravel Sanctum Bearer tokens** (`Authorization: Bearer <token>`).
- Always send `Accept: application/json` (see [api-errors.md](error-handling/api-errors.md#5-a-request-without-accept-applicationjson-hits-a-protected-route)).
- Guest auth endpoints (register, login, forgot, reset) share **one limit of 6 requests per minute per IP**.
- Code: [AuthController](../app/Http/Controllers/Api/AuthController.php), [ProductController](../app/Http/Controllers/Api/ProductController.php), [routes/api.php](../routes/api.php), [bootstrap/app.php](../bootstrap/app.php).
- Tests: `php artisan test`.
