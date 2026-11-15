<?php

use App\Http\Controllers\SaasInitialCheckoutController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    'tenant',
])
    ->prefix('saas')
    ->group(function (): void {
        Route::get(
            '/checkout',
            [SaasInitialCheckoutController::class, 'show']
        );

        Route::post(
            '/checkout',
            [SaasInitialCheckoutController::class, 'prepare']
        )->middleware('throttle:10,1');
    });