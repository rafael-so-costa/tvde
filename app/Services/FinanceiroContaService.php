<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\FinanceiroConta;
use App\Models\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class FinanceiroContaService
{
    private function pronto(): void
    {
        abort_unless(
            Schema::hasColumn('financeiro_contas', 'empresa_id')
            && Schema::hasTable('migrations')
            && DB::table('migrations')->where(
                'migration',
                '2026_12_06_120001_add_empresa_to_financeiro_contas'
            )->exists(),
            503,
            'A gestão de contas financeiras ainda não está disponível.'
        );
    }

    private function somente(array $dados, array $campos): void
    {
        if (array_diff(array_keys($dados), $campos) !== []) {
            throw ValidationException::withMessages([
                'dados' => 'Existem campos não autorizados.',
            ]);
        }
    }

    private function empresaAtiva(string $tenant, string $empresa): void
    {
        $model = Empresa::query()->where('tenant_id', $tenant)
            ->whereKey($empresa)->lockForUpdate()->firstOrFail();

        if (!$model->ativo) {
            throw ValidationException::withMessages([
                'empresa_id' => 'A empresa está inativa.',
            ]);
        }
    }

    public function listar(string $tenant, ?string $empresa = null): array
    {
        $this->pronto();

        return FinanceiroConta::doTenant($tenant)
            ->when($empresa !== null, fn ($q) => $q->where('empresa_id', $empresa))
            ->withExists('pagamentos')->orderBy('nome')->orderBy('id')
            ->get()->all();
    }

    public function criar(string $tenant, array $dados): FinanceiroConta
    {
        $this->pronto();
        $this->somente($dados, ['empresa_id', 'nome', 'tipo', 'saldo_inicial']);

        if (is_string($dados['nome'] ?? null)) {
            $dados['nome'] = trim($dados['nome']);
        }

        $v = Validator::make($dados, [
            'empresa_id' => ['required', 'uuid'],
            'nome' => ['required', 'string', 'max:120'],
            'tipo' => ['required', 'in:banco,caixa,outro'],
            'saldo_inicial' => ['required', 'string', 'regex:/^-?\d{1,13}(?:\.\d{1,2})?$/D'],
        ])->validate();

        try {
            return DB::transaction(function () use ($tenant, $v): FinanceiroConta {
                Tenant::query()->whereKey($tenant)->lockForUpdate()->firstOrFail();

                $this->empresaAtiva($tenant, $v['empresa_id']);

                $conta = new FinanceiroConta([
                    'nome' => $v['nome'],
                    'tipo' => $v['tipo'],
                    'moeda' => 'EUR',
                    'saldo_inicial' => $v['saldo_inicial'],
                    'ativo' => true,
                ]);

                $conta->tenant_id = $tenant;
                $conta->empresa_id = $v['empresa_id'];

                abort_unless($conta->save(), 503);

                return $conta->refresh();
            });
        } catch (UniqueConstraintViolationException $e) {
            if (FinanceiroConta::doTenant($tenant)->where('nome', $v['nome'])->exists()) {
                throw ValidationException::withMessages([
                    'nome' => 'Já existe uma conta com este nome.',
                ]);
            }

            throw $e;
        }
    }

    public function atualizar(string $tenant, string $id, array $dados): FinanceiroConta
    {
        $this->pronto();
        $this->somente($dados, ['nome', 'ativo']);

        if ($dados === []) {
            throw ValidationException::withMessages([
                'dados' => 'Indique os campos a alterar.',
            ]);
        }

        if (is_string($dados['nome'] ?? null)) {
            $dados['nome'] = trim($dados['nome']);
        }

        $v = Validator::make($dados, [
            'nome' => ['sometimes', 'required', 'string', 'max:120'],
            'ativo' => ['sometimes', 'required', 'boolean'],
        ])->validate();

        try {
            return DB::transaction(function () use ($tenant, $id, $v): FinanceiroConta {
                Tenant::query()->whereKey($tenant)->lockForUpdate()->firstOrFail();

                $conta = FinanceiroConta::doTenant($tenant)->whereKey($id)
                    ->lockForUpdate()->firstOrFail();

                if ($conta->empresa_id === null) {
                    throw ValidationException::withMessages([
                        'empresa_id' => 'Conta sem empresa atribuída.',
                    ]);
                }

                if (array_key_exists('ativo', $v) && (bool) $v['ativo']) {
                    $this->empresaAtiva($tenant, $conta->empresa_id);
                }

                $conta->fill($v);

                if ($conta->isDirty()) {
                    abort_unless($conta->save(), 503);
                }

                return $conta->refresh();
            });
        } catch (UniqueConstraintViolationException $e) {
            if (isset($v['nome']) && FinanceiroConta::doTenant($tenant)
                ->where('nome', $v['nome'])->where('id', '<>', $id)->exists()) {
                throw ValidationException::withMessages([
                    'nome' => 'Já existe uma conta com este nome.',
                ]);
            }

            throw $e;
        }
    }
}
