<?php

use App\Models\AuditLog;
use App\Models\FinanceiroConta;
use App\Models\Permission;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\FinanceiroContaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function fin6apiTenant(string $slug): Tenant
{
    return Tenant::create(['nome' => $slug, 'slug' => $slug, 'ativo' => true]);
}

function fin6apiLogin($test, Tenant $t, string $nivel): User
{
    $user = User::factory()->create([
        'password' => Hash::make('SenhaTeste123!'), 'ativo' => true,
    ]);
    TenantUser::create([
        'tenant_id' => $t->id, 'user_id' => $user->id,
        'status' => 'ativo', 'principal' => true,
    ]);
    if ($nivel !== 'nenhum') {
        $p = Permission::firstOrCreate(['codigo' => 'financeiro'], [
            'modulo' => 'financeiro', 'nome' => 'Financeiro',
        ]);
        UserPermission::create([
            'user_id' => $user->id, 'tenant_id' => $t->id,
            'permission_id' => $p->id, 'nivel' => $nivel,
        ]);
    }
    $test->postJson('/login', [
        'email' => $user->email, 'password' => 'SenhaTeste123!',
    ])->assertOk();
    return $user;
}

function fin6apiHeaders(): array
{
    return ['Origin' => 'http://localhost:8000', 'Referer' => 'http://localhost:8000/', 'Accept' => 'application/json'];
}

function fin6apiEmpresa(Tenant $t, bool $ativo = true): string
{
    $id = (string) Str::uuid();
    DB::table('empresas')->insert([
        'id' => $id, 'tenant_id' => $t->id, 'nome_empresa' => 'Empresa '.$id,
        'nif' => '123456789', 'ativo' => $ativo,
    ]);
    return $id;
}

function fin6apiDados(string $empresa, array $extra = []): array
{
    return array_replace([
        'empresa_id' => $empresa, 'nome' => 'Conta principal',
        'tipo' => 'banco', 'saldo_inicial' => '-12.30',
    ], $extra);
}

test('fin6api exige autenticacao nas quatro rotas', function (): void {
    $url = '/api/financeiro/contas';
    $this->withHeaders(fin6apiHeaders())->getJson($url)->assertUnauthorized();
    $this->getJson($url.'/empresas')->assertUnauthorized();
    $this->postJson($url, [])->assertUnauthorized();
    $this->patchJson($url.'/'.Str::uuid(), [])->assertUnauthorized();
});

test('fin6api exige permissao financeira', function (): void {
    fin6apiLogin($this, fin6apiTenant('fin6api-sem'), 'nenhum');
    $url = '/api/financeiro/contas';
    $this->withHeaders(fin6apiHeaders())->getJson($url)->assertForbidden();
    $this->getJson($url.'/empresas')->assertForbidden();
    $this->postJson($url, [])->assertForbidden();
    $this->patchJson($url.'/'.Str::uuid(), [])->assertForbidden();
});

test('fin6api visualizar permite consultar mas nao escrever', function (): void {
    $t = fin6apiTenant('fin6api-leitura');
    $e = fin6apiEmpresa($t);
    $c = app(FinanceiroContaService::class)->criar($t->id, fin6apiDados($e));
    fin6apiLogin($this, $t, 'visualizar');
    $url = '/api/financeiro/contas';
    $this->withHeaders(fin6apiHeaders())->getJson($url)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($url.'/empresas')->assertOk()->assertJsonCount(1, 'data');
    $this->postJson($url, fin6apiDados($e))->assertForbidden();
    $this->patchJson($url.'/'.$c->id, ['ativo' => false])->assertForbidden();
    expect($c->fresh()->ativo)->toBeTrue();
});

test('fin6api cria edita e identifica autor da auditoria', function (): void {
    $t = fin6apiTenant('fin6api-escrita');
    $e = fin6apiEmpresa($t);
    $u = fin6apiLogin($this, $t, 'configurar');
    $url = '/api/financeiro/contas';
    $id = $this->withHeaders(fin6apiHeaders())->postJson($url, fin6apiDados($e))
        ->assertCreated()->assertJsonPath('data.empresa_id', $e)
        ->assertJsonPath('data.saldo_inicial', '-12.30')->assertJsonPath('data.moeda', 'EUR')->json('data.id');
    $this->patchJson($url.'/'.$id, ['nome' => 'Renomeada', 'ativo' => false])
        ->assertOk()->assertJsonPath('data.nome', 'Renomeada')->assertJsonPath('data.ativo', false);
    $this->patchJson($url.'/'.$id, ['ativo' => true])->assertOk()->assertJsonPath('data.ativo', true);
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.tem_pagamentos', false);
    expect(AuditLog::query()->where('auditable_type', FinanceiroConta::class)
        ->where('auditable_id', $id)->where('actor_user_id', $u->id)->count())->toBe(3);
});

