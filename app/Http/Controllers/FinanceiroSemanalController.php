<?php

namespace App\Http\Controllers;

use App\Services\FinanceiroSemanalOperacaoService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class FinanceiroSemanalController extends Controller
{
    public function __construct(
        private TenantContext $contexto,
        private FinanceiroSemanalOperacaoService $service
    ) {}

    public function semanas(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'ano' => [
                'nullable',
                'integer',
                'between:2000,2100',
            ],
        ]);

        $ano = (int) (
            $dados['ano'] ??
            now('Europe/Lisbon')->isoWeekYear()
        );

        return response()->json([
            'data' => $this->service->semanas(
                $this->tenantId(),
                $ano
            ),
        ]);
    }

    public function criarSemana(Request $request): JsonResponse
    {
        $this->somente($request, ['data']);

        $dados = $request->validate([
            'data' => ['required', 'date_format:Y-m-d'],
        ]);

        $semana = $this->service->criarSemana(
            $this->tenantId(),
            $dados['data']
        );

        return response()->json([
            'data' => $semana,
        ], 201);
    }

    public function rubricas(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'natureza' => [
                'nullable',
                Rule::in(['credito', 'desconto']),
            ],
        ]);

        return response()->json([
            'data' => $this->service->rubricas(
                $this->tenantId(),
                $dados['natureza'] ?? null
            ),
        ]);
    }

    public function inicializarRubricas(
        Request $request
    ): JsonResponse {
        $this->somente($request, []);

        $quantidade = $this->service->inicializarRubricas(
            $this->tenantId()
        );

        return response()->json([
            'criadas' => $quantidade,
        ]);
    }

    public function criarRubrica(
        Request $request
    ): JsonResponse {
        $this->somente($request, [
            'codigo',
            'nome',
            'natureza',
            'ordem',
        ]);

        $dados = $request->validate([
            'codigo' => [
                'required',
                'string',
                'regex:/^[a-z][a-z0-9_]{1,62}$/D',
            ],
            'nome' => [
                'required',
                'string',
                'max:120',
            ],
            'natureza' => [
                'required',
                Rule::in(['credito', 'desconto']),
            ],
            'ordem' => [
                'sometimes',
                'integer',
                'between:0,9999',
            ],
        ]);

        $rubrica = $this->service->criarRubrica(
            $this->tenantId(),
            $dados
        );

        return response()->json([
            'data' => $rubrica,
        ], 201);
    }

    public function atualizarRubrica(
        Request $request,
        string $rubricaId
    ): JsonResponse {
        $this->somente($request, [
            'nome',
            'ordem',
            'ativo',
        ]);

        $dados = $request->validate([
            'nome' => [
                'sometimes',
                'required',
                'string',
                'max:120',
            ],
            'ordem' => [
                'sometimes',
                'required',
                'integer',
                'between:0,9999',
            ],
            'ativo' => [
                'sometimes',
                'required',
                'boolean',
            ],
        ]);

        if (array_key_exists('nome', $dados)) {
            $dados['nome'] = trim($dados['nome']);

            if ($dados['nome'] === '') {
                throw ValidationException::withMessages([
                    'nome' => 'Indique a designacao da rubrica.',
                ]);
            }
        }

        return response()->json([
            'data' => $this->service->atualizarRubrica(
                $this->tenantId(),
                $rubricaId,
                $dados
            ),
        ]);
    }

    public function itens(
        Request $request,
        string $semanaId
    ): JsonResponse {
        $dados = $request->validate([
            'motorista_id' => ['nullable', 'uuid'],
            'rubrica_id' => ['nullable', 'uuid'],
        ]);

        return response()->json(
            $this->service->itens(
                $this->tenantId(),
                $semanaId,
                $dados['rubrica_id'] ?? null,
                $dados['motorista_id'] ?? null
            )
        );
    }

    public function resumo(string $semanaId): JsonResponse
    {
        return response()->json(
            $this->service->resumo(
                $this->tenantId(),
                $semanaId
            )
        );
    }

    public function criarItem(
        Request $request,
        string $semanaId
    ): JsonResponse {
        $this->somente($request, [
            'motorista_id',
            'rubrica_id',
            'valor',
            'descricao',
            'detalhes',
            'data_referencia',
            'chave_idempotencia',
            'regularizacao',
        ]);

        $dados = $request->validate([
            'motorista_id' => [
                'required',
                'uuid',
            ],
            'rubrica_id' => [
                'required',
                'uuid',
            ],
            'valor' => [
                'required',
                'string',
                'regex:/^\d{1,13}(?:\.\d{1,2})?$/D',
            ],
            'descricao' => ['sometimes', 'nullable', 'string', 'max:255'],
            ...$this->regrasDetalhes(),
            'data_referencia' => [
                'required',
                'date_format:Y-m-d',
            ],
            'regularizacao' => [
                'sometimes', 'required',
                'array:data_origem,motivo',
                'required_array_keys:data_origem,motivo',
            ],
            'regularizacao.data_origem' => [
                'required_with:regularizacao',
                'date_format:Y-m-d',
            ],
            'regularizacao.motivo' => [
                'required_with:regularizacao',
                'string',
                'max:2000',
            ],
            'chave_idempotencia' => [
                'sometimes',
                'string',
                'min:8',
                'max:120',
                'regex:/^[a-zA-Z0-9._:-]+$/D',
            ],
        ]);

        $resultado = $this->service->criarItem(
            $this->tenantId(),
            $semanaId,
            $dados,
            $request->user()?->id
        );

        return response()->json(
            ['data' => $resultado['item']],
            $resultado['criado'] ? 201 : 200
        );
    }

    public function corrigirItem(
        Request $request,
        string $itemId
    ): JsonResponse {
        $this->somente($request, [
            'valor',
            'descricao',
            'detalhes',
            'data_referencia',
        ]);

        if ($request->all() === []) {
            throw ValidationException::withMessages([
                'item' =>
                    'Informe pelo menos um campo para corrigir.',
            ]);
        }

        $dados = $request->validate([
            'valor' => [
                'sometimes',
                'required',
                'string',
                'regex:/^\d{1,13}(?:\.\d{1,2})?$/D',
            ],
            'descricao' => ['sometimes', 'nullable', 'string', 'max:255'],
            ...$this->regrasDetalhes(),
            'data_referencia' => [
                'sometimes',
                'required',
                'date_format:Y-m-d',
            ],
        ]);

        $item = $this->service->corrigirItem(
            $this->tenantId(),
            $itemId,
            $dados,
            $request->user()?->id
        );

        return response()->json([
            'data' => $item,
        ]);
    }

    public function motoristas(): JsonResponse
    {
        $motoristas = \App\Models\Motorista::query()
            ->where('tenant_id', $this->tenantId())
            ->orderBy('nome_completo')
            ->get([
                'id',
                'nome_completo',
                'ativo',
            ]);

        return response()->json([
            'data' => $motoristas,
        ]);
    }

    private function regrasDetalhes(): array
    {
        return [
            'detalhes' => ['sometimes', 'nullable', 'array:observacoes,referencia_documental,prestacao'],
            'detalhes.observacoes' => ['nullable', 'string', 'max:2000'],
            'detalhes.referencia_documental' => ['nullable', 'string', 'max:120'],
            'detalhes.prestacao' => ['nullable', 'array:numero,quantidade,valor_total', 'required_array_keys:numero,quantidade,valor_total'],
            'detalhes.prestacao.numero' => ['required_with:detalhes.prestacao', 'integer', 'min:1', 'max:2147483647'],
            'detalhes.prestacao.quantidade' => ['required_with:detalhes.prestacao', 'integer', 'min:1', 'max:2147483647'],
            'detalhes.prestacao.valor_total' => ['required_with:detalhes.prestacao', 'string', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/D'],
        ];
    }

    public function alterarConferencia(
        Request $request,
        string $semanaId
    ): JsonResponse {
        $this->somente($request, ['acao', 'motivo']);

        $dados = $request->validate([
            'acao' => ['required', Rule::in(['iniciar', 'devolver', 'validar', 'fechar', 'reverter_validacao'])],
            'motivo' => ['nullable', 'required_if:acao,devolver,reverter_validacao', 'string', 'max:2000'],
        ]);

        return response()->json([
            'data' => $this->service->alterarConferencia(
                $this->tenantId(),
                $semanaId,
                $dados['acao'],
                $dados['motivo'] ?? null,
                $request->user()?->id
            ),
        ]);
    }

    public function historicoSemana(string $semanaId): JsonResponse
    {
        return response()->json([
            'data' => $this->service->historicoSemana(
                $this->tenantId(),
                $semanaId
            ),
        ]);
    }

    public function anularItem(
        Request $request,
        string $itemId
    ): JsonResponse {
        $this->somente($request, ['motivo']);

        $dados = $request->validate([
            'motivo' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'data' => $this->service->anularItem(
                $this->tenantId(),
                $itemId,
                $dados['motivo'],
                $request->user()?->id
            ),
        ]);
    }

    private function tenantId(): string
    {
        return $this->contexto->requireId();
    }

    private function somente(
        Request $request,
        array $permitidos
    ): void {
        $extras = array_diff(
            array_keys($request->all()),
            $permitidos
        );

        if ($extras !== []) {
            throw ValidationException::withMessages([
                'campos' =>
                    'O pedido contem campos nao permitidos.',
            ]);
        }
    }
}