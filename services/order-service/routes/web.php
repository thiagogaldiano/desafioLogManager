<?php

declare(strict_types=1);

use App\Presentation\Http\Operations\OperatorSession;
use App\Presentation\Http\Operations\OrderActions;
use App\Presentation\Http\Operations\OrderOperations;
use App\Presentation\Http\Operations\PaymentOperations;
use App\Presentation\Http\Operations\StoreOperations;
use Illuminate\Support\Facades\Route;

Route::get('/', static fn () => response()->file(public_path('dashboard/index.html')))->name('login');

Route::prefix('api/operations')->group(function (): void {
    Route::get('session', [OperatorSession::class, 'show']);
    Route::post('login', [OperatorSession::class, 'login'])->middleware('throttle:30,1');

    Route::middleware('auth')->where(['orderId' => '[A-Za-z0-9._:-]{1,128}'])->group(function (): void {
        Route::post('logout', [OperatorSession::class, 'logout']);
        Route::get('stores', [StoreOperations::class, 'index']);
        Route::post('stores', [StoreOperations::class, 'create']);
        Route::get('orders', [OrderOperations::class, 'index']);
        Route::post('orders', [OrderActions::class, 'create']);
        Route::post('orders/events', [OrderOperations::class, 'submit']);
        Route::get('orders/{orderId}', [OrderOperations::class, 'show']);
        Route::post('orders/{orderId}/status', [OrderActions::class, 'changeStatus']);
        Route::get('payments', [PaymentOperations::class, 'index']);
        Route::get('payments/{orderId}', [PaymentOperations::class, 'show']);
        Route::post('payments/{orderId}/reconcile', [PaymentOperations::class, 'reconcile']);
    });
});
