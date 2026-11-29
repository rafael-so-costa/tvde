<?php

use App\Models\FinanceiroApuramento;
use App\Models\FinanceiroItem;
use App\Models\FinanceiroRubrica;
use App\Models\FinanceiroSemana;
use App\Models\Motorista;
use App\Models\Tenant;
use App\Services\FinanceiroSemanaService;
use App\Support\FinanceiroRubricaCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function fin2aTenant(string $slug): Tenant
{
    return Tenant::create([
        'nome' => 'Financeiro '.$slug,
        'slug' => $slug,
        'ativo' => true,
    ]);
}

function fin2aSemana(Tenant $tenant): FinanceiroSemana
{
    $periodo = app(FinanceiroSemanaService::class)
        ->periodo('2026-11-22');

    $semana = new FinanceiroSemana($periodo);
    $semana->tenant_id = $tenant->id;
    $semana->save();

    return $semana;
}

function fin2aMotorista(
    Tenant $tenant,
    string $nif
): Motorista {
    $motorista = new Motorista([
        'nome_completo' => 'Motorista '.$nif,
        'nif' => $nif,
        'email' => $nif.'@fin2a.test',
    ]);

    $motorista->tenant_id = $tenant->id;
    $motorista->save();

    return $motorista;
}

function fin2aRubrica(
    Tenant $tenant,
    string $codigo,
    string $natureza = 'credito'
): FinanceiroRubrica {
    $rubrica = new FinanceiroRubrica([
        'codigo' => $codigo,
        'nome' => ucfirst($codigo),
        'natureza' => $natureza,
    ]);

    $rubrica->tenant_id = $tenant->id;
    $rubrica->save();

    return $rubrica;
}

function fin2aApuramento(
    Tenant $tenant,
    FinanceiroSemana $semana,
    Motorista $motorista
): FinanceiroApuramento {
    $apuramento = new FinanceiroApuramento([
        'semana_id' => $semana->id,
        'motorista_id' => $motorista->id,
    ]);

    $apuramento->tenant_id = $tenant->id;
    $apuramento->save();

    return $apuramento;
}

function fin2aItem(
    Tenant $tenant,
    FinanceiroApuramento $apuramento,
    FinanceiroRubrica $rubrica,
    array $extra = []
): FinanceiroItem {
    $item = new FinanceiroItem(array_merge([
        'apuramento_id' => $apuramento->id,
        'rubrica_id' => $rubrica->id,
        'valor' => '150.00',
        'descricao' => 'Viagens da semana',
        'data_referencia' => '2026-11-20',
        'origem_tipo' => 'manual',
    ], $extra));

    $item->tenant_id = $tenant->id;
    $item->save();

    return $item;
}

