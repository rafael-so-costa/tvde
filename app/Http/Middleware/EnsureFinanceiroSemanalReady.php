<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

final class EnsureFinanceiroSemanalReady
{
    public function handle(Request $request, Closure $next): Response
    {
        $required = [
            '2026_11_22_230001_create_financeiro_tenant_tables',
            '2026_11_22_230002_create_financeiro_semanal_tables',
            '2026_11_23_220001_create_financeiro_item_eventos_table',
            '2026_12_01_230001_add_detalhes_to_financeiro_itens',
        ];

        if (!Schema::hasTable('migrations') ||
            (int) DB::table('migrations')
                ->whereIn('migration', $required)
                ->distinct()->count('migration') !== count($required)) {

            return response()->json([
                'message' => 'O Financeiro Semanal ainda não está disponível.',
            ], 503);
        }

        return $next($request);
    }
}
