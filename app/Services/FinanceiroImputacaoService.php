<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\FinanceiroApuramento;
use App\Models\FinanceiroItem;
use App\Models\FinanceiroSemana;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FinanceiroImputacaoService
{
    public function __construct(private PermissionService $permissions) {}

    public function atribuir(string $tenantId, string $itemId, string $empresaId, string $motivo, User $actor): object
    {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 2000) {
            throw ValidationException::withMessages(['motivo' => 'Indique o motivo da imputacao.']);
        }

        abort_unless(
            Schema::hasTable('financeiro_item_imputacoes') &&
            Schema::hasTable('financeiro_item_eventos') &&
            Schema::hasTable('migrations') &&
            DB::table('migrations')->where('migration', '2026_12_06_210001_create_financeiro_item_imputacoes_table')->exists(),
            503, 'A imputacao financeira ainda nao esta disponivel.'
        );

        return DB::transaction(function () use ($tenantId, $itemId, $empresaId, $motivo, $actor): object {
            $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $user = User::query()->findOrFail($actor->id);

            abort_unless($tenant->ativo && $user->ativo && (
                $user->isSuperAdmin() || TenantUser::query()
                    ->where('tenant_id', $tenantId)->where('user_id', $user->id)
                    ->where('status', 'ativo')->exists()
            ) && $this->permissions->allows($user, 'financeiro', 'configurar', $tenantId), 403);

            $original = FinanceiroItem::query()->doTenant($tenantId)->findOrFail($itemId);
            $apuramento = FinanceiroApuramento::query()->doTenant($tenantId)->findOrFail($original->apuramento_id);
            $semana = FinanceiroSemana::query()->doTenant($tenantId)->whereKey($apuramento->semana_id)->lockForUpdate()->firstOrFail();

            $apuramento = FinanceiroApuramento::query()->doTenant($tenantId)->whereKey($apuramento->id)
                ->where('semana_id', $semana->id)->lockForUpdate()->firstOrFail();

            $item = FinanceiroItem::query()->doTenant($tenantId)->whereKey($itemId)
                ->where('apuramento_id', $apuramento->id)->lockForUpdate()->firstOrFail();

            if (!in_array($semana->estado, ['aberta', 'em_conferencia'], true) || $apuramento->estado !== 'aberto' || $item->estado !== 'pendente') {
                throw ValidationException::withMessages(['item' => 'A imputacao exige um movimento pendente numa semana aberta ou em conferencia.']);
            }

            $empresa = Empresa::query()->where('tenant_id', $tenantId)->whereKey($empresaId)->lockForUpdate()->firstOrFail();

            if (!$empresa->ativo) {
                throw ValidationException::withMessages(['empresa_id' => 'Selecione uma empresa ativa.']);
            }

            $tenantId = $tenant->id;
            $itemId = $item->id;
            $empresaId = $empresa->id;

            $query = fn () => DB::table('financeiro_item_imputacoes')
                ->where('tenant_id', $tenantId)->where('item_id', $itemId);

            $antes = $query()->lockForUpdate()->first();

            if ($antes && $antes->empresa_id === $empresaId && $antes->motivo === $motivo) {
                return $antes;
            }

            $dados = [
                'empresa_id' => $empresaId,
                'motivo' => $motivo,
                'atribuido_por' => $user->id,
                'updated_at' => now(),
            ];

            if ($antes) {
                $query()->update($dados);
            } else {
                DB::table('financeiro_item_imputacoes')->insert($dados + [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'item_id' => $itemId,
                    'created_at' => now(),
                ]);
            }

            $depois = $query()->first();

            if (!$depois) {
                throw new \RuntimeException('Imputacao nao persistida.');
            }

            $snapshot = static fn (object $row): array => [
                'imputacao_id' => $row->id,
                'empresa_id' => $row->empresa_id,
                'motivo' => $row->motivo,
                'atribuido_por' => $row->atribuido_por,
            ];

            $ok = DB::table('financeiro_item_eventos')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'item_id' => $itemId,
                'acao' => $antes ? 'imputacao_alterada' : 'imputacao_atribuida',
                'user_id' => $user->id,
                'dados_antes' => $antes ? json_encode($snapshot($antes), JSON_THROW_ON_ERROR) : null,
                'dados_depois' => json_encode($snapshot($depois), JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            if (!$ok) {
                throw new \RuntimeException('Auditoria de imputacao nao persistida.');
            }

            return $depois;
        });
    }
}
