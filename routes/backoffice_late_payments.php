<?php

use App\Http\Controllers\BackofficeLatePaymentController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    'super_admin',
])
    ->prefix('backoffice/faturacao/pagamentos-tardios')
    ->group(function (): void {
        Route::get(
            '/',
            [BackofficeLatePaymentController::class, 'index']
        );

        Route::get(
            '/{id}',
            [BackofficeLatePaymentController::class, 'show']
        )->whereUuid('id');

        Route::post(
            '/{id}/acao',
            [BackofficeLatePaymentController::class, 'action']
        )
            ->whereUuid('id')
            ->middleware('throttle:10,1');
    });