<?php

namespace App\Services;

use App\Models\FinanceiroApuramento;
use App\Models\FinanceiroItem;
use App\Models\FinanceiroRubrica;
use App\Models\FinanceiroSemana;
use App\Models\Motorista;
use App\Models\Tenant;
use App\Support\FinanceiroRubricaCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FinanceiroSemanalOperacaoService
{
    public function criarSemana(string $tenantId, string $data): FinanceiroSemana
    {
        $periodo = app(FinanceiroSemanaService::class)->periodo($data);

        return DB::transaction(function () use ($tenantId, $periodo): FinanceiroSemana {
            Tenant::query()
                ->whereKey($tenantId)
                ->lockForUpdate()
                ->firstOrFail();

            $existente = FinanceiroSemana::query()
                ->doTenant($tenantId)
                ->where('ano_iso', $periodo['ano_iso'])
                ->where('numero_semana', $periodo['numero_semana'])
                ->first();

            if ($existente) {
                return $existente;
            }

            $semana = new FinanceiroSemana($periodo);
            $semana->tenant_id = $tenantId;
            $semana->save();

            return $semana;
        });
    }

    public function inicializarRubricas(string $tenantId): int
    {
        return DB::transaction(function () use ($tenantId): int {
            Tenant::query()
                ->whereKey($tenantId)
                ->lockForUpdate()
                ->firstOrFail();

            $criadas = 0;

            foreach (FinanceiroRubricaCatalog::defaults() as $ordem => $dados) {
                $existe = FinanceiroRubrica::query()
                    ->doTenant($tenantId)
                    ->where('codigo', $dados['codigo'])
                    ->exists();

                if ($existe) {
                    continue;
                }

                $rubrica = new FinanceiroRubrica(
                    $dados + ['ordem' => $ordem]
                );

                $rubrica->tenant_id = $tenantId;
                $rubrica->save();
                $criadas++;
            }

            return $criadas;
        });
    }

    public function criarRubrica(
        string $tenantId,
        array $dados
    ): FinanceiroRubrica {
        return DB::transaction(function () use ($tenantId, $dados): FinanceiroRubrica {
            Tenant::query()
                ->whereKey($tenantId)
                ->lockForUpdate()
                ->firstOrFail();

            $existe = FinanceiroRubrica::query()
                ->doTenant($tenantId)
                ->where('codigo', $dados['codigo'])
                ->exists();

            if ($existe) {
                throw ValidationException::withMessages([
                    'codigo' => 'Ja existe uma rubrica com este codigo.',
                ]);
            }

            $rubrica = new FinanceiroRubrica($dados);
            $rubrica->tenant_id = $tenantId;
            $rubrica->save();

            return $rubrica;
        });
    }

    public function atualizarRubrica(
        string $tenantId,
        string $rubricaId,
        array $dados
    ): FinanceiroRubrica {
        if (
            $dados === [] ||
            array_diff(
                array_keys($dados),
                ['nome', 'ordem', 'ativo']
            ) !== []
        ) {
            throw ValidationException::withMessages([
                'campos' => 'Alteracoes de rubrica invalidas.',
            ]);
        }

        return DB::transaction(function () use (
            $tenantId,
            $rubricaId,
            $dados
        ): FinanceiroRubrica {
            $this->bloquearTenantFinanceiro($tenantId);

            $rubrica = FinanceiroRubrica::query()
                ->doTenant($tenantId)
                ->lockForUpdate()
                ->findOrFail($rubricaId);

            $temMovimentos = FinanceiroItem::query()
                ->doTenant($tenantId)
                ->where('rubrica_id', $rubrica->id)
                ->exists();

            if (
                array_key_exists('nome', $dados) &&
                $dados['nome'] !== $rubrica->nome &&
                $temMovimentos
            ) {
                throw ValidationException::withMessages([
                    'nome' => 'A designacao esta protegida por movimentos financeiros existentes.',
                ]);
            }

            $rubrica->fill($dados);

            if ($rubrica->isDirty()) {
                $rubrica->save();
            }

            $rubrica->setAttribute(
                'tem_movimentos',
                $temMovimentos
            );

            return $rubrica;
        });
    }

    public function semanas(string $tenantId, int $ano): array
    {
        return FinanceiroSemana::query()
            ->doTenant($tenantId)
            ->where('ano_iso', $ano)
            ->orderByDesc('numero_semana')
            ->get()
            ->all();
    }

    public function rubricas(
        string $tenantId,
        ?string $natureza
    ): array {
        $query = FinanceiroRubrica::query()
            ->doTenant($tenantId)
            ->withExists([
                'itens as tem_movimentos' => fn ($q) =>
                    $q->where(
                        'financeiro_itens.tenant_id',
                        $tenantId
                    ),
            ]);

        if ($natureza !== null) {
            $query->where('natureza', $natureza);
        }

        return $query
            ->orderBy('ordem')
            ->orderBy('nome')
            ->get()
            ->all();
    }

    public function itens(
        string $tenantId,
        string $semanaId,
        ?string $rubricaId,
        ?string $motoristaId
    ): array {
        return DB::transaction(fn (): array =>
            $this->itensConsistente($tenantId, $semanaId, $rubricaId, $motoristaId)
        );
    }

    private function itensConsistente(
        string $tenantId,
        string $semanaId,
        ?string $rubricaId,
        ?string $motoristaId
    ): array {
        $semana = $this->semanaParaLeitura($tenantId, $semanaId);

        $query = FinanceiroApuramento::query()
            ->doTenant($tenantId)
            ->where('semana_id', $semana->id);

        if ($motoristaId !== null) {
            $query->where('motorista_id', $motoristaId);
        }

        $apuramentos = $query->with([
            'motorista:id,nome_completo',
            'itens' => static function ($query) use ($rubricaId): void {
                if ($rubricaId !== null) {
                    $query->where('rubrica_id', $rubricaId);
                }

                $query
                    ->with('rubrica:id,codigo,nome,natureza')
                    ->orderBy('created_at')
                    ->orderBy('id');
            },
        ])
            ->orderBy('motorista_id')
            ->get();

        return [
            'semana' => $semana,
            'apuramentos' => $apuramentos,
        ];
    }

    public function resumo(
        string $tenantId,
        string $semanaId
    ): array {
        return DB::transaction(fn (): array =>
            $this->resumoConsistente($tenantId, $semanaId)
        );
    }

    private function resumoConsistente(
        string $tenantId,
        string $semanaId
    ): array {
        $semana = $this->semanaParaLeitura($tenantId, $semanaId);

        if (
            $semana->estado === 'validada' ||
            (
                in_array(
                    $semana->estado,
                    ['fechada', 'arquivada'],
                    true
                ) &&
                $semana->validada_em !== null
            )
        ) {
            return $this->resumoValidado(
                $tenantId,
                $semana
            );
        }

        $apuramentos = FinanceiroApuramento::query()
            ->doTenant($tenantId)
            ->where('semana_id', $semana->id)
            ->with([
                'motorista:id,nome_completo',
                'itens.rubrica:id,natureza',
            ])
            ->orderBy('motorista_id')
            ->get();

        $linhas = [];
        $creditosGeral = 0;
        $descontosGeral = 0;

        foreach ($apuramentos as $apuramento) {
            $creditos = 0;
            $descontos = 0;

            foreach ($apuramento->itens as $item) {
                if ($item->estado === 'anulado') {
                    continue;
                }

                $centimos = $this->centimos(
                    (string) $item->valor
                );

                if ($item->rubrica?->natureza === 'credito') {
                    $creditos = $this->somarValidacao($creditos, $centimos);
                } elseif ($item->rubrica?->natureza === 'desconto') {
                    $descontos = $this->somarValidacao($descontos, $centimos);
                }
            }

            $creditosGeral = $this->somarValidacao($creditosGeral, $creditos);
            $descontosGeral = $this->somarValidacao($descontosGeral, $descontos);

            $linhas[] = [
                'apuramento_id' => $apuramento->id,
                'motorista_id' => $apuramento->motorista_id,
                'motorista_nome' => $apuramento->motorista?->nome_completo,
                'creditos' => $this->formatarCentimos($creditos),
                'descontos' => $this->formatarCentimos($descontos),
                'saldo' => $this->formatarCentimos(
                    $creditos - $descontos
                ),
            ];
        }

        return [
            'semana' => $semana,
            'totais' => [
                'creditos' => $this->formatarCentimos($creditosGeral),
                'descontos' => $this->formatarCentimos($descontosGeral),
                'saldo' => $this->formatarCentimos(
                    $creditosGeral - $descontosGeral
                ),
            ],
            'motoristas' => $linhas,
            'provisorio' => true,
        ];
    }

    public function criarItem(
        string $tenantId,
        string $semanaId,
        array $dados,
        ?string $userId
    ): array {
        return DB::transaction(function () use (
            $tenantId,
            $semanaId,
            $dados,
            $userId
        ): array {
            $this->bloquearTenantFinanceiro($tenantId);

            $semana = $this->semanaAberta(
                $tenantId,
                $semanaId
            );

            $this->validarData(
                $semana,
                $dados['data_referencia']
            );

            $valor = $this->valorNormalizado(
                $dados['valor']
            );

            $dados['descricao'] = trim((string) ($dados['descricao'] ?? ''));
            $detalhes = $this->normalizarDetalhes(
                $dados['detalhes'] ?? null,
                $valor
            );

            $motorista = Motorista::query()
                ->where('tenant_id', $tenantId)
                ->findOrFail($dados['motorista_id']);

            $rubrica = FinanceiroRubrica::query()
                ->doTenant($tenantId)
                ->where('ativo', true)
                ->lockForUpdate()
                ->findOrFail($dados['rubrica_id']);

            if (isset($dados['regularizacao'])) {
                $detalhes ??= [];
                $detalhes['regularizacao'] = $this->normalizarRegularizacao(
                    $tenantId, $semana, $motorista, $dados
                );
            }

            $chave = $dados['chave_idempotencia'] ?? null;

            if ($chave !== null) {
                $existente = FinanceiroItem::query()
                    ->doTenant($tenantId)
                    ->where('chave_idempotencia', $chave)
                    ->first();

                if ($existente) {
                    $original = FinanceiroApuramento::query()
                        ->doTenant($tenantId)
                        ->findOrFail($existente->apuramento_id);

                    $igual =
                        $original->semana_id === $semana->id &&
                        $original->motorista_id === $motorista->id &&
                        $existente->rubrica_id === $rubrica->id &&
                        $existente->valor === $valor &&
                        $existente->descricao === $dados['descricao'] &&
                        $existente->detalhes == $detalhes &&
                        $existente->data_referencia->toDateString()
                            === $dados['data_referencia'];

                    if (!$igual) {
                        throw ValidationException::withMessages([
                            'chave_idempotencia' =>
                                'Chave ja utilizada com outros dados.',
                        ]);
                    }

                    return [
                        'item' => $existente,
                        'criado' => false,
                    ];
                }
            }

            $apuramento = FinanceiroApuramento::query()
                ->doTenant($tenantId)
                ->where('semana_id', $semana->id)
                ->where('motorista_id', $motorista->id)
                ->first();

            if (!$apuramento) {
                $apuramento = new FinanceiroApuramento([
                    'semana_id' => $semana->id,
                    'motorista_id' => $motorista->id,
                ]);

                $apuramento->tenant_id = $tenantId;
                $apuramento->save();
            }

            if ($apuramento->estado !== 'aberto') {
                throw ValidationException::withMessages([
                    'apuramento' =>
                        'Apuramento bloqueado para alteracoes.',
                ]);
            }

            $item = new FinanceiroItem([
                'apuramento_id' => $apuramento->id,
                'rubrica_id' => $rubrica->id,
                'valor' => $valor,
                'descricao' => $dados['descricao'],
                'detalhes' => $detalhes,
                'data_referencia' => $dados['data_referencia'],
                'origem_tipo' => 'manual',
                'chave_idempotencia' => $chave,
            ]);

            $item->tenant_id = $tenantId;
            $item->created_by = $userId;
            $item->save();

            $this->auditar(
                $item,
                'criado',
                $userId,
                null,
                $item->getAttributes()
            );

            return [
                'item' => $item,
                'criado' => true,
            ];
        });
    }

    public function corrigirItem(
        string $tenantId,
        string $itemId,
        array $dados,
        ?string $userId
    ): FinanceiroItem {
        return DB::transaction(function () use (
            $tenantId,
            $itemId,
            $dados,
            $userId
        ): FinanceiroItem {
            $this->bloquearTenantFinanceiro($tenantId);

            $item = FinanceiroItem::query()
                ->doTenant($tenantId)
                ->findOrFail($itemId);

            $apuramento = FinanceiroApuramento::query()
                ->doTenant($tenantId)
                ->findOrFail($item->apuramento_id);

            $semana = $this->semanaAberta(
                $tenantId,
                $apuramento->semana_id,
                true
            );

            $apuramento = FinanceiroApuramento::query()
                ->doTenant($tenantId)
                ->whereKey($apuramento->id)
                ->where('semana_id', $semana->id)
                ->lockForUpdate()
                ->firstOrFail();

            $item = FinanceiroItem::query()
                ->doTenant($tenantId)
                ->whereKey($itemId)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $apuramento->estado !== 'aberto' ||
                $item->estado !== 'pendente' ||
                $item->origem_tipo !== 'manual'
            ) {
                throw ValidationException::withMessages([
                    'item' =>
                        'So itens manuais pendentes podem ser corrigidos.',
                ]);
            }

            if (array_key_exists('data_referencia', $dados)) {
                $this->validarData(
                    $semana,
                    $dados['data_referencia']
                );
            }

            if (array_key_exists('valor', $dados)) {
                $dados['valor'] = $this->valorNormalizado(
                    $dados['valor']
                );
            }

            if (array_key_exists('descricao', $dados)) {
                $dados['descricao'] = trim((string) $dados['descricao']);
            }

            $dados['detalhes'] = $this->normalizarDetalhes(
                array_key_exists('detalhes', $dados)
                    ? $dados['detalhes']
                    : $item->detalhes,
                $dados['valor'] ?? (string) $item->valor
            );

            if (isset($item->detalhes['regularizacao'])) {
                $dados['detalhes'] ??= [];
                $dados['detalhes']['regularizacao'] =
                    $item->detalhes['regularizacao'];
            }

            $antes = $item->getAttributes();

            $item->fill($dados);
            $item->save();

            $this->auditar(
                $item,
                'corrigido',
                $userId,
                $antes,
                $item->getAttributes()
            );

            return $item;
        });
    }

    private function fecharApuramentos(
        string $tenantId,
        FinanceiroSemana $semana,
        ?string $userId
    ): void {
        abort_if($userId === null, 403);

        $apuramentos = $this->verificarApuramentosValidados(
            $tenantId,
            $semana
        );

        $agora = now();

        foreach ($apuramentos as $a) {
            $a->estado = 'fechado';
            $a->fechado_em = $agora;
            $a->save();
        }

        $semana->fechada_em = $agora;
    }

    private function reverterValidacao(
        string $tenantId,
        FinanceiroSemana $semana,
        ?string $userId
    ): array {
        abort_if($userId === null, 403);

        abort_unless(
            \Illuminate\Support\Facades\Schema::hasColumn(
                'financeiro_semana_eventos',
                'dados_anteriores'
            ) && DB::table('migrations')->where(
                'migration',
                '2026_12_05_130001_add_dados_anteriores_to_financeiro_semana_eventos'
            )->exists(),
            503,
            'A reversao da validacao ainda nao esta disponivel.'
        );

        $apuramentos = $this->verificarApuramentosValidados(
            $tenantId,
            $semana
        );

        $snapshot = [
            'semana' => $semana->getAttributes(),
            'apuramentos' => [],
        ];

        foreach ($apuramentos as $a) {

            $snapshot['apuramentos'][] = [
                'id' => $a->id,
                'motorista_id' => $a->motorista_id,
                'estado' => $a->estado,
                'total_creditos' => (string) $a->total_creditos,
                'total_descontos' => (string) $a->total_descontos,
                'saldo_liquido' => (string) $a->saldo_liquido,
                'validado_em' => $a->getRawOriginal('validado_em'),
            ];

            $itens = FinanceiroItem::query()
                ->doTenant($tenantId)
                ->where('apuramento_id', $a->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($itens as $item) {

                if ($item->estado === 'anulado') {
                    continue;
                }

                $antes = $item->getAttributes();

                $item->estado = 'pendente';
                $item->validado_por = null;
                $item->validado_em = null;
                $item->save();

                $this->auditar(
                    $item,
                    'validacao_revertida',
                    $userId,
                    $antes,
                    $item->getAttributes()
                );
            }

            $a->estado = 'aberto';
            $a->total_creditos = null;
            $a->total_descontos = null;
            $a->saldo_liquido = null;
            $a->validado_em = null;
            $a->save();
        }

        $semana->validada_em = null;

        return [
            'dados_anteriores' => json_encode(
                $snapshot,
                JSON_THROW_ON_ERROR
            ),
        ];
    }

    private function verificarApuramentosValidados(
        string $tenantId,
        FinanceiroSemana $semana
    ): \Illuminate\Database\Eloquent\Collection {
        if (!$semana->validada_em || $semana->fechada_em !== null) {
            throw ValidationException::withMessages([
                'semana' => 'A semana nao possui uma validacao consistente.',
            ]);
        }

        $apuramentos = FinanceiroApuramento::query()
            ->doTenant($tenantId)
            ->where('semana_id', $semana->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($apuramentos->isEmpty()) {
            throw ValidationException::withMessages([
                'semana' => 'Nao existem apuramentos para fechar.',
            ]);
        }

        $limite = 999999999999999;
        $geralCreditos = 0;
        $geralDescontos = 0;

        foreach ($apuramentos as $a) {
            if (
                $a->estado !== 'validado' ||
                !$a->validado_em ||
                $a->fechado_em !== null ||
                $a->total_creditos === null ||
                $a->total_descontos === null ||
                $a->saldo_liquido === null
            ) {
                throw ValidationException::withMessages([
                    'apuramento' => 'Apuramento validado inconsistente.',
                ]);
            }

            $itens = FinanceiroItem::query()
                ->doTenant($tenantId)
                ->where('apuramento_id', $a->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $creditos = 0;
            $descontos = 0;

            foreach ($itens as $item) {
                if ($item->estado === 'anulado') {
                    continue;
                }

                if ($item->estado !== 'validado' || !$item->validado_em) {
                    throw ValidationException::withMessages([
                        'item' => 'Existe um movimento nao validado.',
                    ]);
                }

                $this->validarData(
                    $semana,
                    $item->data_referencia->toDateString()
                );

                $valor = $this->centimos((string) $item->valor);
                $rubrica = FinanceiroRubrica::query()
                    ->doTenant($tenantId)
                    ->whereKey($item->rubrica_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($valor <= 0 || !in_array(
                    $rubrica->natureza,
                    ['credito', 'desconto'],
                    true
                )) {
                    throw ValidationException::withMessages([
                        'item' => 'Movimento financeiro invalido.',
                    ]);
                }

                if ($rubrica->natureza === 'credito') {
                    $creditos = $this->somarValidacao(
                        $creditos, $valor, $limite
                    );
                } else {
                    $descontos = $this->somarValidacao(
                        $descontos, $valor, $limite
                    );
                }
            }

            if (
                $this->formatarCentimos($creditos) !== (string) $a->total_creditos ||
                $this->formatarCentimos($descontos) !== (string) $a->total_descontos ||
                $this->formatarCentimos($creditos - $descontos) !== (string) $a->saldo_liquido
            ) {
                throw ValidationException::withMessages([
                    'apuramento' => 'Os movimentos divergem dos totais validados.',
                ]);
            }

            $geralCreditos = $this->somarValidacao(
                $geralCreditos, $creditos
            );

            $geralDescontos = $this->somarValidacao(
                $geralDescontos, $descontos
            );

        }

        return $apuramentos;
    }

    private function somarValidacao(
        int $a,
        int $b,
        int $limite = PHP_INT_MAX
    ): int {
        if (
            $a < 0 ||
            $b < 0 ||
            $a > $limite ||
            $b > $limite - $a
        ) {
            throw ValidationException::withMessages([
                'valor' => 'Total financeiro acima do limite permitido.',
            ]);
        }

        return $a + $b;
    }

    private function validarApuramentos(
        string $tenantId,
        FinanceiroSemana $semana,
        ?string $userId
    ): void {
        abort_if($userId === null, 403);

        $apuramentos = FinanceiroApuramento::query()
            ->doTenant($tenantId)
            ->where('semana_id', $semana->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($apuramentos->isEmpty()) {
            throw ValidationException::withMessages([
                'semana' => 'A semana nao tem apuramentos para validar.',
            ]);
        }

        $agora = now();

        // Limite da coluna DECIMAL(15,2), em centimos.
        $limite = 999999999999999;

        $geralCreditos = 0;
        $geralDescontos = 0;

        foreach ($apuramentos as $apuramento) {

            if ($apuramento->estado !== 'aberto') {
                throw ValidationException::withMessages([
                    'apuramento' =>
                        'Existe um apuramento em estado incompatível.',
                ]);
            }

            $itens = FinanceiroItem::query()
                ->doTenant($tenantId)
                ->where('apuramento_id', $apuramento->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $creditos = 0;
            $descontos = 0;

            foreach ($itens as $item) {

                if ($item->estado === 'anulado') {
                    continue;
                }

                if ($item->estado !== 'pendente') {
                    throw ValidationException::withMessages([
                        'item' =>
                            'Existe um movimento em estado incompatível.',
                    ]);
                }

                $this->validarData(
                    $semana,
                    $item->data_referencia->toDateString()
                );

                $valor = $this->centimos(
                    (string) $item->valor
                );

                $rubrica = FinanceiroRubrica::query()
                    ->doTenant($tenantId)
                    ->whereKey($item->rubrica_id)
                    ->firstOrFail();

                if (
                    $valor <= 0 ||
                    !in_array(
                        $rubrica->natureza,
                        ['credito', 'desconto'],
                        true
                    )
                ) {
                    throw ValidationException::withMessages([
                        'item' =>
                            'Existe um movimento financeiro inválido.',
                    ]);
                }

                if ($rubrica->natureza === 'credito') {

                    $creditos = $this->somarValidacao(
                        $creditos,
                        $valor,
                        $limite
                    );

                } else {

                    $descontos = $this->somarValidacao(
                        $descontos,
                        $valor,
                        $limite
                    );
                }

                $antes = $item->getAttributes();

                $item->estado = 'validado';
                $item->validado_por = $userId;
                $item->validado_em = $agora;
                $item->save();

                $this->auditar(
                    $item,
                    'validado',
                    $userId,
                    $antes,
                    $item->getAttributes()
                );
            }

            // Proteger igualmente o total da organizacao.

            $geralCreditos = $this->somarValidacao(
                $geralCreditos,
                $creditos
            );

            $geralDescontos = $this->somarValidacao(
                $geralDescontos,
                $descontos
            );

            $apuramento->total_creditos =
                $this->formatarCentimos($creditos);

            $apuramento->total_descontos =
                $this->formatarCentimos($descontos);

            $apuramento->saldo_liquido =
                $this->formatarCentimos(
                    $creditos - $descontos
                );

            $apuramento->estado = 'validado';
            $apuramento->validado_em = $agora;
            $apuramento->save();
        }

        $semana->validada_em = $agora;
    }

    private function resumoValidado(
        string $tenantId,
        FinanceiroSemana $semana
    ): array {
        $apuramentos = FinanceiroApuramento::query()
            ->doTenant($tenantId)
            ->where('semana_id', $semana->id)
            ->with('motorista:id,nome_completo')
            ->orderBy('motorista_id')
            ->get();

        if (
            !$semana->validada_em ||
            $apuramentos->isEmpty()
        ) {
            throw ValidationException::withMessages([
                'semana' => 'Apuramento validado incompleto.',
            ]);
        }

        $linhas = [];
        $creditosGeral = 0;
        $descontosGeral = 0;

        foreach ($apuramentos as $a) {

            if (
                !in_array(
                    $a->estado,
                    ['validado', 'fechado'],
                    true
                ) ||
                !$a->validado_em ||
                $a->total_creditos === null ||
                $a->total_descontos === null ||
                $a->saldo_liquido === null
            ) {
                throw ValidationException::withMessages([
                    'apuramento' => 'Totais validados incompletos.',
                ]);
            }

            $c = $this->centimos(
                (string) $a->total_creditos
            );

            $d = $this->centimos(
                (string) $a->total_descontos
            );

            $saldo = $this->formatarCentimos($c - $d);

            if ($saldo !== (string) $a->saldo_liquido) {
                throw ValidationException::withMessages([
                    'apuramento' => 'Saldo validado inconsistente.',
                ]);
            }

            $creditosGeral = $this->somarValidacao(
                $creditosGeral,
                $c
            );

            $descontosGeral = $this->somarValidacao(
                $descontosGeral,
                $d
            );

            $linhas[] = [
                'apuramento_id' => $a->id,
                'motorista_id' => $a->motorista_id,
                'motorista_nome' =>
                    $a->motorista?->nome_completo,
                'creditos' =>
                    $this->formatarCentimos($c),
                'descontos' =>
                    $this->formatarCentimos($d),
                'saldo' => $saldo,
            ];
        }

        return [
            'semana' => $semana,
            'totais' => [
                'creditos' =>
                    $this->formatarCentimos($creditosGeral),
                'descontos' =>
                    $this->formatarCentimos($descontosGeral),
                'saldo' => $this->formatarCentimos(
                    $creditosGeral - $descontosGeral
                ),
            ],
            'motoristas' => $linhas,
            'provisorio' => false,
        ];
    }

    private function exigirConferenciaDisponivel(): void
    {
        $migration = '2026_12_03_120001_create_financeiro_semana_eventos_table';

        abort_unless(
            \Illuminate\Support\Facades\Schema::hasTable('financeiro_semana_eventos') &&
            DB::table('migrations')
                ->where('migration', $migration)
                ->exists(),
            503,
            'A conferencia financeira ainda nao esta disponivel.'
        );
    }

    public function alterarConferencia(
        string $tenantId,
        string $semanaId,
        string $acao,
        ?string $motivo,
        ?string $userId
    ): FinanceiroSemana {
        $this->exigirConferenciaDisponivel();

        return DB::transaction(function () use (
            $tenantId,
            $semanaId,
            $acao,
            $motivo,
            $userId
        ): FinanceiroSemana {
            $this->bloquearTenantFinanceiro($tenantId);


            $semana = FinanceiroSemana::query()
                ->doTenant($tenantId)
                ->whereKey($semanaId)
                ->lockForUpdate()
                ->firstOrFail();

            $motivo = trim((string) $motivo);

            $transicao = match ($acao) {
                'iniciar' => ['aberta', 'em_conferencia'],
                'devolver' => ['em_conferencia', 'aberta'],
                'validar' => ['em_conferencia', 'validada'],
                'fechar' => ['validada', 'fechada'],
                'reverter_validacao' => ['validada', 'em_conferencia'],
                default => null,
            };

            if (
                $transicao === null ||
                $semana->estado !== $transicao[0]
            ) {
                throw ValidationException::withMessages([
                    'semana' => 'Transicao de estado nao permitida.',
                ]);
            }

            if (
                (in_array($acao, ['devolver', 'reverter_validacao'], true) && $motivo === '') ||
                mb_strlen($motivo) > 2000
            ) {
                throw ValidationException::withMessages([
                    'motivo' => 'Informe um motivo valido.',
                ]);
            }

            $anterior = $semana->estado;
            $dadosEvento = [];

            if ($acao === 'reverter_validacao') {
                $dadosEvento = $this->reverterValidacao(
                    $tenantId,
                    $semana,
                    $userId
                );
            }

            if ($acao === 'validar') {
                $this->validarApuramentos(
                    $tenantId,
                    $semana,
                    $userId
                );
            }

            if ($acao === 'fechar') {
                $this->fecharApuramentos(
                    $tenantId,
                    $semana,
                    $userId
                );
            }

            $semana->estado = $transicao[1];
            $semana->save();

            if (
                config('financeiro_obrigacoes.exigir_imputacao', false) === true &&
                in_array($acao, ['validar', 'fechar'], true)
            ) {
                abort_if($userId === null, 403);
                $actor = \App\Models\User::query()->findOrFail($userId);

                // A transacao externa conserva o bloqueio do tenant.
                // Qualquer falha no plano reverte tambem a transicao.
                app(FinanceiroObrigacaoService::class)->preparar(
                    $tenantId, $semana->id, $actor
                );
            }

            DB::table('financeiro_semana_eventos')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'semana_id' => $semana->id,
                'user_id' => $userId,
                'acao' => match ($acao) {
                    'iniciar' => 'conferencia_iniciada',
                    'devolver' => 'devolvida_edicao',
                    'validar' => 'semana_validada',
                    'fechar' => 'semana_fechada',
                    'reverter_validacao' => 'validacao_revertida',
                },
                'estado_anterior' => $anterior,
                'estado_novo' => $semana->estado,
                'motivo' => $motivo !== '' ? $motivo : null,
                ...$dadosEvento,
                'created_at' => now(),
            ]);

            return $semana;
        });
    }

    public function historicoSemana(
        string $tenantId,
        string $semanaId
    ): array {
        $this->exigirConferenciaDisponivel();

        $semana = $this->semana($tenantId, $semanaId);

        return DB::table('financeiro_semana_eventos')
            ->where('tenant_id', $tenantId)
            ->where('semana_id', $semana->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get([
                'id',
                'acao',
                'estado_anterior',
                'estado_novo',
                'motivo',
                'user_id',
                'created_at',
            ])
            ->all();
    }

    public function anularItem(
        string $tenantId,
        string $itemId,
        string $motivo,
        ?string $userId
    ): FinanceiroItem {
        $this->exigirConferenciaDisponivel();

        $motivo = trim($motivo);

        if ($motivo === '' || mb_strlen($motivo) > 2000) {
            throw ValidationException::withMessages([
                'motivo' => 'Informe o motivo da anulacao.',
            ]);
        }

        return DB::transaction(function () use (
            $tenantId,
            $itemId,
            $motivo,
            $userId
        ): FinanceiroItem {
            $this->bloquearTenantFinanceiro($tenantId);


            $original = FinanceiroItem::query()
                ->doTenant($tenantId)
                ->findOrFail($itemId);

            $apuramento = FinanceiroApuramento::query()
                ->doTenant($tenantId)
                ->findOrFail($original->apuramento_id);

            $semana = $this->semanaAberta(
                $tenantId,
                $apuramento->semana_id,
                true
            );

            $apuramento = FinanceiroApuramento::query()
                ->doTenant($tenantId)
                ->whereKey($apuramento->id)
                ->where('semana_id', $semana->id)
                ->lockForUpdate()
                ->firstOrFail();

            $item = FinanceiroItem::query()
                ->doTenant($tenantId)
                ->whereKey($itemId)
                ->where('apuramento_id', $apuramento->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $apuramento->estado !== 'aberto' ||
                $item->estado !== 'pendente' ||
                $item->origem_tipo !== 'manual'
            ) {
                throw ValidationException::withMessages([
                    'item' => 'So itens manuais pendentes podem ser anulados.',
                ]);
            }

            $antes = $item->getAttributes();

            $item->estado = 'anulado';
            $item->save();

            $depois = $item->getAttributes();
            $depois['motivo_anulacao'] = $motivo;

            $this->auditar(
                $item,
                'anulado',
                $userId,
                $antes,
                $depois
            );

            return $item;
        });
    }

    private function bloquearTenantFinanceiro(string $tenantId): void
    {
        Tenant::query()
            ->whereKey($tenantId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function semanaParaLeitura(
        string $tenantId,
        string $id
    ): FinanceiroSemana {
        return FinanceiroSemana::query()
            ->doTenant($tenantId)
            ->whereKey($id)
            ->sharedLock()
            ->firstOrFail();
    }

    private function semana(
        string $tenantId,
        string $id
    ): FinanceiroSemana {
        return FinanceiroSemana::query()
            ->doTenant($tenantId)
            ->findOrFail($id);
    }

    private function semanaAberta(
        string $tenantId,
        string $id,
        bool $permitirConferencia = false
    ): FinanceiroSemana {
        $semana = FinanceiroSemana::query()
            ->doTenant($tenantId)
            ->whereKey($id)
            ->lockForUpdate()
            ->firstOrFail();

        $permitidos = $permitirConferencia
            ? ['aberta', 'em_conferencia']
            : ['aberta'];

        if (!in_array($semana->estado, $permitidos, true)) {
            throw ValidationException::withMessages([
                'semana' =>
                    'A semana nao esta aberta para lancamentos.',
            ]);
        }

        return $semana;
    }

    private function validarData(
        FinanceiroSemana $semana,
        string $data
    ): void {
        if (
            $data < $semana->data_inicio->toDateString() ||
            $data > $semana->data_fim->toDateString()
        ) {
            throw ValidationException::withMessages([
                'data_referencia' =>
                    'A data deve pertencer a semana selecionada.',
            ]);
        }
    }

    private function normalizarRegularizacao(
        string $tenantId,
        FinanceiroSemana $destino,
        Motorista $motorista,
        array $dados
    ): array {
        $reg = $dados['regularizacao'];

        if (!is_array($reg) ||
            array_diff(array_keys($reg), ['data_origem', 'motivo']) !== []) {
            throw ValidationException::withMessages([
                'regularizacao' => 'Dados de regularizacao invalidos.',
            ]);
        }

        $data = $reg['data_origem'] ?? '';
        $motivo = $reg['motivo'] ?? '';
        $chave = $dados['chave_idempotencia'] ?? '';

        $dia = is_string($data) &&
            preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', $data)
            : false;

        if (
            !$dia ||
            $dia->format('Y-m-d') !== $data ||
            $data >= $destino->data_inicio->toDateString() ||
            !is_string($motivo) ||
            trim($motivo) === '' ||
            mb_strlen(trim($motivo)) > 2000 ||
            !is_string($chave) ||
            !preg_match('/^[a-zA-Z0-9._:-]{8,120}$/D', $chave)
        ) {
            throw ValidationException::withMessages([
                'regularizacao' =>
                    'Indique uma semana anterior, motivo e chave de idempotencia.',
            ]);
        }

        $origem = FinanceiroSemana::query()->doTenant($tenantId)
            ->where('data_inicio', '<=', $data)
            ->where('data_fim', '>=', $data)
            ->where('estado', 'fechada')
            ->lockForUpdate()->first();

        if (!$origem ||
            $origem->data_fim->gte($destino->data_inicio)) {
            throw ValidationException::withMessages([
                'regularizacao.data_origem' =>
                    'A semana de origem deve estar fechada e ser anterior.',
            ]);
        }

        $apuramento = FinanceiroApuramento::query()->doTenant($tenantId)
            ->where('semana_id', $origem->id)
            ->where('motorista_id', $motorista->id)
            ->where('estado', 'fechado')
            ->lockForUpdate()->first();

        if (!$apuramento) {
            throw ValidationException::withMessages([
                'regularizacao.data_origem' =>
                    'O motorista nao tem apuramento fechado na semana de origem.',
            ]);
        }

        return [
            'semana_id' => $origem->id,
            'apuramento_id' => $apuramento->id,
            'ano_iso' => $origem->ano_iso,
            'numero_semana' => $origem->numero_semana,
            'data_origem' => $data,
            'motivo' => trim($motivo),
        ];
    }

    private function normalizarDetalhes(?array $dados, string $valor): ?array
    {
        $resultado = [];

        foreach (['observacoes', 'referencia_documental'] as $campo) {
            $texto = trim((string) ($dados[$campo] ?? ''));

            if ($texto !== '') {
                $resultado[$campo] = $texto;
            }
        }

        $p = $dados['prestacao'] ?? null;

        if ($p !== null) {
            $numero = (int) ($p['numero'] ?? 0);
            $quantidade = (int) ($p['quantidade'] ?? 0);
            $total = $this->centimos((string) ($p['valor_total'] ?? ''));

            if (
                $numero < 1 ||
                $numero > $quantidade ||
                $total < $this->centimos($valor)
            ) {
                throw ValidationException::withMessages([
                    'detalhes.prestacao' =>
                        'Verifique o numero, a quantidade e o valor total das prestacoes.',
                ]);
            }

            $resultado['prestacao'] = [
                'numero' => $numero,
                'quantidade' => $quantidade,
                'valor_total' => $this->formatarCentimos($total),
            ];
        }

        return $resultado ?: null;
    }

    private function valorNormalizado(
        string $valor
    ): string {
        $centimos = $this->centimos($valor);

        if ($centimos < 1) {
            throw ValidationException::withMessages([
                'valor' => 'O valor deve ser superior a zero.',
            ]);
        }

        return $this->formatarCentimos($centimos);
    }

    private function centimos(string $valor): int
    {
        if (
            preg_match(
                '/^\d{1,13}(?:\.\d{1,2})?$/D',
                $valor
            ) !== 1
        ) {
            throw ValidationException::withMessages([
                'valor' =>
                    'Utilize valor decimal com no maximo duas casas.',
            ]);
        }

        $partes = explode('.', $valor, 2);

        return ((int) $partes[0]) * 100
            + (int) str_pad(
                $partes[1] ?? '0',
                2,
                '0'
            );
    }

    private function formatarCentimos(int $centimos): string
    {
        $sinal = $centimos < 0 ? '-' : '';
        $absoluto = abs($centimos);

        return $sinal
            . intdiv($absoluto, 100)
            . '.'
            . str_pad(
                (string) ($absoluto % 100),
                2,
                '0',
                STR_PAD_LEFT
            );
    }

    private function auditar(
        FinanceiroItem $item,
        string $acao,
        ?string $userId,
        ?array $antes,
        array $depois
    ): void {
        DB::table('financeiro_item_eventos')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $item->tenant_id,
            'item_id' => $item->id,
            'acao' => $acao,
            'user_id' => $userId,
            'dados_antes' => $antes === null
                ? null
                : json_encode($antes, JSON_THROW_ON_ERROR),
            'dados_depois' => json_encode(
                $depois,
                JSON_THROW_ON_ERROR
            ),
            'created_at' => now(),
        ]);
    }
}
