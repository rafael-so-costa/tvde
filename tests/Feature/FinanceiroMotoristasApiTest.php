<?php

use App\Models\Motorista;
use App\Models\Permission;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function fin4aTenant(string $slug): Tenant
{
    return Tenant::create([
        'nome' => $slug,
        'slug' => $slug,
        'ativo' => true,
    ]);
}

function fin4aLogin($test, Tenant $tenant, bool $permitido): void
{
    $user = User::factory()->create([
        'password' => Hash::make('SenhaTeste123!'),
        'ativo' => true,
    ]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'status' => 'ativo',
        'principal' => true,
    ]);

    if ($permitido) {
        $permission = Permission::firstOrCreate(
            ['codigo' => 'financeiro'],
            [
                'nome' => 'Financeiro',
                'modulo' => 'financeiro',
            ]
        );

        UserPermission::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'permission_id' => $permission->id,
            'nivel' => 'visualizar',
        ]);
    }

    $test->postJson('/login', [
        'email' => $user->email,
        'password' => 'SenhaTeste123!',
    ])->assertOk();

    $test->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ]);
}

function fin4aMotorista(
    Tenant $tenant,
    string $nome,
    string $nif,
    bool $ativo
): Motorista {
    $motorista = new Motorista([
        'nome_completo' => $nome,
        'nif' => $nif,
        'email' => $nif.'@fin4a.test',
    ]);

    $motorista->tenant_id = $tenant->id;
    $motorista->ativo = $ativo;
    $motorista->save();

    return $motorista;
}

test('fin4a exige autenticacao', function (): void {
    $this->getJson('/api/financeiro/motoristas')
        ->assertUnauthorized();
});

test('fin4a exige permissao financeira', function (): void {
    $tenant = fin4aTenant('fin4a-sem-permissao');

    fin4aLogin($this, $tenant, false);

    $this->getJson('/api/financeiro/motoristas')
        ->assertForbidden();
});

test('fin4a lista apenas motoristas do tenant atual', function (): void {
    $a = fin4aTenant('fin4a-empresa-a');
    $b = fin4aTenant('fin4a-empresa-b');

    $bruno = fin4aMotorista(
        $a, 'Bruno Teste', '123456781', false
    );

    $ana = fin4aMotorista(
        $a, 'Ana Teste', '123456782', true
    );

    $externo = fin4aMotorista(
        $b, 'Outro Tenant', '123456783', true
    );

    fin4aLogin($this, $a, true);

    $response = $this
        ->getJson('/api/financeiro/motoristas')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $ana->id)
        ->assertJsonPath('data.1.id', $bruno->id)
        ->assertJsonPath('data.1.ativo', false)
        ->assertJsonMissing(['id' => $externo->id]);

    foreach ($response->json('data') as $motorista) {
        expect(array_keys($motorista))->toEqual([
            'id',
            'nome_completo',
            'ativo',
        ]);
    }
});

test('fin4a lista vazia quando tenant nao possui motoristas', function (): void {
    $tenant = fin4aTenant('fin4a-vazio');

    fin4aLogin($this, $tenant, true);

    $this->getJson('/api/financeiro/motoristas')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});