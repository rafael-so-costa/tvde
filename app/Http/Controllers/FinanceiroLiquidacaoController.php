<?php

namespace App\Http\Controllers;

use App\Services\{FinanceiroLiquidacaoService, TenantContext};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\ValidationException;

final class FinanceiroLiquidacaoController extends Controller
{
    public function __construct(
        private TenantContext $contexto,
        private FinanceiroLiquidacaoService $service
    ) {}

    public function show(Request $request, string $obrigacaoId): JsonResponse
    {
        if ($request->all() !== []) {
            throw ValidationException::withMessages([
                'campos' => 'Existem campos não autorizados.',
            ]);
        }

        return response()->json(['data' => $this->service->consultar(
            $this->contexto->requireId(),
            $obrigacaoId,
            $request->user()
        )]);
    }

    public function store(Request $request, string $obrigacaoId): JsonResponse
    {
        return response()->json(['data' => $this->service->registar(
            $this->contexto->requireId(),
            $obrigacaoId,
            $request->user(),
            $request->all()
        )]);
    }
}
