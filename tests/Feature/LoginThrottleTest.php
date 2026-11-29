<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('login é bloqueado após demasiadas tentativas falhadas', function () {
    $credenciais = [
        'email' => 'sem-conta@example.test',
        'password' => 'SenhaErrada123',
    ];

    foreach (range(1, 5) as $tentativa) {
        $this->postJson('/login', $credenciais)->assertUnprocessable();
    }

    $this->postJson('/login', $credenciais)
        ->assertStatus(429)
        ->assertHeader('Retry-After');
});

test('login com sucesso repõe o contador de tentativas', function () {
    $user = User::factory()->create([
        'email' => 'acesso@example.test',
        'password' => Hash::make('SenhaTeste123!'),
        'ativo' => true,
    ]);

    foreach (range(1, 4) as $tentativa) {
        $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'SenhaErrada123',
        ])->assertUnprocessable();
    }

    $this->postJson('/login', [
        'email' => $user->email,
        'password' => 'SenhaTeste123!',
    ])->assertOk();
});

test('login bloqueia um IP com demasiadas falhas em contas diferentes', function () {
    foreach (range(1, 100) as $tentativa) {
        $this->postJson('/login', [
            'email' => "sem-conta-{$tentativa}@example.test",
            'password' => 'SenhaErrada123',
        ])->assertUnprocessable();
    }

    $this->postJson('/login', [
        'email' => 'outra-conta@example.test',
        'password' => 'SenhaErrada123',
    ])->assertStatus(429);
});

test('logins corretos de vários utilizadores no mesmo IP não são bloqueados', function () {
    foreach (range(1, 40) as $numero) {
        $user = User::factory()->create([
            'email' => "motorista-{$numero}@example.test",
            'password' => Hash::make('SenhaTeste123!'),
            'ativo' => true,
        ]);

        $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'SenhaTeste123!',
        ])->assertOk();

        $this->postJson('/logout')->assertOk();
    }
});
