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
            '/mistos-pendentes',
            [
                BackofficeLatePaymentController::class,
                'mixedQueue'
            ]
        )->middleware('throttle:30,1,fp-mixed-queue:');

        Route::post(
            '/mistos/{id}/cancelar-preparacao',
            [
                BackofficeLatePaymentController::class,
                'cancelPreparedMixed'
            ]
        )
            ->whereUuid('id')
            ->middleware('throttle:6,1,fp-mixed-cancel-admin:');


        Route::post(
            '/mistos/{id}/encerrar',
            [
                BackofficeLatePaymentController::class,
                'closeIssuedMixed'
            ]
        )
            ->whereUuid('id')
            ->middleware('throttle:6,1,fp-mixed-close:');


        Route::post(
            '/mistos/{id}/recuperar-sem-referencia',
            [
                BackofficeLatePaymentController::class,
                'recoverMissingMixed'
            ]
        )
            ->whereUuid('id')
            ->middleware('throttle:6,1,fp-mixed-recovery:');

        Route::get(
            '/',
            [BackofficeLatePaymentController::class, 'index']
        );

        Route::get(
            '/{id}',
            [BackofficeLatePaymentController::class, 'show']
        )->whereUuid('id');

        Route::get(
            '/antecipacoes-pendentes',
            [BackofficeLatePaymentController::class, 'advances']
        )->middleware('throttle:30,1');

        Route::post(
            '/antecipacoes/{id}/encerrar',
            [BackofficeLatePaymentController::class, 'closeAdvance']
        )
            ->whereUuid('id')
            ->middleware('throttle:6,1');

        Route::post(
            '/antecipacoes/{id}/recuperar-sem-referencia',
            [
                BackofficeLatePaymentController::class,
                'recoverMissingAdvance'
            ]
        )
            ->whereUuid('id')
            ->middleware('throttle:6,1');

        Route::post(
            '/antecipacoes/{id}/recuperar',
            [BackofficeLatePaymentController::class, 'recoverAdvance']
        )
            ->whereUuid('id')
            ->middleware('throttle:6,1');

        Route::post(
            '/antecipacoes/{id}/verificar',
            [BackofficeLatePaymentController::class, 'inspectAdvance']
        )
            ->whereUuid('id')
            ->middleware('throttle:6,1');

        Route::post(
            '/{id}/verificar',
            [BackofficeLatePaymentController::class, 'verify']
        )
            ->whereUuid('id')
            ->middleware('throttle:6,1');

        Route::get(
            '/creditos/{tenantId}',
            [
                \App\Http\Controllers\SaasCreditWalletController::class,
                'backoffice'
            ]
        )
            ->whereUuid('tenantId')
            ->middleware(
                'throttle:30,1,fp-credit-wallet-admin:'
            );

        Route::post(
            '/{id}/atribuir-credito',
            [
                \App\Http\Controllers\BackofficeSaasCreditController::class,
                'store'
            ]
        )
            ->whereUuid('id')
            ->middleware('throttle:6,1');

        Route::post(
            '/{id}/acao',
            [BackofficeLatePaymentController::class, 'action']
        )
            ->whereUuid('id')
            ->middleware('throttle:10,1');
    });