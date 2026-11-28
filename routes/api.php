<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProductController;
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

Route::middleware('auth:sanctum')->group(function () use ($productId) {
    Route::apiResource('products', ProductController::class)->except(['index', 'show'])->where($productId);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('orders', OrderController::class)->only(['index', 'store', 'show'])->where(['order' => '[0-9]+']);
    Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->whereNumber('order')->name('orders.cancel');
});
