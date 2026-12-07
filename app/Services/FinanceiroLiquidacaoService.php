<?php

namespace App\Services;

use App\Models\{AuditLog, Tenant, TenantUser, User};
use Illuminate\Support\Facades\{DB, Schema, Validator};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FinanceiroLiquidacaoService
{
    private const ORIGEM = 'financeiro_obrigacao';
    private const LIMITE = 999999999999999;

    public function __construct(
        private PermissionService $permissions,
        private FinanceiroObrigacaoService $obrigacoes
    ) {}

    public function consultar(string $tenantId, string $id, User $actor): array
    {
        return $this->executar($tenantId, $id, $actor, null);
    }

    public function registar(string $tenantId, string $id, User $actor, array $dados): array
    {
        if (array_diff(array_keys($dados), ['conta_id', 'valor', 'data_pagamento', 'metodo', 'referencia', 'observacoes', 'idempotency_key'])) {
            $this->falhar('campos', 'Existem campos não autorizados.');
        }
        $v = Validator::make($dados, [
            'conta_id' => ['required', 'string', 'uuid'],
            'valor' => ['required', 'string', 'regex:/^\d{1,13}\.\d{2}$/D'],
            'data_pagamento' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:'.now('Europe/Lisbon')->toDateString()],
            'metodo' => ['required', 'string', 'in:transferencia,numerario,mbway,outro'],
            'referencia' => ['nullable', 'string', 'max:120'],
            'observacoes' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ])->validate();
        $v['valor'] = $this->decimal($this->centimos($v['valor']));
        $v['conta_id'] = strtolower($v['conta_id']);
        $v['idempotency_key'] = strtolower($v['idempotency_key']);
        foreach (['referencia', 'observacoes'] as $k) {
            $s = trim($v[$k] ?? '');
            $v[$k] = $s === '' ? null : $s;
        }
        if ($this->centimos($v['valor']) === 0) $this->falhar('valor', 'Introduza um valor positivo.');
        return $this->executar($tenantId, $id, $actor, $v);
    }

    private function executar(string $tenantId, string $id, User $actor, ?array $v): array
    {
        return DB::transaction(function () use ($tenantId, $id, $actor, $v): array {
            $write = $v !== null;
            $q = Tenant::query()->whereKey($tenantId);
            $tenant = ($write ? $q->lockForUpdate() : $q->sharedLock())->firstOrFail();
            $tenantId = $tenant->id;
            $user = User::query()->findOrFail($actor->id);

            abort_unless($tenant->ativo && $user->ativo && (
                $user->isSuperAdmin() || TenantUser::query()->where('tenant_id', $tenantId)
                    ->where('user_id', $user->id)->where('status', 'ativo')->exists()
            ) && $this->permissions->allows($user, 'financeiro', $write ? 'configurar' : 'visualizar', $tenantId), 403);

            abort_unless(Schema::hasTable('migrations') && Schema::hasTable('financeiro_obrigacoes') &&
                Schema::hasTable('financeiro_lancamentos') && Schema::hasTable('financeiro_pagamentos') &&
                Schema::hasColumn('financeiro_contas', 'empresa_id') && DB::table('migrations')->whereIn('migration', [
                    '2026_12_06_120001_add_empresa_to_financeiro_contas',
                    '2026_12_06_210001_create_financeiro_item_imputacoes_table',
                    '2026_12_06_220001_create_financeiro_obrigacoes_table',
                ])->count() === 3, 503, 'Liquidação financeira indisponível.');

            $o = DB::table('financeiro_obrigacoes')->where('tenant_id', $tenantId)->where('id', $id)->first();
            abort_unless($o, 404);

            $apuramento = DB::table('financeiro_apuramentos')->where('tenant_id', $tenantId)->where('id', $o->apuramento_id)->first();
            abort_unless($apuramento, 404);

            // Revalida o plano fechado sem modificar o original.
            $plano = $this->obrigacoes->preparar($tenantId, $apuramento->semana_id, $user);

            if ($plano['estado_semana'] !== 'fechada' || !in_array($o->id, array_column($plano['obrigacoes'], 'id'), true)) {
                $this->falhar('obrigacao', 'É necessária uma obrigação confirmada de uma semana fechada.');
            }

            $signed = $this->centimos($o->saldo_liquido, true, true);
            $total = abs($signed);
            $natureza = $signed > 0 ? 'a_pagar' : ($signed < 0 ? 'a_receber' : 'saldo_zero');

            if ($o->natureza !== $natureza) $this->falhar('obrigacao', 'Natureza divergente.');

            $tipo = $signed > 0 ? 'despesa' : 'receita';

            $lq = DB::table('financeiro_lancamentos')->where('tenant_id', $tenantId)
                ->where('origem_tipo', self::ORIGEM)->where('origem_id', $o->id);

            $l = ($write ? $lq->lockForUpdate() : $lq->sharedLock())->first();

            $pagos = [];
            $pago = 0;

            if ($l) {

                if (!$total || $l->tipo !== $tipo || $this->centimos($l->valor, false, true) !== $total) {
                    $this->falhar('lancamento', 'Lançamento financeiro divergente.');
                }

                $pq = DB::table('financeiro_pagamentos')->where('tenant_id', $tenantId)
                    ->where('lancamento_id', $l->id)->orderBy('created_at')->orderBy('id');

                foreach (($write ? $pq->lockForUpdate() : $pq->sharedLock())->get() as $p) {

                    $n = $this->centimos($p->valor, false, true);

                    $conta = DB::table('financeiro_contas')->where('tenant_id', $tenantId)->where('id', $p->conta_id)->first();

                    if (!$n || $n > $total - $pago || !$conta || $conta->empresa_id !== $o->empresa_id || $conta->moeda !== 'EUR') {
                        $this->falhar('pagamentos', 'Histórico de liquidação divergente.');
                    }

                    $pago += $n;
                    $pagos[] = $this->pagamento($p);
                }

                if ($l->estado !== $this->estado($total, $pago)) {
                    $this->falhar('lancamento', 'Estado financeiro divergente.');
                }
            }

            $resultado = fn (?string $pagamentoId = null, bool $repetido = false) =>
                $this->resultado($tenantId, $o, $l, $total, $pago, $pagos, $user, $pagamentoId, $repetido);

            if (!$write) return $resultado();

            // Idempotencia antes da verificacao do saldo restante.
            $anterior = DB::table('financeiro_pagamentos')->where('tenant_id', $tenantId)
                ->where('idempotency_key', $v['idempotency_key'])->lockForUpdate()->first();

            if ($anterior) {

                if (!$l || $anterior->lancamento_id !== $l->id || $anterior->created_by !== $user->id ||
                    $anterior->conta_id !== $v['conta_id'] ||
                    $this->centimos($anterior->valor, false, true) !== $this->centimos($v['valor']) ||
                    $anterior->data_pagamento !== $v['data_pagamento'] ||
                    $anterior->metodo !== $v['metodo'] ||
                    $anterior->referencia !== $v['referencia'] ||
                    $anterior->observacoes !== $v['observacoes']) {

                    $this->falhar('idempotency_key', 'Chave já utilizada com dados diferentes.');
                }

                return $resultado($anterior->id, true);
            }

            $valor = $this->centimos($v['valor']);

            if (!$total || $valor > $total - $pago) {
                $this->falhar('valor', 'O valor excede o saldo por liquidar.');
            }

            $conta = DB::table('financeiro_contas')->where('tenant_id', $tenantId)
                ->where('id', $v['conta_id'])->lockForUpdate()->first();

            abort_unless($conta, 404);

            if ($conta->empresa_id !== $o->empresa_id || !$conta->ativo || $conta->moeda !== 'EUR') {
                $this->falhar('conta_id', 'Selecione uma conta ativa em EUR da empresa responsável.');
            }

            abort_unless(
                Schema::hasTable('audit_logs') &&
                (new AuditLog())->getConnection() === DB::connection(),
                503,
                'Auditoria financeira indisponível.'
            );

            $novo = !$l;

            if ($novo) {

                $lId = (string) Str::uuid();

                abort_unless(DB::table('financeiro_lancamentos')->insert([
                    'id' => $lId,
                    'tenant_id' => $tenantId,
                    'tipo' => $tipo,
                    'descricao' => 'Obrigação financeira '.$o->id,
                    'valor' => $this->decimal($total),
                    'data_emissao' => substr($o->confirmado_em, 0, 10),
                    'estado' => 'pendente',
                    'origem_tipo' => self::ORIGEM,
                    'origem_id' => $o->id,
                    'created_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]), 503);

                $l = DB::table('financeiro_lancamentos')->where('tenant_id', $tenantId)->where('id', $lId)->first();

                abort_unless($l, 503);
            }

            $pid = (string) Str::uuid();
            $antes = $pago;

            abort_unless(DB::table('financeiro_pagamentos')->insert($v + [
                'id' => $pid,
                'tenant_id' => $tenantId,
                'lancamento_id' => $l->id,
                'created_by' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]), 503);

            $pago += $valor;
            $estado = $this->estado($total, $pago);

            DB::table('financeiro_lancamentos')->where('tenant_id', $tenantId)
                ->where('id', $l->id)->update([
                    'estado' => $estado,
                    'updated_at' => now(),
                ]);

            $l = DB::table('financeiro_lancamentos')->where('tenant_id', $tenantId)->where('id', $l->id)->first();

            $p = DB::table('financeiro_pagamentos')->where('tenant_id', $tenantId)->where('id', $pid)->first();

            abort_unless($p && $l && $l->estado === $estado, 503);

            $pagos[] = $this->pagamento($p);

            $request = app()->bound('request') ? request() : null;
            $web = $request && $request->route() !== null;

            $log = AuditLog::query()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $user->id,
                'actor_name' => $user->name,
                'actor_email' => $user->email,
                'module' => 'financeiro',
                'action' => 'created',
                'source' => $web ? 'web' : 'system',
                'auditable_type' => 'financeiro_liquidacao',
                'auditable_id' => $pid,
                'subject_label' => 'Liquidação '.$pid,
                'description' => 'Registo de liquidação financeira.',
                'old_values' => [
                    'liquidado' => $this->decimal($antes),
                    'estado' => $this->estado($total, $antes),
                ],
                'new_values' => [
                    'obrigacao_id' => $o->id,
                    'empresa_id' => $o->empresa_id,
                    'semana_id' => $apuramento->semana_id,
                    'lancamento_id' => $l->id,
                    'lancamento_criado' => $novo,
                    'natureza' => $natureza,
                    'liquidado' => $this->decimal($pago),
                    'estado' => $estado,
                    'pagamento' => $this->pagamento($p),
                ],
                'ip_address' => $web ? $request->ip() : null,
                'request_method' => $web ? $request->method() : null,
                'request_path' => $web ? Str::limit($request->path(), 1000, '') : null,
            ]);

            abort_unless($log->wasRecentlyCreated, 503);

            return $this->resultado($tenantId, $o, $l, $total, $pago, $pagos, $user, $pid, false);
        });
    }

    private function pagamento(object $p): array
    {
        return [
            'id' => $p->id,
            'conta_id' => $p->conta_id,
            'valor' => $this->decimal($this->centimos($p->valor, false, true)),
            'data_pagamento' => $p->data_pagamento,
            'metodo' => $p->metodo,
            'referencia' => $p->referencia,
            'observacoes' => $p->observacoes,
            'idempotency_key' => $p->idempotency_key,
            'created_by' => $p->created_by,
            'created_at' => $p->created_at,
        ];
    }

    private function resultado(
        string $tenantId,
        object $o,
        ?object $l,
        int $total,
        int $pago,
        array $pagos,
        User $user,
        ?string $pid,
        bool $repetido
    ): array {

        $contas = DB::table('financeiro_contas')->where('tenant_id', $tenantId)
            ->where('empresa_id', $o->empresa_id)
            ->where('ativo', true)->where('moeda', 'EUR')
            ->orderBy('nome')->orderBy('id')->get(['id', 'nome', 'tipo'])->all();

        return [
            'obrigacao_id' => $o->id,
            'empresa_id' => $o->empresa_id,
            'natureza' => $o->natureza,
            'lancamento_id' => $l?->id,
            'total' => $this->decimal($total),
            'liquidado' => $this->decimal($pago),
            'pendente' => $this->decimal($total - $pago),
            'estado' => $this->estado($total, $pago),
            'pagamentos' => $pagos,
            'contas' => $contas,
            'pode_liquidar' => $total > $pago &&
                count($contas) > 0 &&
                $this->permissions->allows($user, 'financeiro', 'configurar', $tenantId),
            'pagamento_id' => $pid,
            'repetido' => $repetido,
        ];
    }

    private function estado(int $total, int $pago): string
    {
        return $total === 0 ? 'saldo_zero'
            : ($pago === $total ? 'liquidado'
                : ($pago > 0 ? 'parcial' : 'pendente'));
    }

    private function centimos(mixed $v, bool $signed = false, bool $persistido = false): int
    {
        if ($persistido && is_float($v) && DB::getDriverName() === 'sqlite') {
            $v = sprintf('%.2F', $v);
        }

        if ($persistido && is_int($v)) {
            $v = $v.'.00';
        }

        if (!is_string($v) || !preg_match('/^'.($signed ? '-?' : '').'\d{1,13}(?:\.\d{1,2})?$/D', $v)) {
            $this->falhar('valor', 'Montante inválido.');
        }

        $negative = str_starts_with($v, '-');

        [$i, $d] = array_pad(explode('.', ltrim($v, '-')), 2, '');

        $n = (int) $i * 100 + (int) str_pad($d, 2, '0', STR_PAD_RIGHT);

        if ($n > self::LIMITE) {
            $this->falhar('valor', 'Limite monetário excedido.');
        }

        return $negative ? -$n : $n;
    }

    private function decimal(int $n): string
    {
        return intdiv($n, 100).'.'.str_pad((string) ($n % 100), 2, '0', STR_PAD_LEFT);
    }

    private function falhar(string $campo, string $mensagem): never
    {
        throw ValidationException::withMessages([$campo => $mensagem]);
    }
}
