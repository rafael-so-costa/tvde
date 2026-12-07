<?php

namespace App\Http\Controllers;

use App\Services\FinanceiroExtratoService;
use App\Services\TenantContext;
use App\Support\FinanceiroXlsx;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class FinanceiroExtratoController extends Controller
{
    public function exportar(
        Request $request,
        string $semanaId,
        string $formato,
        TenantContext $contexto,
        FinanceiroExtratoService $service
    ): Response {
        $r = $service->dados(
            $contexto->requireId(),
            $semanaId,
            $request->user(),
            $formato
        );

        $bytes = $formato==='xlsx'
            ? FinanceiroXlsx::gerar($r['folhas'])
            : $service->pdf($r['folhas']);

        return response($bytes,200,[
            'Content-Type'=>$formato==='xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'application/pdf',

            'Content-Disposition'=>
                'attachment; filename="'
                .$r['nome'].'.'.$formato.'"',

            'Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff',
        ]);
    }
}