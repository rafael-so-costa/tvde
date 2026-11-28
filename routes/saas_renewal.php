<?php

use App\Http\Controllers\SaasRenewalController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    'tenant',
])
    ->prefix('saas/renovacao')
    ->group(function (): void {
        Route::get(
            '/',
            [SaasRenewalController::class, 'show']
        );

        Route::post(
            '/referencia',
            [SaasRenewalController::class, 'issue']
        )->middleware('throttle:10,1');

        Route::post(
            '/cupao/cotacao',
            [SaasRenewalController::class, 'couponQuote']
        )->middleware('throttle:10,1');

        Route::post(
            '/cupao/ativar',
            [SaasRenewalController::class, 'couponActivate']
        )->middleware('throttle:10,1');
    });