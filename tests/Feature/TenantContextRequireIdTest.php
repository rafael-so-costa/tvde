<?php

use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

test('b10 requireId sem organizacao responde 403 e continua a ser RuntimeException', function (): void {
    try {
        (new TenantContext())->requireId();
        $this->fail('Devia ter lancado excecao.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403)
            ->and($e->getMessage())->toBe("Selecione uma organiza\u{00e7}\u{00e3}o para aceder a este recurso.")
            ->and($e)->toBeInstanceOf(RuntimeException::class);
    }
});

test('b10 super admin sem organizacao recebe 403 no financeiro em vez de 500', function (): void {
    $user = User::factory()->create([
        'email' => 'b10-superadmin@frotapro.test',
        'password' => Hash::make('SenhaTeste123!'),
        'ativo' => true,
    ]);

    $role = Role::create([
        'codigo' => 'super_admin',
        'nome' => 'Super Administrador',
        'sistema' => true,
    ]);

    UserRole::create([
        'user_id' => $user->id,
        'role_id' => $role->id,
        'tenant_id' => null,
    ]);

    $this->postJson('/login', [
        'email' => 'b10-superadmin@frotapro.test',
        'password' => 'SenhaTeste123!',
    ])->assertOk();

    $this->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ])->getJson('/api/financeiro/motoristas')
        ->assertForbidden()
        ->assertJson([
            'message' => "Selecione uma organiza\u{00e7}\u{00e3}o para aceder a este recurso.",
        ]);
});