test('fin2a cria tabelas de apuramento semanal', function (): void {
    foreach ([
        'financeiro_semanas',
        'financeiro_rubricas',
        'financeiro_apuramentos',
        'financeiro_itens',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
        expect(Schema::hasColumn($table, 'tenant_id'))->toBeTrue();
    }
});

test('fin2a calcula semanas ISO e passagem de ano', function (): void {
    $service = app(FinanceiroSemanaService::class);

    expect($service->periodo('2026-11-22'))->toBe([
        'ano_iso' => 2026,
        'numero_semana' => 47,
        'data_inicio' => '2026-11-16',
        'data_fim' => '2026-11-22',
    ]);

    expect($service->periodo('2027-01-01'))->toBe([
        'ano_iso' => 2026,
        'numero_semana' => 53,
        'data_inicio' => '2026-12-28',
        'data_fim' => '2027-01-03',
    ]);
});

test('fin2a rejeita datas invalidas', function (): void {
    expect(
        fn() => app(FinanceiroSemanaService::class)
            ->periodo('2026-02-30')
    )->toThrow(ValidationException::class);
});

test('fin2a impede repetir semana no mesmo tenant', function (): void {
    $tenant = fin2aTenant('semana-unica');

    fin2aSemana($tenant);

    expect(
        fn() => fin2aSemana($tenant)
    )->toThrow(QueryException::class);

    expect(FinanceiroSemana::count())->toBe(1);
});

test('fin2a permite a mesma semana em tenants diferentes', function (): void {
    $a = fin2aTenant('semana-a');
    $b = fin2aTenant('semana-b');

    fin2aSemana($a);
    fin2aSemana($b);

    expect(FinanceiroSemana::doTenant($a->id)->count())->toBe(1);
    expect(FinanceiroSemana::doTenant($b->id)->count())->toBe(1);
});

test('fin2a catalogo inclui creditos e descontos', function (): void {
    $items = FinanceiroRubricaCatalog::defaults();

    $codes = array_column($items, 'codigo');

    foreach ([
        'uber',
        'bolt',
        'pop',
        'bonus_internos',
        'comissao',
        'portagens',
        'energia_eletrica',
        'gasoleo',
        'gasolina',
        'manutencao_oficina',
        'multas',
        'taxas',
    ] as $code) {
        expect(in_array($code, $codes, true))->toBeTrue();
    }

    expect(
        count(array_filter(
            $items,
            fn($item) => $item['natureza'] === 'credito'
        ))
    )->toBeGreaterThan(0);

    expect(
        count(array_filter(
            $items,
            fn($item) => $item['natureza'] === 'desconto'
        ))
    )->toBeGreaterThan(0);
});

test('fin2a impede rubrica duplicada no tenant', function (): void {
    $tenant = fin2aTenant('rubrica-unica');

    fin2aRubrica($tenant, 'uber');

    expect(
        fn() => fin2aRubrica($tenant, 'uber')
    )->toThrow(QueryException::class);
});

test('fin2a impede semana de outro tenant no apuramento', function (): void {
    $a = fin2aTenant('isolamento-semana-a');
    $b = fin2aTenant('isolamento-semana-b');

    $semana = fin2aSemana($a);
    $motorista = fin2aMotorista($b, '123456781');

    expect(
        fn() => fin2aApuramento($b, $semana, $motorista)
    )->toThrow(QueryException::class);
});

test('fin2a impede motorista de outro tenant', function (): void {
    $a = fin2aTenant('isolamento-motorista-a');
    $b = fin2aTenant('isolamento-motorista-b');

    $semana = fin2aSemana($a);
    $motorista = fin2aMotorista($b, '123456782');

    expect(
        fn() => fin2aApuramento($a, $semana, $motorista)
    )->toThrow(QueryException::class);
});

test('fin2a permite apenas um apuramento por motorista e semana', function (): void {
    $tenant = fin2aTenant('apuramento-unico');

    $semana = fin2aSemana($tenant);
    $motorista = fin2aMotorista($tenant, '123456783');

    fin2aApuramento($tenant, $semana, $motorista);

    expect(
        fn() => fin2aApuramento($tenant, $semana, $motorista)
    )->toThrow(QueryException::class);
});

test('fin2a impede rubrica de outro tenant no item', function (): void {
    $a = fin2aTenant('isolamento-item-a');
    $b = fin2aTenant('isolamento-item-b');

    $semana = fin2aSemana($a);
    $motorista = fin2aMotorista($a, '123456784');

    $apuramento = fin2aApuramento($a, $semana, $motorista);
    $rubrica = fin2aRubrica($b, 'bolt');

    expect(
        fn() => fin2aItem($a, $apuramento, $rubrica)
    )->toThrow(QueryException::class);
});

test('fin2a impede apuramento de outro tenant no item', function (): void {
    $a = fin2aTenant('isolamento-lancamento-a');
    $b = fin2aTenant('isolamento-lancamento-b');

    $semana = fin2aSemana($a);
    $motorista = fin2aMotorista($a, '123456785');

    $apuramento = fin2aApuramento($a, $semana, $motorista);
    $rubrica = fin2aRubrica($b, 'uber');

    expect(
        fn() => fin2aItem($b, $apuramento, $rubrica)
    )->toThrow(QueryException::class);
});

test('fin2a aceita varios itens por motorista e rubrica', function (): void {
    $tenant = fin2aTenant('varios-itens');

    $semana = fin2aSemana($tenant);
    $motorista = fin2aMotorista($tenant, '123456786');

    $apuramento = fin2aApuramento(
        $tenant,
        $semana,
        $motorista
    );

    $rubrica = fin2aRubrica($tenant, 'uber');

    fin2aItem($tenant, $apuramento, $rubrica, [
        'valor' => '500.00',
        'descricao' => 'Viagens',
    ]);

    fin2aItem($tenant, $apuramento, $rubrica, [
        'valor' => '30.50',
        'descricao' => 'Incentivo',
    ]);

    expect($apuramento->itens()->count())->toBe(2);

    expect(
        number_format(
            (float) $apuramento->itens()->sum('valor'),
            2,
            '.',
            ''
        )
    )->toBe('530.50');
});

test('fin2a impede duplicacao de registo externo', function (): void {
    $tenant = fin2aTenant('importacao-unica');

    $semana = fin2aSemana($tenant);
    $motorista = fin2aMotorista($tenant, '123456787');

    $apuramento = fin2aApuramento(
        $tenant,
        $semana,
        $motorista
    );

    $rubrica = fin2aRubrica($tenant, 'uber');

    $dados = [
        'origem_tipo' => 'integracao',
        'origem_fornecedor' => 'uber',
        'origem_referencia' => 'external-001',
    ];

    fin2aItem($tenant, $apuramento, $rubrica, $dados);

    expect(
        fn() => fin2aItem($tenant, $apuramento, $rubrica, $dados)
    )->toThrow(QueryException::class);

    expect(FinanceiroItem::count())->toBe(1);
});

test('fin2a impede duplicacao por chave idempotente', function (): void {
    $tenant = fin2aTenant('chave-unica');

    $semana = fin2aSemana($tenant);
    $motorista = fin2aMotorista($tenant, '123456788');

    $apuramento = fin2aApuramento(
        $tenant,
        $semana,
        $motorista
    );

    $rubrica = fin2aRubrica($tenant, 'bolt');

    fin2aItem($tenant, $apuramento, $rubrica, [
        'chave_idempotencia' => 'importacao-001',
    ]);

    expect(
        fn() => fin2aItem($tenant, $apuramento, $rubrica, [
            'chave_idempotencia' => 'importacao-001',
        ])
    )->toThrow(QueryException::class);
});