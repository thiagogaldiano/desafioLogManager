<?php

declare(strict_types=1);

use App\Presentation\Http\PaymentOperations;
use App\Presentation\Http\VerifyOperationsToken;
use Illuminate\Support\Facades\Route;

Route::prefix('internal/operations/payments')->middleware(VerifyOperationsToken::class)
    ->where(['orderId' => '[A-Za-z0-9._:-]{1,128}'])->group(function (): void {
        Route::get('/', [PaymentOperations::class, 'index']);
        Route::get('{orderId}', [PaymentOperations::class, 'show']);
        Route::post('{orderId}/reconcile', [PaymentOperations::class, 'reconcile']);
    });
