<?php

namespace App\Services;

use App\Models\FinanceiroApuramento;
use App\Models\FinanceiroItem;
use App\Models\FinanceiroRubrica;
use App\Models\FinanceiroSemana;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FinanceiroObrigacaoService
{
    private const LIMITE = 999999999999999;

    public function __construct(private PermissionService $permissions) {}

    public function preparar(string $tenantId, string $semanaId, User $actor): array
    {
        return $this->executar($tenantId, $semanaId, $actor, null);
    }

    public function gerar(string $tenantId, string $semanaId, User $actor, string $hash): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            $this->falhar('confirmacao', 'Confirme o plano de obrigacoes.');
        }

        return $this->executar($tenantId, $semanaId, $actor, $hash);
    }

    private function executar(string $tenantId, string $semanaId, User $actor, ?string $hash): array
    {
        return DB::transaction(function () use ($tenantId, $semanaId, $actor, $hash): array {
            $query = Tenant::query()->whereKey($tenantId);

            $tenant = (
                $hash === null
                    ? $query->sharedLock()
                    : $query->lockForUpdate()
            )->firstOrFail();

            $user = User::query()->findOrFail($actor->id);

            abort_unless($tenant->ativo && $user->ativo && (
                $user->isSuperAdmin() || TenantUser::query()
                    ->where('tenant_id', $tenantId)
                    ->where('user_id', $user->id)
                    ->where('status', 'ativo')->exists()
            ) && $this->permissions->allows(
                $user,
                'financeiro',
                $hash === null ? 'visualizar' : 'configurar',
                $tenantId
            ), 403);

            abort_unless(
                Schema::hasTable('migrations') &&
                Schema::hasTable('financeiro_item_imputacoes') &&
                Schema::hasTable('financeiro_obrigacoes') &&
                DB::table('migrations')->whereIn('migration', [
                    '2026_12_06_210001_create_financeiro_item_imputacoes_table',
                    '2026_12_06_220001_create_financeiro_obrigacoes_table',
                ])->count() === 2,
                503,
                'As obrigacoes financeiras ainda nao estao disponiveis.'
            );

            $semana = FinanceiroSemana::query()
                ->doTenant($tenantId)->whereKey($semanaId)
                ->sharedLock()->firstOrFail();

            if (
                !in_array($semana->estado, ['validada', 'fechada'], true) ||
                !$semana->validada_em ||
                ($semana->estado === 'fechada' && !$semana->fechada_em) ||
                ($semana->estado === 'validada' && $semana->fechada_em)
            ) {
                $this->falhar('semana', 'A semana exige validacao consistente.');
            }

            $plano = $this->calcular($tenantId, $semana);
            $digest = hash('sha256', $this->json($plano));

            $ids = array_column($plano['apuramentos'], 'id');

            $existentes = DB::table('financeiro_obrigacoes')
                ->where('tenant_id', $tenantId)
                ->whereIn('apuramento_id', $ids)
                ->orderBy('apuramento_id')
                ->orderBy('empresa_id')
                ->sharedLock()->get();

            $grupos = $plano['grupos'];

            if ($existentes->isNotEmpty()) {
                if (
                    $semana->estado !== 'fechada' ||
                    $existentes->count() !== count($grupos)
                ) {
                    $this->falhar('obrigacoes', 'Conjunto de obrigacoes divergente.');
                }

                foreach ($existentes as $i => $row) {
                    $g = $grupos[$i];

                    if (
                        $row->plano_sha256 !== $digest ||
                        $row->apuramento_id !== $g['apuramento_id'] ||
                        $row->empresa_id !== $g['empresa_id'] ||
                        $row->natureza !== $g['natureza'] ||
                        $this->centimosPersistidos($row->total_creditos) !==
                            $this->centimos($g['total_creditos']) ||
                        $this->centimosPersistidos($row->total_descontos) !==
                            $this->centimos($g['total_descontos']) ||
                        $this->centimosPersistidos($row->saldo_liquido, true) !==
                            $this->centimos($g['saldo_liquido'], true) ||
                        $this->json(json_decode(
                            $row->snapshot, true, 512, JSON_THROW_ON_ERROR
                        )) !== $this->json($g['itens'])
                    ) {
                        $this->falhar('obrigacoes', 'Obrigacao existente divergente.');
                    }
                }
            }

            if ($hash !== null) {
                if (
                    $semana->estado !== 'fechada' ||
                    !hash_equals($digest, $hash)
                ) {
                    $this->falhar('confirmacao', 'Feche a semana e confirme o plano atual.');
                }

                abort_unless(
                    (new \App\Models\AuditLog())->getConnection() === DB::connection() &&
                    Schema::hasTable('audit_logs'),
                    503,
                    'A auditoria financeira não está disponível.'
                );

                if ($existentes->isEmpty()) {
                    foreach ($grupos as $g) {
                        $row = $g;
                        unset($row['itens']);

                        $id = (string) Str::uuid();

                        $ok = DB::table('financeiro_obrigacoes')->insert($row + [
                            'id' => $id,
                            'tenant_id' => $tenantId,
                            'snapshot' => $this->json($g['itens']),
                            'plano_sha256' => $digest,
                            'confirmado_por' => $user->id,
                            'confirmado_em' => now(),
                        ]);

                        if (!$ok) {
                            throw new \RuntimeException('Obrigacao nao persistida.');
                        }

                        $this->auditarObrigacao(
                            $tenantId,
                            $semana->id,
                            $id,
                            $g,
                            $digest,
                            $user
                        );
                    }
                }

                $existentes = DB::table('financeiro_obrigacoes')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('apuramento_id', $ids)
                    ->orderBy('apuramento_id')
                    ->orderBy('empresa_id')->get();

                if ($existentes->count() !== count($grupos)) {
                    throw new \RuntimeException('Geracao incompleta.');
                }
            }

            return $plano + [
                'plano_sha256' => $digest,
                'pode_gerar' => $semana->estado === 'fechada' &&
                    $this->permissions->allows(
                        $user, 'financeiro', 'configurar', $tenantId
                    ),
                'obrigacoes' => $existentes->map(fn ($r) => [
                    'id' => $r->id,
                    'apuramento_id' => $r->apuramento_id,
                    'empresa_id' => $r->empresa_id,
                ])->all(),
                'liquidacao_disponivel' => false,
            ];
        });
    }

    private function auditarObrigacao(
        string $tenantId,
        string $semanaId,
        string $id,
        array $g,
        string $digest,
        User $user
    ): void {
        $request = app()->bound('request') ? request() : null;
        $web = $request && $request->route() !== null;

        $log = \App\Models\AuditLog::query()->create([
            'tenant_id' => $tenantId,
            'actor_user_id' => $user->id,
            'actor_name' => $user->name,
            'actor_email' => $user->email,
            'module' => 'financeiro',
            'action' => 'created',
            'source' => $web ? 'web' : 'system',
            'auditable_type' => 'financeiro_obrigacao',
            'auditable_id' => $id,
            'subject_label' => 'Obrigação financeira '.$id,
            'description' => 'Geração de obrigação financeira por empresa.',
            'old_values' => null,
            'new_values' => [
                'semana_id' => $semanaId,
                'apuramento_id' => $g['apuramento_id'],
                'empresa_id' => $g['empresa_id'],
                'natureza' => $g['natureza'],
                'total_creditos' => $g['total_creditos'],
                'total_descontos' => $g['total_descontos'],
                'saldo_liquido' => $g['saldo_liquido'],
                'plano_sha256' => $digest,
                'movimentos' => count($g['itens']),
            ],
            'ip_address' => $web ? $request->ip() : null,
            'request_method' => $web ? $request->method() : null,
            'request_path' => $web
                ? Str::limit($request->path(), 1000, '')
                : null,
        ]);

        abort_unless(
            $log->wasRecentlyCreated,
            503,
            'Auditoria financeira não persistida.'
        );
    }

    private function calcular(string $tenantId, FinanceiroSemana $semana): array
    {
        $apuramentos = FinanceiroApuramento::query()
            ->doTenant($tenantId)
            ->where('semana_id', $semana->id)
            ->orderBy('id')->sharedLock()->get();

        if ($apuramentos->isEmpty()) {
            $this->falhar('semana', 'Nao existem apuramentos.');
        }

        $resumo = [];
        $grupos = [];
        $geralC = 0;
        $geralD = 0;

        foreach ($apuramentos as $a) {
            $fechada = $semana->estado === 'fechada';

            if (
                $a->estado !== ($fechada ? 'fechado' : 'validado') ||
                !$a->validado_em ||
                (bool) $a->fechado_em !== $fechada ||
                $a->total_creditos === null ||
                $a->total_descontos === null ||
                $a->saldo_liquido === null
            ) {
                $this->falhar('apuramento', 'Apuramento inconsistente.');
            }

            $itens = FinanceiroItem::query()->doTenant($tenantId)
                ->where('apuramento_id', $a->id)
                ->orderBy('id')->sharedLock()->get();

            $porEmpresa = [];
            $c = 0;
            $d = 0;

            foreach ($itens as $item) {
                if ($item->estado === 'anulado') {
                    continue;
                }

                $data = $item->data_referencia->toDateString();

                if (
                    $item->estado !== 'validado' ||
                    !$item->validado_em ||
                    $data < $semana->data_inicio->toDateString() ||
                    $data > $semana->data_fim->toDateString()
                ) {
                    $this->falhar('item', 'Movimento nao validado ou fora do periodo.');
                }

                $rubrica = FinanceiroRubrica::query()
                    ->doTenant($tenantId)
                    ->whereKey($item->rubrica_id)
                    ->sharedLock()->firstOrFail();

                $v = $this->centimos((string) $item->valor);

                if (
                    $v <= 0 ||
                    !in_array($rubrica->natureza, ['credito', 'desconto'], true)
                ) {
                    $this->falhar('item', 'Movimento invalido.');
                }

                $imp = DB::table('financeiro_item_imputacoes as i')
                    ->join('empresas as e', function ($join): void {
                        $join->on('e.tenant_id', '=', 'i.tenant_id')
                            ->on('e.id', '=', 'i.empresa_id');
                    })
                    ->where('i.tenant_id', $tenantId)
                    ->where('i.item_id', $item->id)
                    ->sharedLock()
                    ->first(['i.id', 'i.empresa_id', 'i.motivo']);

                if (!$imp || trim($imp->motivo) === '') {
                    $this->falhar(
                        'imputacao',
                        'Movimento sem imputacao confirmada: '.$item->id
                    );
                }

                $e = $imp->empresa_id;

                $porEmpresa[$e] ??= [
                    'c' => 0,
                    'd' => 0,
                    'itens' => [],
                ];

                $campo = $rubrica->natureza === 'credito' ? 'c' : 'd';

                $porEmpresa[$e][$campo] = $this->somar(
                    $porEmpresa[$e][$campo], $v
                );

                if ($campo === 'c') {
                    $c = $this->somar($c, $v);
                } else {
                    $d = $this->somar($d, $v);
                }

                $porEmpresa[$e]['itens'][] = [
                    'item_id' => $item->id,
                    'rubrica_id' => $item->rubrica_id,
                    'natureza' => $rubrica->natureza,
                    'valor' => $this->decimal($v),
                    'data_referencia' => $data,
                    'descricao' => $item->descricao,
                    'detalhes' => $item->detalhes,
                    'imputacao_id' => $imp->id,
                    'motivo' => $imp->motivo,
                ];
            }

            if (
                $this->decimal($c) !== (string) $a->total_creditos ||
                $this->decimal($d) !== (string) $a->total_descontos ||
                $this->decimal($c - $d) !== (string) $a->saldo_liquido
            ) {
                $this->falhar('apuramento', 'Totais validados divergentes dos movimentos.');
            }

            $geralC = $this->somar($geralC, $c);
            $geralD = $this->somar($geralD, $d);

            $resumo[] = [
                'id' => $a->id,
                'motorista_id' => $a->motorista_id,
                'total_creditos' => $this->decimal($c),
                'total_descontos' => $this->decimal($d),
                'saldo_liquido' => $this->decimal($c - $d),
            ];

            ksort($porEmpresa, SORT_STRING);

            foreach ($porEmpresa as $empresa => $g) {
                $saldo = $g['c'] - $g['d'];

                $grupos[] = [
                    'apuramento_id' => $a->id,
                    'empresa_id' => $empresa,
                    'total_creditos' => $this->decimal($g['c']),
                    'total_descontos' => $this->decimal($g['d']),
                    'saldo_liquido' => $this->decimal($saldo),
                    'natureza' => $saldo > 0
                        ? 'a_pagar'
                        : ($saldo < 0 ? 'a_receber' : 'saldo_zero'),
                    'itens' => $g['itens'],
                ];
            }
        }

        return [
            'versao' => 1,
            'tenant_id' => $tenantId,
            'semana_id' => $semana->id,
            'estado_semana' => $semana->estado,
            'validada_em' => $semana->getRawOriginal('validada_em'),
            'fechada_em' => $semana->getRawOriginal('fechada_em'),
            'total_creditos' => $this->decimal($geralC),
            'total_descontos' => $this->decimal($geralD),
            'saldo_liquido' => $this->decimal($geralC - $geralD),
            'apuramentos' => $resumo,
            'grupos' => $grupos,
        ];
    }

    private function centimos(string $v, bool $signed = false): int
    {
        if (!preg_match(
            $signed
                ? '/^-?\d{1,13}(?:\.\d{1,2})?$/D'
                : '/^\d{1,13}(?:\.\d{1,2})?$/D',
            $v
        )) {
            $this->falhar('valor', 'Valor invalido.');
        }

        $neg = str_starts_with($v, '-');
        $p = explode('.', ltrim($v, '-'), 2);

        $n = (int) $p[0] * 100 +
            (int) str_pad($p[1] ?? '', 2, '0', STR_PAD_RIGHT);

        return $neg ? -$n : $n;
    }

    private function centimosPersistidos(mixed $v, bool $signed = false): int
    {
        // SQLite devolve DECIMAL como REAL.
        // A aritmetica financeira permanece inteira.
        if (is_float($v) && DB::getDriverName() === 'sqlite') {
            $v = sprintf('%.2F', $v);
        }

        return $this->centimos((string) $v, $signed);
    }

    private function somar(int $a, int $b): int
    {
        if (
            $a < 0 ||
            $b < 0 ||
            $a > self::LIMITE ||
            $b > self::LIMITE - $a
        ) {
            $this->falhar('valor', 'Limite monetario excedido.');
        }

        return $a + $b;
    }

    private function decimal(int $n): string
    {
        return ($n < 0 ? '-' : '')
            .intdiv(abs($n), 100)
            .'.'
            .str_pad((string) (abs($n) % 100), 2, '0', STR_PAD_LEFT);
    }

    private function json(array $data): string
    {
        return json_encode(
            $this->canonical($data),
            JSON_THROW_ON_ERROR |
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES
        );
    }

    private function canonical(array $data): array
    {
        if (!array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = $this->canonical($v);
            }
        }

        return $data;
    }

    private function falhar(string $campo, string $mensagem): never
    {
        throw ValidationException::withMessages([
            $campo => $mensagem,
        ]);
    }
}
