<?php

use App\Models\AuditLog;
use App\Models\FinanceiroConta;
use App\Models\Tenant;
use App\Services\FinanceiroContaService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

function fin6b2Tenant(string $slug): string
{
    return Tenant::create([
        'nome' => $slug,
        'slug' => $slug,
        'ativo' => true,
    ])->id;
}

function fin6b2Empresa(string $tenant, bool $ativo = true): string
{
    $id = (string) Str::uuid();

    DB::table('empresas')->insert([
        'id' => $id,
        'tenant_id' => $tenant,
        'nome_empresa' => 'Empresa teste',
        'nif' => '123456789',
        'ativo' => $ativo,
    ]);

    return $id;
}

function fin6b2Dados(string $empresa, array $extra = []): array
{
    return array_replace([
        'empresa_id' => $empresa,
        'nome' => 'Conta principal',
        'tipo' => 'banco',
        'saldo_inicial' => '-12.30',
    ], $extra);
}

function fin6b2Auditoria(string $id)
{
    return AuditLog::query()
        ->where('auditable_type', FinanceiroConta::class)
        ->where('auditable_id', $id);
}

test('fin6b2 cria conta EUR e audita valores exatos', function (): void {
    $tenant = fin6b2Tenant('fin6b2-criar');
    $empresa = fin6b2Empresa($tenant);

    $c = app(FinanceiroContaService::class)
        ->criar($tenant, fin6b2Dados($empresa));

    expect($c->empresa_id)->toBe($empresa)
        ->and($c->tenant_id)->toBe($tenant)
        ->and($c->moeda)->toBe('EUR')
        ->and($c->saldo_inicial)->toBe('-12.30')
        ->and($c->ativo)->toBeTrue();

    $log = fin6b2Auditoria($c->id)->sole();

    expect($log->module)->toBe('financeiro')
        ->and($log->tenant_id)->toBe($tenant)
        ->and($log->action)->toBe('created')
        ->and($log->new_values['empresa_id'])->toBe($empresa)
        ->and($log->new_values['saldo_inicial'])->toBe('-12.30');
});

test('fin6b2 consulta por empresa e isola tenants', function (): void {
    $a = fin6b2Tenant('fin6b2-lista-a');
    $b = fin6b2Tenant('fin6b2-lista-b');

    $ea = fin6b2Empresa($a);
    $eb = fin6b2Empresa($a);
    $ec = fin6b2Empresa($b);

    $s = app(FinanceiroContaService::class);

    $x = $s->criar($a, fin6b2Dados($ea));
    $s->criar($a, fin6b2Dados($eb, ['nome' => 'Outra conta']));
    $y = $s->criar($b, fin6b2Dados($ec));

    expect(count($s->listar($a)))->toBe(2)
        ->and(count($s->listar($a, $ea)))->toBe(1)
        ->and($s->listar($a, $ea)[0]->id)->toBe($x->id)
        ->and($s->listar($a, $ec))->toBe([]);

    expect(fn () => $s->atualizar($a, $y->id, ['ativo' => false]))
        ->toThrow(ModelNotFoundException::class);

    expect($y->fresh()->ativo)->toBeTrue();
});

test('fin6b2 rejeita empresas invalidas ou inativas', function (): void {
    $a = fin6b2Tenant('fin6b2-empresa-a');
    $b = fin6b2Tenant('fin6b2-empresa-b');

    $s = app(FinanceiroContaService::class);

    $eb = fin6b2Empresa($b);
    $inativa = fin6b2Empresa($a, false);

    expect(fn () => $s->criar($a, fin6b2Dados($eb)))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $s->criar($a, fin6b2Dados((string) Str::uuid())))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $s->criar($a, fin6b2Dados($inativa)))
        ->toThrow(ValidationException::class);

    expect(FinanceiroConta::count())->toBe(0);
});

test('fin6b2 valida dados e nomes duplicados', function (): void {
    $t = fin6b2Tenant('fin6b2-dados');
    $e = fin6b2Empresa($t);
    $s = app(FinanceiroContaService::class);

    foreach ([
        ['nome' => ' '],
        ['tipo' => 'invalido'],
        ['saldo_inicial' => '1.001'],
        ['saldo_inicial' => '10000000000000.00'],
        ['saldo_inicial' => 1.25],
        ['moeda' => 'USD'],
        ['tenant_id' => $t],
        ['ativo' => false],
    ] as $invalidos) {

        expect(fn () => $s->criar($t, fin6b2Dados($e, $invalidos)))
            ->toThrow(ValidationException::class);
    }

    $s->criar($t, fin6b2Dados($e));

    expect(fn () => $s->criar($t, fin6b2Dados($e)))
        ->toThrow(ValidationException::class);

    expect(FinanceiroConta::count())->toBe(1);
});

