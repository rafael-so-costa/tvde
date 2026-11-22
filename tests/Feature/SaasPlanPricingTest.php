<?php

use App\Models\Role;
use App\Models\SaasPlan;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SaasPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([
        RoleSeeder::class,
        SaasPlanSeeder::class,
    ]);
});

function pricingAdminLogin($test): void
{
    $user = User::factory()->create([
        'email' => 'pricing-admin@frotapro.test',
        'password' => bcrypt('SenhaTeste123!'),
        'ativo' => true,
    ]);

    $role = Role::query()
        ->where('codigo', 'super_admin')
        ->firstOrFail();

    UserRole::create([
        'user_id' => $user->id,
        'role_id' => $role->id,
        'tenant_id' => null,
    ]);

    $test->postJson('/login', [
        'email' => $user->email,
        'password' => 'SenhaTeste123!',
    ])->assertOk();
}

function pricingPayload(array $overrides = []): array
{
    return array_merge([
        'codigo' => 'comercial-teste',
        'nome' => 'Comercial Teste',
        'descricao' => 'Plano comercial para testes.',
        'ativo' => true,
        'ordem' => 30,
        'price_monthly' => '19.90',
        'price_yearly' => '199.90',
        'limits' => [
            'empresas' => 1,
            'veiculos' => 10,
            'motoristas' => 10,
            'utilizadores' => 10,
        ],
        'features' => [
            'multi_company' => false,
            'integracoes' => false,
            'relatorios_avancados' => false,
        ],
    ], $overrides);
}

test('5c2f precos do backoffice exigem autorizacao', function () {
    $this->postJson(
        '/api/backoffice/planos',
        pricingPayload()
    )->assertUnauthorized();
});

test('5c2f superadmin cria plano com precos mensal e anual', function () {
    pricingAdminLogin($this);

    $this->postJson(
        '/api/backoffice/planos',
        pricingPayload()
    )
        ->assertCreated()
        ->assertJsonPath('data.price_monthly', '19.90')
        ->assertJsonPath('data.price_yearly', '199.90');

    $plan = SaasPlan::query()
        ->where('codigo', 'comercial-teste')
        ->firstOrFail();

    expect($plan->price_monthly)->toBe('19.90');
    expect($plan->price_yearly)->toBe('199.90');
});

test('5c2f superadmin configura precos do starter sem alterar limites', function () {
    pricingAdminLogin($this);

    $starter = SaasPlan::query()
        ->where('codigo', 'starter')
        ->firstOrFail();

    $limits = $starter->limits;
    $features = $starter->features;

    $payload = pricingPayload([
        'codigo' => 'starter',
        'nome' => $starter->nome,
        'descricao' => $starter->descricao,
        'ativo' => true,
        'ordem' => $starter->ordem,
        'limits' => $limits,
        'features' => $features,
    ]);

    $this->patchJson(
        '/api/backoffice/planos/' . $starter->id,
        $payload
    )
        ->assertOk()
        ->assertJsonPath('data.price_monthly', '19.90')
        ->assertJsonPath('data.price_yearly', '199.90');

    $starter->refresh();

    expect($starter->limits)->toBe($limits);
    expect($starter->features)->toBe($features);
    expect($starter->price_monthly)->toBe('19.90');
    expect($starter->price_yearly)->toBe('199.90');
});

test('5c2f valores invalidos sao rejeitados', function () {
    pricingAdminLogin($this);

    foreach ([
        '0',
        '-1',
        '19.999',
        '100000000.00',
    ] as $invalidPrice) {
        $this->postJson(
            '/api/backoffice/planos',
            pricingPayload([
                'price_monthly' => $invalidPrice,
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('price_monthly');
    }

    expect(
        SaasPlan::query()
            ->where('codigo', 'comercial-teste')
            ->count()
    )->toBe(0);
});

test('5c2w mensal obrigatorio na criacao', function () {
    pricingAdminLogin($this);

    foreach ([null, '', '0'] as $monthly) {
        $this->postJson(
            '/api/backoffice/planos',
            pricingPayload([
                'price_monthly' => $monthly,
                'price_yearly' => null,
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('price_monthly');
    }

    $payload = pricingPayload();
    unset($payload['price_monthly']);

    $this->postJson(
        '/api/backoffice/planos',
        $payload
    )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('price_monthly');

    expect(
        SaasPlan::query()
            ->where('codigo', 'comercial-teste')
            ->exists()
    )->toBeFalse();
});

test('5c2w anual opcional na criacao', function () {
    pricingAdminLogin($this);

    $this->postJson(
        '/api/backoffice/planos',
        pricingPayload([
            'price_monthly' => '19.90',
            'price_yearly' => null,
        ])
    )
        ->assertCreated()
        ->assertJsonPath('data.price_monthly', '19.90')
        ->assertJsonPath('data.price_yearly', null);
});

test('5c2w edicao exige mensal e preserva precos apos erro', function () {
    pricingAdminLogin($this);

    $plan = SaasPlan::create(pricingPayload());

    $payload = pricingPayload();
    unset(
        $payload['price_monthly'],
        $payload['price_yearly']
    );

    $this->patchJson(
        '/api/backoffice/planos/' . $plan->id,
        $payload
    )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('price_monthly');

    $this->patchJson(
        '/api/backoffice/planos/' . $plan->id,
        pricingPayload([
            'price_monthly' => null,
        ])
    )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('price_monthly');

    $plan->refresh();

    expect($plan->price_monthly)->toBe('19.90');
    expect($plan->price_yearly)->toBe('199.90');
});

test('5c2w edicao permite retirar apenas a opcao anual', function () {
    pricingAdminLogin($this);

    $plan = SaasPlan::create(pricingPayload());

    $this->patchJson(
        '/api/backoffice/planos/' . $plan->id,
        pricingPayload([
            'price_monthly' => '19.90',
            'price_yearly' => null,
        ])
    )
        ->assertOk()
        ->assertJsonPath('data.price_monthly', '19.90')
        ->assertJsonPath('data.price_yearly', null);
});

test('5c2w edicao sem anual preserva preco anterior', function () {
    pricingAdminLogin($this);

    $plan = SaasPlan::create(
        pricingPayload()
    );

    $payload = pricingPayload([
        'price_monthly' => '24.90',
    ]);

    // O mensal e obrigatorio.
    // O anual, quando omitido, deve ser preservado.
    unset($payload['price_yearly']);

    $this->patchJson(
        '/api/backoffice/planos/' . $plan->id,
        $payload
    )
        ->assertOk()
        ->assertJsonPath('data.price_monthly', '24.90')
        ->assertJsonPath('data.price_yearly', '199.90');

    $plan->refresh();

    expect($plan->price_monthly)->toBe('24.90');
    expect($plan->price_yearly)->toBe('199.90');
});