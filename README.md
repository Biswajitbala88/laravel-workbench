# Laravel Workbench

A hands-on Laravel playground for exploring, implementing, and testing real-world backend engineering concepts and solutions.

## 🎯 About

Laravel Workbench is a practical learning and experimentation project focused on solving real-world backend development challenges using Laravel, PHP, and MySQL.

The goal is to go beyond basic CRUD operations and understand how production-ready Laravel applications work, including database optimization, concurrency handling, application architecture, performance, and scalability.

## 🚀 Topics & Experiments

### Database & Concurrency
- [x] Database Transactions
- [x] Row-Level Locking (`lockForUpdate`)
- [x] Race Conditions
- [x] Deadlock Prevention & Handling
- [x] Optimistic vs Pessimistic Locking
- [x] Atomic Database Operations
- [x] Idempotency & Duplicate Request Prevention

### Laravel Architecture
- [x] Service Container & Dependency Injection
- [x] Service Providers
- [x] Repository Pattern
- [x] Service Layer Pattern
- [x] Events & Listeners
- [x] Middleware & Request Lifecycle

### Performance & Optimization
- [x] N+1 Query Problem
- [x] Eager Loading & Lazy Loading
- [x] Database Indexing
- [x] Query Optimization
- [x] Laravel Caching
- [x] API Pagination

### Queues & Background Processing
- [x] Laravel Queues
- [x] Job Batching
- [x] Job Retries & Failure Handling
- [x] Queue Workers
- [x] Scheduled Tasks

### API Development & Security
- [x] RESTful API Best Practices
- [x] Laravel Sanctum Authentication
- [x] API Rate Limiting
- [x] Request Validation
- [x] API Resource Transformation
- [x] Secure API Development

### Real-World Integrations
- [x] Payment Gateway Integration
- [x] SMS & Email Notifications
- [x] Third-Party API Integration
- [x] Webhook Handling

### Testing & Deployment
- [x] Feature Testing
- [ ] Unit Testing
- [ ] Database Testing
- [ ] Laravel Deployment
- [ ] CI/CD with GitHub Actions

## 🛠️ Tech Stack

- PHP
- Laravel
- MySQL
- REST APIs
- Git & GitHub

## ⚙️ Installation

Clone the repository:

```bash
git clone https://github.com/YOUR_USERNAME/laravel-workbench.git
```

Navigate to the project:

```bash
cd laravel-workbench
```

Install dependencies:

```bash
composer install
```

Create environment configuration:

```bash
cp .env.example .env
```

Generate application key:

```bash
php artisan key:generate
```

Configure your database credentials in `.env`.

Run migrations:

```bash
php artisan migrate
```

Start the development server:

```bash
php artisan serve
```

Application URL:

```text
http://127.0.0.1:8000
```

Run a queue worker (exports, imports, webhooks and notifications are queued):

```bash
php artisan queue:work --queue=webhooks,default,exports,imports --tries=3 --timeout=60
```

Queues are listed in priority order. `--timeout` (60 s) must stay below the
connection's `retry_after` (90 s), or another worker may pick up a job that is
still running. Restart workers after each deploy with `php artisan queue:restart`.

Run the scheduler (expires unpaid orders, prunes tokens, idempotency keys, exports, batches and failed jobs):

```bash
php artisan schedule:work          # local
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1   # production cron
```

## 📂 Project Structure

```text
laravel-workbench/
├── app/
│   ├── Http/
│   ├── Models/
│   └── Services/
├── database/
│   ├── migrations/
│   ├── factories/
│   └── seeders/
├── routes/
│   ├── api.php
│   └── web.php
├── tests/
│   ├── Feature/
│   └── Unit/
├── config/
├── resources/
├── README.md
└── composer.json
```

## 📚 Learning Approach

Each experiment follows a practical approach:

1. **Problem:** Understand a real-world backend problem.
2. **Analysis:** Identify why the problem occurs.
3. **Solution:** Implement the solution using Laravel.
4. **Testing:** Test different scenarios, including edge cases.
5. **Documentation:** Record the implementation and important learnings.

## 🎯 Goal

Build a strong understanding of Laravel internals, database behavior, backend architecture, and production-level problem-solving through practical implementation.

---

**Status:** 🚧 Actively Learning & Experimenting

**Purpose:** Learn by building. Understand by solving. Improve by experimenting.
