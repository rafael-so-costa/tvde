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
                '/semanas/{semanaId}/historico',
                [FinanceiroSemanalController::class, 'historicoSemana']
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

            Route::patch(
                '/rubricas/{rubricaId}',
                [FinanceiroSemanalController::class, 'atualizarRubrica']
            )->whereUuid('rubricaId');

            Route::post(
                '/semanas/{semanaId}/itens',
                [FinanceiroSemanalController::class, 'criarItem']
            )->whereUuid('semanaId');

            Route::post(
                '/semanas/{semanaId}/conferencia',
                [FinanceiroSemanalController::class, 'alterarConferencia']
            )->whereUuid('semanaId');

            Route::post(
                '/itens/{itemId}/anular',
                [FinanceiroSemanalController::class, 'anularItem']
            )->whereUuid('itemId');

            Route::patch(
                '/itens/{itemId}',
                [FinanceiroSemanalController::class, 'corrigirItem']
            )->whereUuid('itemId');
        });

    Route::get('/contas', [\App\Http\Controllers\FinanceiroContaController::class, 'index'])
        ->middleware('permission:financeiro,visualizar');

    Route::get('/contas/empresas', [\App\Http\Controllers\FinanceiroContaController::class, 'empresas'])
        ->middleware('permission:financeiro,visualizar');

    Route::post('/contas', [\App\Http\Controllers\FinanceiroContaController::class, 'store'])
        ->middleware('permission:financeiro,configurar');

    Route::patch('/contas/{contaId}', [\App\Http\Controllers\FinanceiroContaController::class, 'update'])
        ->whereUuid('contaId')->middleware('permission:financeiro,configurar');

    Route::get('/itens/{itemId}/imputacao', [\App\Http\Controllers\FinanceiroImputacaoController::class, 'show'])
        ->whereUuid('itemId')->middleware('permission:financeiro,visualizar');

    Route::patch('/itens/{itemId}/imputacao', [\App\Http\Controllers\FinanceiroImputacaoController::class, 'update'])
        ->whereUuid('itemId')->middleware('permission:financeiro,configurar');

    Route::get(
        '/semanas/{semanaId}/obrigacoes',
        [\App\Http\Controllers\FinanceiroObrigacaoController::class, 'show']
    )->whereUuid('semanaId')
        ->middleware('permission:financeiro,visualizar');

    Route::post(
        '/semanas/{semanaId}/obrigacoes',
        [\App\Http\Controllers\FinanceiroObrigacaoController::class, 'store']
    )->whereUuid('semanaId')
        ->middleware('permission:financeiro,configurar');
    Route::get('/obrigacoes/{obrigacaoId}/liquidacao', [\App\Http\Controllers\FinanceiroLiquidacaoController::class, 'show'])
        ->whereUuid('obrigacaoId')->middleware('permission:financeiro,visualizar');

    Route::post('/obrigacoes/{obrigacaoId}/liquidacao', [\App\Http\Controllers\FinanceiroLiquidacaoController::class, 'store'])
        ->whereUuid('obrigacaoId')->middleware('permission:financeiro,configurar');
    Route::get('/obrigacoes/{obrigacaoId}/pagamentos/{pagamentoId}/comprovativo', [\App\Http\Controllers\FinanceiroComprovativoController::class, 'show'])
        ->whereUuid('obrigacaoId')->whereUuid('pagamentoId')
        ->middleware('permission:financeiro,visualizar');

    Route::post('/obrigacoes/{obrigacaoId}/pagamentos/{pagamentoId}/comprovativo', [\App\Http\Controllers\FinanceiroComprovativoController::class, 'store'])
        ->whereUuid('obrigacaoId')->whereUuid('pagamentoId')
        ->middleware('permission:financeiro,configurar');

    Route::get('/obrigacoes/{obrigacaoId}/pagamentos/{pagamentoId}/comprovativo/ficheiro', [\App\Http\Controllers\FinanceiroComprovativoController::class, 'download'])
        ->whereUuid('obrigacaoId')->whereUuid('pagamentoId')
        ->middleware('permission:financeiro,visualizar');
});


Route::get(
    '/financeiro/semanas/{semanaId}/exportar/{formato}',
    [\App\Http\Controllers\FinanceiroExtratoController::class, 'exportar']
)
    ->middleware([
        \App\Http\Middleware\EnsureFinanceiroSemanalReady::class,
        'permission:financeiro,visualizar',
    ])
    ->whereUuid('semanaId')
    ->whereIn('formato',['xlsx','pdf'])
    ->middleware('throttle:20,1');
