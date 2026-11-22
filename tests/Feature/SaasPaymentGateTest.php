<?php

use App\Models\SaasSubscription;
use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Services\Billing\BillingService;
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

function saasPaymentGateRegister($test): Tenant
{
    $test->post('/registar', [
        'name' => 'Administrador de Teste',
        'email' => 'billing-gate@frotapro.test',
        'phone' => '+351 910 000 000',
        'password' => 'SenhaTeste123',
        'password_confirmation' => 'SenhaTeste123',
        'company_name' => 'Empresa Checkout Lda',
        'company_nif' => '500123454',
        'company_email' => 'geral@checkout.test',
        'company_phone' => '+351 210 000 000',
        'terms' => true,
    ])->assertRedirect('/onboarding');

    return Tenant::query()
        ->where('nif', '500123454')
        ->firstOrFail();
}

function saasPaymentGateHeaders(): array
{
    return [
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ];
}

test('5c2b novo tenant nao consulta empresas antes do pagamento', function () {
    saasPaymentGateRegister($this);

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402)
        ->assertJsonPath('code', 'SAAS_PAYMENT_REQUIRED')
        ->assertJsonPath(
            'subscription_status',
            SaasSubscription::STATUS_PENDING_PAYMENT
        );
});

test('5c2b novo tenant nao consulta documentos antes do pagamento', function () {
    saasPaymentGateRegister($this);

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/documentos')
        ->assertStatus(402)
        ->assertJsonPath('code', 'SAAS_PAYMENT_REQUIRED');
});

test('5c2b novo tenant pode consultar onboarding', function () {
    saasPaymentGateRegister($this);

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/onboarding')
        ->assertOk()
        ->assertJsonPath('data.required', true);
});

test('5c2b identidade e permissoes continuam disponiveis', function () {
    saasPaymentGateRegister($this);

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/portal/identity')
        ->assertOk();

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/permissoes-atuais')
        ->assertOk();
});

test('5c2c estado active sem pagamento continua bloqueado', function () {
    $tenant = saasPaymentGateRegister($this);

    SaasSubscription::query()
        ->where('tenant_id', $tenant->id)
        ->update([
            'status' => SaasSubscription::STATUS_ACTIVE,
        ]);

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402)
        ->assertJsonPath('code', 'SAAS_PAYMENT_REQUIRED');
});

test('5c2b manipulacao do tenant na query nao contorna bloqueio', function () {
    saasPaymentGateRegister($this);

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/empresas?tenant_id=outro-tenant')
        ->assertStatus(402)
        ->assertJsonPath('code', 'SAAS_PAYMENT_REQUIRED');
});
test('5c2c trial valido permite acesso temporario', function () {
    $tenant = saasPaymentGateRegister($this);

    $subscription = $tenant->saasSubscription;
    $subscription->status = SaasSubscription::STATUS_TRIALING;
    $subscription->trial_ends_at = now()->addDays(5);
    $subscription->save();

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/empresas')
        ->assertOk();
});

test('5c2c trial expirado bloqueia acesso', function () {
    $tenant = saasPaymentGateRegister($this);

    $subscription = $tenant->saasSubscription;
    $subscription->status = SaasSubscription::STATUS_TRIALING;
    $subscription->trial_ends_at = now()->subMinute();
    $subscription->save();

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402);
});

test('5c2c pagamento confirmado inicia periodo e liberta acesso', function () {
    $tenant = saasPaymentGateRegister($this);
    $subscription = $tenant->saasSubscription;

    $charge = BillingCharge::create([
        'tenant_id' => $tenant->id,
        'source_type' => BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
        'source_id' => $subscription->id,
        'number' => 'SAAS-5C2C-001',
        'status' => BillingCharge::STATUS_PENDING,
        'subtotal' => '19.90',
        'discount' => '0.00',
        'total' => '19.90',
        'currency' => 'EUR',
        'period_start' => now(),
        'period_end' => now()->addMonth(),
        'idempotency_key' => 'saas:5c2c:001',
    ]);

    $payment = BillingPayment::create([
        'billing_charge_id' => $charge->id,
        'provider' => 'ifthenpay',
        'method' => BillingPayment::METHOD_MULTIBANCO,
        'status' => BillingPayment::STATUS_PENDING,
        'amount' => '19.90',
        'currency' => 'EUR',
        'metadata' => ['mock' => true],
    ]);

    config()->set('billing.coupons.enabled', false);

    app(BillingService::class)->confirmPaid($payment);

    $subscription->refresh();

    expect($subscription->status)
        ->toBe(SaasSubscription::STATUS_ACTIVE);

    expect($subscription->current_period_starts_at)
        ->not->toBeNull();

    expect($subscription->current_period_ends_at)
        ->not->toBeNull();

    expect($subscription->current_period_ends_at->isFuture())
        ->toBeTrue();

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/empresas')
        ->assertOk();
});

test('5c2c periodo expirado bloqueia mesmo com pagamento anterior', function () {
    $tenant = saasPaymentGateRegister($this);
    $subscription = $tenant->saasSubscription;

    $charge = BillingCharge::create([
        'tenant_id' => $tenant->id,
        'source_type' => BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
        'source_id' => $subscription->id,
        'number' => 'SAAS-5C2C-002',
        'status' => BillingCharge::STATUS_PAID,
        'subtotal' => '19.90',
        'discount' => '0.00',
        'total' => '19.90',
        'currency' => 'EUR',
        'idempotency_key' => 'saas:5c2c:002',
        'paid_at' => now()->subMonths(2),
    ]);

    BillingPayment::create([
        'billing_charge_id' => $charge->id,
        'provider' => 'ifthenpay',
        'method' => BillingPayment::METHOD_MULTIBANCO,
        'status' => BillingPayment::STATUS_PAID,
        'amount' => '19.90',
        'currency' => 'EUR',
        'paid_at' => now()->subMonths(2),
    ]);

    $subscription->status = SaasSubscription::STATUS_ACTIVE;
    $subscription->current_period_starts_at = now()->subMonths(2);
    $subscription->current_period_ends_at = now()->subMonth();
    $subscription->save();

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402);
});

test('5c2u3 registo recupera tenant antes do pagamento', function () {
    // O registo cria o utilizador, a empresa,
    // a associacao e a sessao autenticada.

    $tenant = saasPaymentGateRegister($this);

    // A empresa recem-criada deve estar disponivel
    // e a sessao deve manter o tenant selecionado.

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/tenant-options')
        ->assertOk()
        ->assertSessionHas('tenant_id', $tenant->id)
        ->assertJsonPath('data.0.id', $tenant->id);

    // Consultar o contexto nao pode exigir
    // o pagamento que ainda sera contratado.

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/tenant-context')
        ->assertOk()
        ->assertJsonPath('tenant_id', $tenant->id)
        ->assertJsonPath('has_tenant', true);

    // O sistema deve reconhecer o estado inicial
    // e permitir consultar o checkout.

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/saas/renovacao')
        ->assertOk()
        ->assertJsonPath('data.mode', 'initial')
        ->assertJsonPath('data.needs_payment', true)
        ->assertJsonPath('data.can_manage', true);

    // A recuperacao da empresa nao pode desbloquear
    // funcionalidades comerciais antes do pagamento.

    $this->withHeaders(saasPaymentGateHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402)
        ->assertJsonPath(
            'code',
            'SAAS_PAYMENT_REQUIRED'
        );
});