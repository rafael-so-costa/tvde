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
            ->doTenant($tenantId);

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
        $semana = $this->semana($tenantId, $semanaId);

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
        $semana = $this->semana($tenantId, $semanaId);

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
                    $creditos += $centimos;
                } elseif ($item->rubrica?->natureza === 'desconto') {
                    $descontos += $centimos;
                }
            }

            $creditosGeral += $creditos;
            $descontosGeral += $descontos;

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

            $motorista = Motorista::query()
                ->where('tenant_id', $tenantId)
                ->findOrFail($dados['motorista_id']);

            $rubrica = FinanceiroRubrica::query()
                ->doTenant($tenantId)
                ->where('ativo', true)
                ->findOrFail($dados['rubrica_id']);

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
            $item = FinanceiroItem::query()
                ->doTenant($tenantId)
                ->findOrFail($itemId);

            $apuramento = FinanceiroApuramento::query()
                ->doTenant($tenantId)
                ->findOrFail($item->apuramento_id);

            $semana = $this->semanaAberta(
                $tenantId,
                $apuramento->semana_id
            );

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
        string $id
    ): FinanceiroSemana {
        $semana = FinanceiroSemana::query()
            ->doTenant($tenantId)
            ->whereKey($id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($semana->estado !== 'aberta') {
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