test('fin6api filtra empresas e contas sem expor outro tenant', function (): void {
    $a = fin6apiTenant('fin6api-a'); $b = fin6apiTenant('fin6api-b');
    $ea = fin6apiEmpresa($a); $eb = fin6apiEmpresa($b); $ei = fin6apiEmpresa($a, false);
    $s = app(FinanceiroContaService::class);
    $ca = $s->criar($a->id, fin6apiDados($ea)); $cb = $s->criar($b->id, fin6apiDados($eb));
    fin6apiLogin($this, $a, 'configurar');
    $url = '/api/financeiro/contas';
    $this->withHeaders(fin6apiHeaders())->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ca->id);
    $this->getJson($url.'?empresa_id='.$eb)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($url.'?empresa_id='.$ea)->assertOk()->assertJsonCount(1, 'data');
    $empresas = $this->getJson($url.'/empresas')->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect(array_column($empresas, 'id'))->toContain($ea, $ei)->not->toContain($eb);
    foreach ($empresas as $empresa) {
        expect(array_keys($empresa))->toBe(['id', 'nome_empresa', 'ativo']);
    }
    $this->postJson($url, fin6apiDados($eb))->assertNotFound();
    $this->patchJson($url.'/'.$cb->id, ['ativo' => false])->assertNotFound();
    expect($cb->fresh()->ativo)->toBeTrue();
});

test('fin6api rejeita campos protegidos e valores invalidos', function (): void {
    $t = fin6apiTenant('fin6api-validacao'); $e = fin6apiEmpresa($t);
    fin6apiLogin($this, $t, 'configurar'); $url = '/api/financeiro/contas';
    $this->withHeaders(fin6apiHeaders())->postJson($url, fin6apiDados($e, ['saldo_inicial' => 1.25]))->assertUnprocessable();
    $this->postJson($url, fin6apiDados($e, ['tenant_id' => $t->id]))->assertUnprocessable();
    $this->getJson($url.'?tenant_id='.$t->id)->assertUnprocessable();
    $this->getJson($url.'?empresa_id=invalida')->assertUnprocessable();
    $id = $this->postJson($url, fin6apiDados($e))->assertCreated()->json('data.id');
    $this->postJson($url, fin6apiDados($e))->assertUnprocessable();
    $this->patchJson($url.'/'.$id, ['saldo_inicial' => '0.00'])->assertUnprocessable();
    $this->patchJson($url.'/'.$id, ['empresa_id' => $e])->assertUnprocessable();
    expect(FinanceiroConta::findOrFail($id)->saldo_inicial)->toBe('-12.30');
});

test('fin6api sem migration bloqueia contas mas preserva semanas', function (): void {
    $t = fin6apiTenant('fin6api-schema'); $e = fin6apiEmpresa($t);
    fin6apiLogin($this, $t, 'configurar');
    DB::table('migrations')->where('migration', '2026_12_06_120001_add_empresa_to_financeiro_contas')->delete();
    $url = '/api/financeiro/contas';
    $this->withHeaders(fin6apiHeaders())->getJson($url)->assertStatus(503);
    $this->postJson($url, fin6apiDados($e))->assertStatus(503);
    $this->patchJson($url.'/'.Str::uuid(), ['ativo' => false])->assertStatus(503);
    $this->getJson('/api/financeiro/semanas?ano=2026')->assertOk();
});

test('fin6api nao disponibiliza eliminacao de contas', function (): void {
    $t = fin6apiTenant('fin6api-delete'); $e = fin6apiEmpresa($t);
    $c = app(FinanceiroContaService::class)->criar($t->id, fin6apiDados($e));
    fin6apiLogin($this, $t, 'configurar');
    $this->withHeaders(fin6apiHeaders())->deleteJson('/api/financeiro/contas/'.$c->id)->assertStatus(405);
    expect($c->fresh())->not->toBeNull();
});
