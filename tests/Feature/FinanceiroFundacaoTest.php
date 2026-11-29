<?php

use App\Models\FinanceiroCategoria;
use App\Models\FinanceiroConta;
use App\Models\FinanceiroLancamento;
use App\Models\FinanceiroPagamento;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function fin2Tenant(string $slug): Tenant
{
    return Tenant::create([
        'nome' => 'Empresa '.$slug,
        'slug' => $slug,
        'ativo' => true,
    ]);
}

function fin2Conta(Tenant $tenant): FinanceiroConta
{
    $conta = new FinanceiroConta([
        'nome' => 'Conta principal',
        'tipo' => 'banco',
        'moeda' => 'EUR',
    ]);

    $conta->tenant_id = $tenant->id;
    $conta->save();

    return $conta;
}

function fin2Categoria(Tenant $tenant): FinanceiroCategoria
{
    $categoria = new FinanceiroCategoria([
        'nome' => 'Aluguer',
        'tipo' => 'receita',
    ]);

    $categoria->tenant_id = $tenant->id;
    $categoria->save();

    return $categoria;
}

function fin2Lancamento(
    Tenant $tenant,
    ?FinanceiroCategoria $categoria = null,
    array $overrides = []
): FinanceiroLancamento {
    $lancamento = new FinanceiroLancamento(array_merge([
        'categoria_id' => $categoria?->id,
        'tipo' => 'receita',
        'descricao' => 'Aluguer semanal',
        'valor' => '100.00',
        'data_emissao' => '2026-11-22',
        'data_vencimento' => '2026-11-30',
    ], $overrides));

    $lancamento->tenant_id = $tenant->id;
    $lancamento->save();

    return $lancamento;
}

function fin2Pagamento(
    Tenant $tenant,
    FinanceiroLancamento $lancamento,
    FinanceiroConta $conta,
    array $overrides = []
): FinanceiroPagamento {
    $pagamento = new FinanceiroPagamento(array_merge([
        'lancamento_id' => $lancamento->id,
        'conta_id' => $conta->id,
        'valor' => '25.00',
        'data_pagamento' => '2026-11-22',
        'metodo' => 'transferencia',
    ], $overrides));

    $pagamento->tenant_id = $tenant->id;
    $pagamento->save();

    return $pagamento;
}

test('fin2 cria quatro tabelas financeiras', function (): void {
    foreach ([
        'financeiro_contas',
        'financeiro_categorias',
        'financeiro_lancamentos',
        'financeiro_pagamentos',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
        expect(Schema::hasColumn($table, 'tenant_id'))->toBeTrue();
    }
});

test('fin2 consulta contas apenas do tenant indicado', function (): void {
    $a = fin2Tenant('fin2-a');
    $b = fin2Tenant('fin2-b');

    fin2Conta($a);
    fin2Conta($b);

    expect(FinanceiroConta::doTenant($a->id)->count())->toBe(1);
    expect(FinanceiroConta::doTenant($b->id)->count())->toBe(1);
    expect(FinanceiroConta::count())->toBe(2);
});

test('fin2 impede categoria de outro tenant no lancamento', function (): void {
    $a = fin2Tenant('fin2-ca');
    $b = fin2Tenant('fin2-cb');

    $categoria = fin2Categoria($a);

    expect(
        fn() => fin2Lancamento($b, $categoria)
    )->toThrow(QueryException::class);

    expect(FinanceiroLancamento::count())->toBe(0);
});

test('fin2 impede pagamento de lancamento de outro tenant', function (): void {
    $a = fin2Tenant('fin2-la');
    $b = fin2Tenant('fin2-lb');

    $lancamento = fin2Lancamento($a);
    $conta = fin2Conta($b);

    expect(
        fn() => fin2Pagamento($b, $lancamento, $conta)
    )->toThrow(QueryException::class);

    expect(FinanceiroPagamento::count())->toBe(0);
});

test('fin2 impede utilizar conta de outro tenant', function (): void {
    $a = fin2Tenant('fin2-pa');
    $b = fin2Tenant('fin2-pb');

    $lancamento = fin2Lancamento($a);
    $conta = fin2Conta($b);

    expect(
        fn() => fin2Pagamento($a, $lancamento, $conta)
    )->toThrow(QueryException::class);

    expect(FinanceiroPagamento::count())->toBe(0);
});

test('fin2 impede importar a mesma origem duas vezes', function (): void {
    $tenant = fin2Tenant('fin2-origem');
    $source = (string) Str::uuid();

    fin2Lancamento($tenant, null, [
        'origem_tipo' => 'contrato',
        'origem_id' => $source,
    ]);

    expect(
        fn() => fin2Lancamento($tenant, null, [
            'origem_tipo' => 'contrato',
            'origem_id' => $source,
        ])
    )->toThrow(QueryException::class);

    expect(FinanceiroLancamento::count())->toBe(1);
});

test('fin2 pagamentos parciais mantem precisao monetaria', function (): void {
    $tenant = fin2Tenant('fin2-parcial');

    $lancamento = fin2Lancamento($tenant);
    $conta = fin2Conta($tenant);

    fin2Pagamento($tenant, $lancamento, $conta, [
        'valor' => '25.50',
    ]);

    fin2Pagamento($tenant, $lancamento, $conta, [
        'valor' => '30.25',
    ]);

    expect($lancamento->fresh()->valor)->toBe('100.00');

    expect(
        $lancamento->pagamentos()->count()
    )->toBe(2);

    expect(
        number_format(
            (float) $lancamento->pagamentos()->sum('valor'),
            2,
            '.',
            ''
        )
    )->toBe('55.75');
});

test('fin2 impede pagamento duplicado por chave idempotente', function (): void {
    $tenant = fin2Tenant('fin2-idempotencia');
    $lancamento = fin2Lancamento($tenant);
    $conta = fin2Conta($tenant);

    fin2Pagamento($tenant, $lancamento, $conta, [
        'idempotency_key' => 'pagamento-001',
    ]);

    expect(
        fn() => fin2Pagamento($tenant, $lancamento, $conta, [
            'idempotency_key' => 'pagamento-001',
        ])
    )->toThrow(QueryException::class);

    expect(FinanceiroPagamento::count())->toBe(1);
});