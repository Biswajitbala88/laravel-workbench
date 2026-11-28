# Laravel API — Senior Interview Question Bank

Situation-based interview questions built on **this codebase**: a Laravel 13 API with Sanctum token auth, password reset and product CRUD.
Every question starts from something real in the code, so you can open the file and point to the line during an interview.

## How each question is structured

| Part | What it is |
|---|---|
| **Level** | 🟢 Junior · 🟡 Mid · 🔴 Senior: the level at which a candidate is expected to answer well |
| **Interviewer** | The question, framed as a real situation |
| **Strong answer** | What a good candidate says |
| **Follow-up** | Where the interviewer pushes next |
| **Red flags** | Answers that lose points |

## Question bank

| Topic | File | Qs | Focus |
|---|---|---|---|
| Registration | [auth/registration.md](auth/registration.md) | 7 | Validation, hashing, mass assignment, enumeration |
| Login & tokens | [auth/login-logout.md](auth/login-logout.md) | 9 | Sanctum internals, token lifecycle, timing attacks, brute force |
| Password reset | [auth/forgot-reset-password.md](auth/forgot-reset-password.md) | 8 | Reset flow design, token security, side channels |
| Product CRUD | [products/product-crud.md](products/product-crud.md) | 10 | Authorization, money, pagination, race conditions, route binding |
| API errors | [error-handling/api-errors.md](error-handling/api-errors.md) | 7 | Status semantics, exception rendering, debug leaks |
| Testing | [testing/api-testing.md](testing/api-testing.md) | 6 | Feature tests, fakes, test isolation |

## How to use it

- **As a candidate:** read only the *Interviewer* line and answer out loud first. Then compare with *Strong answer*, and practise the follow-ups.
- **As an interviewer:** pick 2–3 questions per topic, mixing levels. The follow-ups separate mid from senior candidates more than the first question does.
- **Hands-on round:** give the candidate this repo and ask them to fix one of the 🔴 "real issue in this repo" questions live.

## Real issues in this repo that the questions refer to

These exist in the code today on purpose, as material for discussion. Each one is marked **Real issue in this repo** in the files.

1. Login responds faster for unknown emails, which leaks whether an email exists through timing ([login-logout.md Q6](auth/login-logout.md#q6-the-login-endpoint-leaks-which-emails-exist--without-saying-so)).
2. The reset email is sent synchronously, so forgot-password has a timing leak too ([forgot-reset-password.md Q5](auth/forgot-reset-password.md#q5-the-forgot-password-message-is-identical--is-enumeration-really-solved)).
3. All guest auth routes share one rate-limit bucket ([login-logout.md Q7](auth/login-logout.md#q7-design-brute-force-protection-for-login)).
4. Sanctum tokens never expire ([login-logout.md Q5](auth/login-logout.md#q5-a-laptop-is-stolen--whats-the-blast-radius)).
5. Any logged-in user can edit or delete any product ([product-crud.md Q2](products/product-crud.md#q2-a-customer-just-deleted-your-whole-catalogue)).
6. `/api/products/1abc` returns product 1 on MySQL ([product-crud.md Q8](products/product-crud.md#q8-apiproducts1abc-returns-product-1--explain)).
7. Response shapes differ between endpoints ([api-errors.md Q6](error-handling/api-errors.md#q6-the-frontend-team-says-your-api-is-inconsistent)).
