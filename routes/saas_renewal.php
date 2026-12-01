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

        Route::get(
            '/historico',
            [\App\Http\Controllers\TenantSubscriptionController::class, 'show']
        );

        Route::get(
            '/historico/creditos',
            [
                \App\Http\Controllers\SaasCreditWalletController::class,
                'tenant'
            ]
        )->middleware(
            'throttle:30,1,fp-credit-wallet-tenant:'
        );

        Route::get(
            '/historico/extrato',
            [\App\Http\Controllers\TenantSubscriptionDocumentsController::class, 'statement']
        )->middleware('throttle:10,1');

        Route::get(
            '/historico/{charge}/comprovativo',
            [\App\Http\Controllers\TenantSubscriptionDocumentsController::class, 'receipt']
        )->whereUuid('charge')->middleware('throttle:20,1');

        Route::post(
            '/antecipacao/cotacao',
            \App\Http\Controllers\TenantAdvanceQuoteController::class
        )->middleware('throttle:10,1');

        Route::post(
            '/antecipacao/referencia',
            \App\Http\Controllers\TenantAdvancePaymentController::class
        )->middleware('throttle:10,1');

        Route::post(
            '/referencia',
            [SaasRenewalController::class, 'issue']
        )->middleware('throttle:10,1');

        Route::post(
            '/credito/cotacao',
            [
                \App\Http\Controllers\TenantCreditRenewalController::class,
                'quote'
            ]
        )->middleware(
            'throttle:10,1,fp-credit-quote:'
        );

        Route::post(
            '/credito/confirmar',
            [
                \App\Http\Controllers\TenantCreditRenewalController::class,
                'confirm'
            ]
        )->middleware(
            'throttle:6,1,fp-credit-confirm:'
        );

        Route::get(
            '/credito/misto/estado',
            [
                \App\Http\Controllers\TenantCreditRenewalController::class,
                'partialStatus'
            ]
        )->middleware('throttle:30,1,fp-mixed-status:');

        Route::post(
            '/credito/misto/cotacao',
            [
                \App\Http\Controllers\TenantCreditRenewalController::class,
                'partialQuote'
            ]
        )->middleware('throttle:10,1,fp-mixed-quote:');

        Route::post(
            '/credito/misto/confirmar',
            [
                \App\Http\Controllers\TenantCreditRenewalController::class,
                'partialConfirm'
            ]
        )->middleware('throttle:6,1,fp-mixed-confirm:');

        Route::post(
            '/credito/misto/cancelar',
            [
                \App\Http\Controllers\TenantCreditRenewalController::class,
                'partialCancel'
            ]
        )->middleware('throttle:6,1,fp-mixed-cancel:');

        Route::post(
            '/cupao/cotacao',
            [SaasRenewalController::class, 'couponQuote']
        )->middleware('throttle:10,1');

        Route::post(
            '/cupao/ativar',
            [SaasRenewalController::class, 'couponActivate']
        )->middleware('throttle:10,1');
    });