<?php

namespace App\Services;

use App\Models\FinanceiroApuramento;
use App\Models\FinanceiroItem;
use App\Models\FinanceiroSemana;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FinanceiroImputacaoContextoService
{
    public function __construct(private PermissionService $permissions) {}

    public function consultar(string $tenantId, string $itemId, User $actor): array
    {
        return DB::transaction(function () use ($tenantId, $itemId, $actor): array {
            $tenant = Tenant::query()->whereKey($tenantId)->sharedLock()->firstOrFail();
            $user = User::query()->findOrFail($actor->id);
            abort_unless($tenant->ativo && $user->ativo && (
                $user->isSuperAdmin() || TenantUser::query()
                    ->where('tenant_id', $tenantId)->where('user_id', $user->id)
                    ->where('status', 'ativo')->exists()
            ) && $this->permissions->allows($user, 'financeiro', 'visualizar', $tenantId), 403);

            abort_unless(
                Schema::hasTable('financeiro_item_imputacoes') &&
                Schema::hasTable('financeiro_item_eventos') &&
                Schema::hasTable('migrations') &&
                DB::table('migrations')->where('migration', '2026_12_06_210001_create_financeiro_item_imputacoes_table')->exists(),
                503, 'A imputação financeira ainda não está disponível.'
            );

            $item = FinanceiroItem::query()->doTenant($tenantId)->findOrFail($itemId);
            $apuramento = FinanceiroApuramento::query()->doTenant($tenantId)->findOrFail($item->apuramento_id);
            $semana = FinanceiroSemana::query()->doTenant($tenantId)->findOrFail($apuramento->semana_id);
            $data = $item->data_referencia->toDateString();

            $empresas = DB::table('empresas')->where('tenant_id', $tenantId)
                ->orderBy('nome_empresa')->orderBy('id')->get(['id', 'nome_empresa', 'ativo']);

            $contratos = DB::table('contratos as c')
                ->join('empresas as e', function ($join): void {
                    $join->on('e.id', '=', 'c.empresa_id')->on('e.tenant_id', '=', 'c.tenant_id');
                })
                ->where('c.tenant_id', $tenantId)
                ->where('c.motorista_id', $apuramento->motorista_id)
                ->where('c.status', 'assinado')->whereNotNull('c.data_assinatura')
                ->whereDate('c.data_assinatura', '<=', $data)
                ->whereDate('c.data_inicio', '<=', $data)
                ->where(fn ($q) => $q->whereNull('c.data_fim')->orWhereDate('c.data_fim', '>=', $data))
                ->select('c.empresa_id', 'c.tipo')->distinct()->orderBy('c.tipo')->get()->groupBy('empresa_id');

            $lista = $empresas->map(fn ($e): array => [
                'id' => $e->id,
                'nome_empresa' => $e->nome_empresa,
                'ativo' => (bool) $e->ativo,
                'tipos_contrato_encontrados' => $contratos->get($e->id, collect())->pluck('tipo')->values()->all(),
            ])->values()->all();

            $atual = DB::table('financeiro_item_imputacoes')->where('tenant_id', $tenantId)
                ->where('item_id', $item->id)->first(['id', 'empresa_id', 'motivo']);

            return [
                'item_id' => $item->id,
                'data_referencia' => $data,
                'estado_semana' => $semana->estado,
                'editavel' => in_array($semana->estado, ['aberta', 'em_conferencia'], true)
                    && $apuramento->estado === 'aberto' && $item->estado === 'pendente'
                    && $this->permissions->allows($user, 'financeiro', 'configurar', $tenantId),
                'empresas' => $lista,
                'imputacao' => $atual,
                'confirmacao_manual_obrigatoria' => true,
            ];
        });
    }
}
