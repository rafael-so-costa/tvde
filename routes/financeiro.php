<?php

use App\Http\Controllers\FinanceiroSemanalController;
use Illuminate\Support\Facades\Route;

Route::prefix('financeiro')
    ->middleware(\App\Http\Middleware\EnsureFinanceiroSemanalReady::class)
    ->group(function (): void {

    Route::get(
        '/motoristas',
        [FinanceiroSemanalController::class, 'motoristas']
    )->middleware('permission:financeiro,visualizar');

    Route::middleware('permission:financeiro,visualizar')
        ->group(function (): void {
            Route::get(
                '/semanas',
                [FinanceiroSemanalController::class, 'semanas']
            );

            Route::get(
                '/rubricas',
                [FinanceiroSemanalController::class, 'rubricas']
            );

            Route::get(
                '/semanas/{semanaId}/itens',
                [FinanceiroSemanalController::class, 'itens']
            )->whereUuid('semanaId');

            Route::get(
                '/semanas/{semanaId}/resumo',
                [FinanceiroSemanalController::class, 'resumo']
            )->whereUuid('semanaId');
        });

    Route::middleware('permission:financeiro,configurar')
        ->group(function (): void {
            Route::post(
                '/semanas',
                [FinanceiroSemanalController::class, 'criarSemana']
            );

            Route::post(
                '/rubricas/inicializar',
                [FinanceiroSemanalController::class, 'inicializarRubricas']
            );

            Route::post(
                '/rubricas',
                [FinanceiroSemanalController::class, 'criarRubrica']
            );

            Route::post(
                '/semanas/{semanaId}/itens',
                [FinanceiroSemanalController::class, 'criarItem']
            )->whereUuid('semanaId');

            Route::patch(
                '/itens/{itemId}',
                [FinanceiroSemanalController::class, 'corrigirItem']
            )->whereUuid('itemId');
        });
});
