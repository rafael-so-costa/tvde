<?php

use App\Models\BillingCharge;
use App\Models\SaasPlan;
use App\Models\SaasSubscription;
use App\Models\Tenant;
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

function saasInitialCheckoutRegister($test): Tenant
{
    $test->post('/registar', [
        'name' => 'Gestor Checkout',
        'email' => 'checkout-inicial@frotapro.test',
        'phone' => '+351 910 000 000',
        'password' => 'SenhaTeste123',
        'password_confirmation' => 'SenhaTeste123',
        'company_name' => 'Frota Checkout Lda',
        'company_nif' => '500123454',
        'company_email' => 'geral@checkout.test',
        'company_phone' => '+351 210 000 000',
        'terms' => true,
    ])->assertRedirect('/onboarding');

    return Tenant::query()
        ->where('nif', '500123454')
        ->firstOrFail();
}

function saasInitialCheckoutHeaders(): array
{
    return [
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ];
}

function saasInitialCheckoutPrice(): void
{
    $plan = SaasPlan::query()
        ->where('codigo', 'starter')
        ->firstOrFail();

    $plan->price_monthly = '19.90';
    $plan->price_yearly = '199.90';
    $plan->save();
}

test('5c2d checkout exige autenticacao', function () {
    $this->withHeaders(saasInitialCheckoutHeaders())
        ->getJson('/api/saas/checkout')
        ->assertUnauthorized();
});

test('5c2d catalogo apresenta preco do servidor', function () {
    saasInitialCheckoutPrice();
    saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->getJson('/api/saas/checkout')
        ->assertOk()
        ->assertJsonPath('data.plans.0.codigo', 'starter')
        ->assertJsonPath('data.plans.0.prices.monthly', '19.90')
        ->assertJsonPath('data.plans.0.prices.yearly', '199.90');
});

test('5c2d plano sem preco nao gera cobranca', function () {
    saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'monthly',
        ])
        ->assertUnprocessable();

    expect(BillingCharge::count())->toBe(0);
});

test('5c2d cliente nao pode alterar o preco no pedido', function () {
    saasInitialCheckoutPrice();
    saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'monthly',
            'price_amount' => '0.01',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('price_amount');

    expect(BillingCharge::count())->toBe(0);
});

test('5c2d primeira cobranca nao ativa a subscricao', function () {
    saasInitialCheckoutPrice();
    $tenant = saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'monthly',
        ])
        ->assertCreated()
        ->assertJsonPath('data.total', '19.90')
        ->assertJsonPath('data.status', 'pending');

    $subscription = $tenant->saasSubscription()->firstOrFail();

    expect($subscription->status)
        ->toBe(SaasSubscription::STATUS_PENDING_PAYMENT);

    expect((string) $subscription->price_amount)
        ->toBe('19.90');

    expect($subscription->current_period_starts_at)
        ->toBeNull();

    expect($subscription->current_period_ends_at)
        ->toBeNull();

    $charge = BillingCharge::query()->firstOrFail();

    expect($charge->period_start)->not->toBeNull();
    expect($charge->period_end)->not->toBeNull();

    expect(
        data_get($charge->metadata, 'initial_checkout')
    )->toBeTrue();
});

test('5c2d repetir pedido reutiliza a mesma cobranca', function () {
    saasInitialCheckoutPrice();
    saasInitialCheckoutRegister($this);

    $payload = [
        'plan_code' => 'starter',
        'billing_cycle' => 'monthly',
    ];

    $first = $this
        ->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', $payload)
        ->assertCreated()
        ->json('data.id');

    $this->travel(15)->minutes();

    $second = $this
        ->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', $payload)
        ->assertCreated()
        ->json('data.id');

    expect($second)->toBe($first);
    expect(BillingCharge::count())->toBe(1);
});

test('5c2d cobranca existente nao pode trocar de ciclo', function () {
    saasInitialCheckoutPrice();
    saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'monthly',
        ])
        ->assertCreated();

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'yearly',
        ])
        ->assertUnprocessable();

    expect(BillingCharge::count())->toBe(1);
});

test('5c2d plano premium utiliza preco e limites do seu catalogo', function () {
    $premium = SaasPlan::create([
        'codigo' => 'premium',
        'nome' => 'Premium',
        'ativo' => true,
        'ordem' => 20,
        'price_monthly' => '49.90',
        'price_yearly' => '499.90',
        'limits' => [
            'empresas' => 1,
            'veiculos' => null,
            'motoristas' => null,
            'utilizadores' => null,
        ],
        'features' => [
            'multi_company' => false,
            'integracoes' => true,
            'relatorios_avancados' => true,
        ],
    ]);

    $tenant = saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'premium',
            'billing_cycle' => 'yearly',
        ])
        ->assertCreated()
        ->assertJsonPath('data.total', '499.90');

    $subscription = $tenant->saasSubscription()->firstOrFail();

    expect($subscription->saas_plan_id)->toBe($premium->id);
    expect($tenant->fresh()->saas_plan_id)->toBe($premium->id);
    expect($subscription->status)
        ->toBe(SaasSubscription::STATUS_PENDING_PAYMENT);
    expect((string) $subscription->price_amount)
        ->toBe('499.90');
});

test('5c2d subscricao ativa nao permite novo checkout inicial', function () {
    saasInitialCheckoutPrice();
    $tenant = saasInitialCheckoutRegister($this);

    $tenant->saasSubscription()->update([
        'status' => SaasSubscription::STATUS_ACTIVE,
    ]);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'monthly',
        ])
        ->assertUnprocessable();

    expect(BillingCharge::count())->toBe(0);
});

test('5c2w catalogo omite planos sem preco mensal', function () {
    saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->getJson('/api/saas/checkout')
        ->assertOk()
        ->assertJsonCount(0, 'data.plans');
});

test('5c2w plano mensal sem anual nao permite contratacao anual', function () {
    $plan = SaasPlan::query()
        ->where('codigo', 'starter')
        ->firstOrFail();

    $plan->price_monthly = '19.90';
    $plan->price_yearly = null;
    $plan->save();

    saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->getJson('/api/saas/checkout')
        ->assertOk()
        ->assertJsonPath('data.plans.0.prices.monthly', '19.90')
        ->assertJsonPath('data.plans.0.prices.yearly', null);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'yearly',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('plan_code');

    expect(BillingCharge::count())->toBe(0);
});

test('5c2w anual configurado continua disponivel', function () {
    saasInitialCheckoutPrice();
    saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'yearly',
        ])
        ->assertCreated()
        ->assertJsonPath('data.total', '199.90');
});