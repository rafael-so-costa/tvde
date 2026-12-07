<?php

namespace App\Http\Controllers;

use App\Services\FinanceiroImputacaoContextoService;
use App\Services\FinanceiroImputacaoService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class FinanceiroImputacaoController extends Controller
{
    public function __construct(
        private TenantContext $contexto,
        private FinanceiroImputacaoContextoService $consulta,
        private FinanceiroImputacaoService $service
    ) {}

    private function somente(Request $request, array $permitidos): void
    {
        if (array_diff(array_keys($request->all()), $permitidos) !== []) {
            throw ValidationException::withMessages(['campos' => 'Existem campos não autorizados.']);
        }
    }

    public function show(Request $request, string $itemId): JsonResponse
    {
        $this->somente($request, []);
        return response()->json(['data' => $this->consulta->consultar(
            $this->contexto->requireId(), $itemId, $request->user()
        )]);
    }

    public function update(Request $request, string $itemId): JsonResponse
    {
        $this->somente($request, ['empresa_id', 'motivo']);
        $v = $request->validate([
            'empresa_id' => ['required', 'uuid'],
            'motivo' => ['required', 'string', 'max:2000'],
        ]);
        $r = $this->service->atribuir($this->contexto->requireId(), $itemId, $v['empresa_id'], $v['motivo'], $request->user());
        return response()->json(['data' => [
            'id' => $r->id, 'empresa_id' => $r->empresa_id, 'motivo' => $r->motivo,
        ]]);
    }
}
