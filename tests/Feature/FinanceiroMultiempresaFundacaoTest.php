<?php

use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function fin6b1Tenant(string $slug): string
{
    return Tenant::create([
        'nome' => 'Financeiro '.$slug,
        'slug' => $slug,
        'ativo' => true,
    ])->id;
}

function fin6b1Empresa(string $tenant): string
{
    $id = (string) Str::uuid();
    DB::table('empresas')->insert([
        'id' => $id,
        'tenant_id' => $tenant,
        'nome_empresa' => 'Empresa teste',
        'nif' => '123456789',
    ]);
    return $id;
}

function fin6b1Conta(string $tenant, ?string $empresa): string
{
    $id = (string) Str::uuid();
    DB::table('financeiro_contas')->insert([
        'id' => $id,
        'tenant_id' => $tenant,
        'empresa_id' => $empresa,
        'nome' => 'Conta '.$id,
        'tipo' => 'banco',
        'moeda' => 'EUR',
    ]);
    return $id;
}

test('fin6b1 permite contas de empresas do mesmo tenant', function (): void {
    $tenant = fin6b1Tenant('fin6b1-validas');
    $a = fin6b1Empresa($tenant);
    $b = fin6b1Empresa($tenant);
    $x = fin6b1Conta($tenant, $a);
    $y = fin6b1Conta($tenant, $b);

    expect(Schema::hasColumn('financeiro_contas', 'empresa_id'))->toBeTrue();
    expect(DB::table('financeiro_contas')->where('id', $x)->value('empresa_id'))->toBe($a);
    expect(DB::table('financeiro_contas')->where('id', $y)->value('empresa_id'))->toBe($b);
});

test('fin6b1 rejeita empresa de outro tenant na criacao e alteracao', function (): void {
    $a = fin6b1Tenant('fin6b1-a');
    $b = fin6b1Tenant('fin6b1-b');
    $empresaA = fin6b1Empresa($a);
    $empresaB = fin6b1Empresa($b);
    $conta = fin6b1Conta($a, $empresaA);

    expect(fn () => fin6b1Conta($a, $empresaB))->toThrow(QueryException::class);
    expect(fn () => DB::table('financeiro_contas')->where('id', $conta)
        ->update(['empresa_id' => $empresaB]))->toThrow(QueryException::class);
    expect(DB::table('financeiro_contas')->where('id', $conta)->value('empresa_id'))->toBe($empresaA);
    expect(DB::table('financeiro_contas')->count())->toBe(1);
});

test('fin6b1 rejeita empresa inexistente', function (): void {
    $tenant = fin6b1Tenant('fin6b1-inexistente');
    expect(fn () => fin6b1Conta($tenant, (string) Str::uuid()))->toThrow(QueryException::class);
    expect(DB::table('financeiro_contas')->count())->toBe(0);
});

test('fin6b1 preserva compatibilidade de contas sem empresa', function (): void {
    $tenant = fin6b1Tenant('fin6b1-legado');
    $conta = fin6b1Conta($tenant, null);
    expect(DB::table('financeiro_contas')->where('id', $conta)->exists())->toBeTrue();
    expect(DB::table('financeiro_contas')->where('id', $conta)->value('empresa_id'))->toBeNull();
});

test('fin6b1 impede eliminar ou transferir empresa com conta associada', function (): void {
    $a = fin6b1Tenant('fin6b1-protegida');
    $b = fin6b1Tenant('fin6b1-destino');
    $empresa = fin6b1Empresa($a);
    fin6b1Conta($a, $empresa);

    expect(fn () => DB::table('empresas')->where('id', $empresa)->delete())->toThrow(QueryException::class);
    expect(fn () => DB::table('empresas')->where('id', $empresa)
        ->update(['tenant_id' => $b]))->toThrow(QueryException::class);
    expect(DB::table('empresas')->where('id', $empresa)->value('tenant_id'))->toBe($a);
});