test('fin6b2 protege campos estruturais e audita apenas alteracoes', function (): void {
    $t = fin6b2Tenant('fin6b2-editar');
    $e = fin6b2Empresa($t);

    $s = app(FinanceiroContaService::class);
    $c = $s->criar($t, fin6b2Dados($e));

    foreach ([
        ['empresa_id' => $e],
        ['tipo' => 'caixa'],
        ['moeda' => 'USD'],
        ['saldo_inicial' => '0.00'],
        ['tenant_id' => $t],
        [],
    ] as $invalidos) {

        expect(fn () => $s->atualizar($t, $c->id, $invalidos))
            ->toThrow(ValidationException::class);
    }

    $s->atualizar($t, $c->id, ['nome' => 'Conta principal']);

    expect(fin6b2Auditoria($c->id)->count())->toBe(1);

    $c = $s->atualizar($t, $c->id, [
        'nome' => '{"conta":1}',
        'ativo' => false,
    ]);

    $log = fin6b2Auditoria($c->id)
        ->where('action', 'updated')->sole();

    expect($c->saldo_inicial)->toBe('-12.30')
        ->and($c->ativo)->toBeFalse()
        ->and($log->old_values['ativo'])->toBeTrue()
        ->and($log->new_values['ativo'])->toBeFalse()
        ->and($log->new_values['nome'])->toBe('{"conta":1}');
});

test('fin6b2 desativa conta e protege reativacao de empresa inativa', function (): void {
    $t = fin6b2Tenant('fin6b2-ativa');
    $e = fin6b2Empresa($t);

    $s = app(FinanceiroContaService::class);
    $c = $s->criar($t, fin6b2Dados($e));

    DB::table('empresas')->where('id', $e)
        ->update(['ativo' => false]);

    expect($s->atualizar($t, $c->id, ['ativo' => false])->ativo)
        ->toBeFalse();

    expect(fn () => $s->atualizar($t, $c->id, ['ativo' => true]))
        ->toThrow(ValidationException::class);

    DB::table('empresas')->where('id', $e)
        ->update(['ativo' => true]);

    expect($s->atualizar($t, $c->id, ['ativo' => true])->ativo)
        ->toBeTrue();
});

test('fin6b2 preserva consulta de contas legadas sem empresa', function (): void {
    $t = fin6b2Tenant('fin6b2-legado');

    $c = new FinanceiroConta([
        'nome' => 'Legada',
        'tipo' => 'banco',
    ]);

    $c->tenant_id = $t;
    $c->save();

    $s = app(FinanceiroContaService::class);

    expect($s->listar($t)[0]->empresa_id)->toBeNull();

    expect(fn () => $s->atualizar($t, $c->id, ['ativo' => false]))
        ->toThrow(ValidationException::class);
});

test('fin6b2 falha de auditoria reverte criacao e alteracao', function (): void {
    $t = fin6b2Tenant('fin6b2-audit');
    $e = fin6b2Empresa($t);
    $s = app(FinanceiroContaService::class);

    $trigger = "CREATE TRIGGER fin6b2_fail BEFORE INSERT ON audit_logs WHEN NEW.module = 'financeiro' BEGIN SELECT RAISE(ABORT, 'audit failure'); END";

    DB::unprepared($trigger);

    try {
        expect(fn () => $s->criar($t, fin6b2Dados($e)))
            ->toThrow(QueryException::class);

        expect(FinanceiroConta::count())->toBe(0);
    } finally {
        DB::unprepared('DROP TRIGGER fin6b2_fail');
    }

    $c = $s->criar($t, fin6b2Dados($e));

    DB::unprepared($trigger);

    try {
        expect(fn () => $s->atualizar($t, $c->id, ['ativo' => false]))
            ->toThrow(QueryException::class);

        expect($c->fresh()->ativo)->toBeTrue();
        expect(fin6b2Auditoria($c->id)->count())->toBe(1);
    } finally {
        DB::unprepared('DROP TRIGGER fin6b2_fail');
    }
});

test('fin6b2 bloqueia servico sem migration registada', function (): void {
    $t = fin6b2Tenant('fin6b2-schema');

    DB::table('migrations')
        ->where('migration', '2026_12_06_120001_add_empresa_to_financeiro_contas')
        ->delete();

    expect(fn () => app(FinanceiroContaService::class)->listar($t))
        ->toThrow(HttpException::class);
});
