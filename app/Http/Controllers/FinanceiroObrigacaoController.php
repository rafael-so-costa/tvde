<?php

namespace App\Http\Controllers;

use App\Services\FinanceiroObrigacaoService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class FinanceiroObrigacaoController extends Controller
{
    public function __construct(
        private TenantContext $contexto,
        private FinanceiroObrigacaoService $service
    ) {}

    private function somente(Request $request, array $permitidos): void
    {
        if (array_diff(array_keys($request->all()), $permitidos) !== []) {
            throw ValidationException::withMessages([
                'campos' => 'Existem campos não autorizados.',
            ]);
        }
    }

    public function show(Request $request, string $semanaId): JsonResponse
    {
        $this->somente($request, []);

        return response()->json(['data' => $this->service->preparar(
            $this->contexto->requireId(),
            $semanaId,
            $request->user()
        )]);
    }

    public function store(Request $request, string $semanaId): JsonResponse
    {
        $this->somente($request, ['plano_sha256']);

        $v = $request->validate([
            'plano_sha256' => [
                'required',
                'string',
                'regex:/^[a-f0-9]{64}$/D',
            ],
        ]);

        return response()->json(['data' => $this->service->gerar(
            $this->contexto->requireId(),
            $semanaId,
            $request->user(),
            $v['plano_sha256']
        )]);
    }
}
