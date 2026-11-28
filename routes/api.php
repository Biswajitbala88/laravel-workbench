<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductPriceController;
use App\Http\Controllers\Api\ProductStockController;
use App\Http\Controllers\Api\ReportController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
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

Route::middleware('auth:sanctum')->group(function () use ($productId) {
    Route::apiResource('products', ProductController::class)->except(['index', 'show'])->where($productId);

    // Optimistic (version check) and atomic (relative delta) stock updates.
    Route::put('products/{product}/stock', [ProductStockController::class, 'set'])->where($productId)->name('products.stock.set');
    Route::post('products/{product}/stock/adjust', [ProductStockController::class, 'adjust'])->where($productId)->name('products.stock.adjust');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('orders', OrderController::class)->only(['index', 'show'])->where(['order' => '[0-9]+']);
    // Idempotency-Key header makes "place order" safe to retry after a timeout.
    Route::post('orders', [OrderController::class, 'store'])->middleware('idempotent')->name('orders.store');
    Route::get('reports/top-products', [ReportController::class, 'topProducts'])->name('reports.top-products');
    Route::post('orders/{order}/pay', [PaymentController::class, 'store'])->whereNumber('order')
        ->middleware('idempotent')->name('orders.pay');
    Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->whereNumber('order')->name('orders.cancel');
});
