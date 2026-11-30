<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FailedJobController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductImportController;
use App\Http\Controllers\Api\ProductPriceController;
use App\Http\Controllers\Api\ProductStockController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SalesExportController;
use App\Http\Controllers\Api\TokenController;
use App\Support\TokenAbility;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);

        // Scoped tokens. tokens:manage is never grantable, so only a full ('*')
        // login token gets here: a scoped token can't mint a broader one.
        Route::middleware(TokenAbility::TokensManage->middleware())->group(function () {
            Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
            Route::post('/tokens', [TokenController::class, 'store'])->middleware('throttle:10,1')->name('tokens.store');
            Route::delete('/tokens/{token}', [TokenController::class, 'destroy'])->whereNumber('token')->name('tokens.destroy');
        });
    });
});

// Only numeric IDs match, so "/api/products/1abc" can't resolve to product 1 on MySQL.
$productId = ['product' => '[0-9]+'];

Route::apiResource('products', ProductController::class)->only(['index', 'show'])->where($productId);
// Third-party API: price converted with live exchange rates.
Route::get('products/{product}/price', ProductPriceController::class)->where($productId)
    ->middleware('throttle:60,1')->name('products.price');

// Provider → us. No user auth: the HMAC signature authenticates the sender.
Route::post('webhooks/payments', PaymentWebhookController::class)->middleware('throttle:120,1')->name('webhooks.payments');

// No bearer token: the temporary signed URL is the credential (403 if tampered with or expired).
Route::get('reports/sales-exports/{salesExport}/download', [SalesExportController::class, 'download'])
    ->whereNumber('salesExport')->middleware(['signed', 'throttle:30,1'])->name('reports.sales-exports.download');

Route::middleware(['auth:sanctum', TokenAbility::ProductsWrite->middleware()])->group(function () use ($productId) {
    Route::apiResource('products', ProductController::class)->except(['index', 'show'])->where($productId);

    // Optimistic (version check) and atomic (relative delta) stock updates.
    Route::put('products/{product}/stock', [ProductStockController::class, 'set'])->where($productId)->name('products.stock.set');
    Route::post('products/{product}/stock/adjust', [ProductStockController::class, 'adjust'])->where($productId)->name('products.stock.adjust');

    // Job batching: CSV validated in the request, rows created by a batch of queued chunk jobs.
    Route::post('products/imports', [ProductImportController::class, 'store'])->middleware('throttle:5,1')->name('products.imports.store');
    Route::get('products/imports/{productImport}', [ProductImportController::class, 'show'])->whereNumber('productImport')->name('products.imports.show');
    Route::delete('products/imports/{productImport}', [ProductImportController::class, 'destroy'])->whereNumber('productImport')->name('products.imports.destroy');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::middleware(TokenAbility::OrdersRead->middleware())->group(function () {
        Route::apiResource('orders', OrderController::class)->only(['index', 'show'])->where(['order' => '[0-9]+']);
    });

    Route::middleware(TokenAbility::OrdersWrite->middleware())->group(function () {
        // Idempotency-Key header makes "place order" safe to retry after a timeout.
        Route::post('orders', [OrderController::class, 'store'])->middleware('idempotent')->name('orders.store');
        Route::post('orders/{order}/pay', [PaymentController::class, 'store'])->whereNumber('order')
            ->middleware('idempotent')->name('orders.pay');
        Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->whereNumber('order')->name('orders.cancel');
    });

    Route::middleware(TokenAbility::ReportsRead->middleware())->group(function () {
        Route::get('reports/top-products', [ReportController::class, 'topProducts'])->name('reports.top-products');

        // Queued export: 202 + Location now, CSV later.
        Route::post('reports/sales-exports', [SalesExportController::class, 'store'])->middleware('throttle:5,1')->name('reports.sales-exports.store');
        Route::get('reports/sales-exports/{salesExport}', [SalesExportController::class, 'show'])->whereNumber('salesExport')->name('reports.sales-exports.show');
    });

    // Failed queue jobs: inspect, retry, discard.
    Route::middleware(TokenAbility::QueuesManage->middleware())->prefix('admin')->group(function () {
        Route::get('failed-jobs', [FailedJobController::class, 'index'])->name('admin.failed-jobs.index');
        Route::post('failed-jobs/{failedJob}/retry', [FailedJobController::class, 'retry'])->whereUuid('failedJob')->name('admin.failed-jobs.retry');
        Route::delete('failed-jobs/{failedJob}', [FailedJobController::class, 'destroy'])->whereUuid('failedJob')->name('admin.failed-jobs.destroy');
    });
});
