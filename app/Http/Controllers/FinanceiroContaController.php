<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Models\FinanceiroConta;
use App\Services\FinanceiroContaService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class FinanceiroContaController extends Controller
{
    public function __construct(
        private TenantContext $contexto,
        private FinanceiroContaService $service
    ) {}

    private function somente(Request $request, array $permitidos): void
    {
        if (array_diff(array_keys($request->all()), $permitidos) !== []) {
            throw ValidationException::withMessages([
                'campos' => 'Existem campos não autorizados.',
            ]);
        }
    }

    private function dados(FinanceiroConta $conta): array
    {
        return $conta->only([
            'id', 'empresa_id', 'nome', 'tipo', 'moeda', 'saldo_inicial', 'ativo',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->somente($request, ['empresa_id']);
        $v = $request->validate(['empresa_id' => ['sometimes', 'required', 'uuid']]);

        return response()->json(['data' => array_map(
            fn (FinanceiroConta $c): array => $this->dados($c) + [
                'tem_pagamentos' => (bool) $c->pagamentos_exists,
            ],
            $this->service->listar($this->contexto->requireId(), $v['empresa_id'] ?? null)
        )]);
    }

    public function empresas(Request $request): JsonResponse
    {
        $this->somente($request, []);

        return response()->json(['data' => Empresa::query()
            ->where('tenant_id', $this->contexto->requireId())
            ->orderBy('nome_empresa')->orderBy('id')
            ->get(['id', 'nome_empresa', 'ativo'])
            ->map(fn (Empresa $e): array => $e->only(['id', 'nome_empresa', 'ativo']))
            ->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $conta = $this->service->criar($this->contexto->requireId(), $request->all());

        return response()->json(['data' => $this->dados($conta)], 201);
    }

    public function update(Request $request, string $contaId): JsonResponse
    {
        $conta = $this->service->atualizar($this->contexto->requireId(), $contaId, $request->all());

        return response()->json(['data' => $this->dados($conta)]);
    }
}
