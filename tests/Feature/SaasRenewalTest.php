<?php

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use App\Models\UserRole;
use App\Services\Billing\BillingService;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SaasPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([
        RoleSeeder::class,
        SaasPlanSeeder::class,
    ]);
});

function renewalRegister($test): Tenant
{
    $test->post('/registar', [
        'name' => 'Gestor Renovacao',
        'email' => 'renovacao@frotapro.test',
        'phone' => '+351 910 000 000',
        'password' => 'SenhaTeste123',
        'password_confirmation' => 'SenhaTeste123',
        'company_name' => 'Frota Renovacao Lda',
        'company_nif' => '500123454',
        'company_email' => 'geral@renovacao.test',
        'company_phone' => '+351 210 000 000',
        'terms' => true,
    ])->assertRedirect('/onboarding');

    return Tenant::query()
        ->where('nif', '500123454')
        ->firstOrFail();
}

function renewalExpired(Tenant $tenant): SaasSubscription
{
    $subscription = $tenant->saasSubscription()->firstOrFail();

    $subscription->status = SaasSubscription::STATUS_ACTIVE;
    $subscription->price_amount = '29.90';
    $subscription->current_period_starts_at = now()->subMonths(2);
    $subscription->current_period_ends_at = now()->subDay();
    $subscription->save();

    return $subscription->refresh();
}

function renewalHeaders(): array
{
    return [
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ];
}

function renewalFakeIfthenpay(): void
{
    config()->set(
        'billing.providers.ifthenpay.enabled',
        true
    );
    config()->set(
        'billing.providers.ifthenpay.mb_key',
        'TEST-KEY-NOT-REAL'
    );
    config()->set(
        'billing.providers.ifthenpay.multibanco_url',
        'https://frotapro-payments.invalid/mb'
    );
    config()->set('billing.default_provider', 'ifthenpay');
    config()->set('billing.coupons.enabled', false);

    Http::fake([
        'https://frotapro-payments.invalid/*' => function ($request) {
            return Http::response([
                'Status' => '0',
                'Message' => 'OK',
                'OrderId' => $request['orderId'],
                'Amount' => $request['amount'],
                'Entity' => '11990',
                'Reference' => '123456789',
                'RequestId' => 'FAKE-' . $request['orderId'],
            ], 200);
        },
    ]);
}

test('5c2e consulta de renovacao exige login', function () {
    $this->withHeaders(renewalHeaders())
        ->getJson('/api/saas/renovacao')
        ->assertUnauthorized();
});

test('5c2e vencimento bloqueia gestao mas permite renovar', function () {
    $tenant = renewalRegister($this);
    renewalExpired($tenant);

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402);

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/saas/renovacao')
        ->assertOk()
        ->assertJsonPath('data.mode', 'renewal')
        ->assertJsonPath('data.needs_payment', true);
});

test('5c2e emite referencia sem ativar e reutiliza a pendente', function () {
    $tenant = renewalRegister($this);
    renewalExpired($tenant);
    renewalFakeIfthenpay();

    $first = $this
        ->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/referencia')
        ->assertCreated()
        ->assertJsonPath('data.amount', '29.90')
        ->json('data.id');

    $second = $this
        ->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/referencia')
        ->assertCreated()
        ->json('data.id');

    expect($first)->toBe($second);
    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    expect(
        $tenant->saasSubscription()->firstOrFail()->status
    )->toBe(SaasSubscription::STATUS_ACTIVE);

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402);

    Http::assertSentCount(1);
});

test('5c2e liquidacao reativa e inicia novo periodo', function () {
    $tenant = renewalRegister($this);
    $subscription = renewalExpired($tenant);
    renewalFakeIfthenpay();

    $paymentId = $this
        ->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/referencia')
        ->assertCreated()
        ->json('data.id');

    $payment = BillingPayment::findOrFail($paymentId);

    app(BillingService::class)->confirmPaid($payment);

    $subscription->refresh();

    expect($subscription->status)
        ->toBe(SaasSubscription::STATUS_ACTIVE);

    expect($subscription->current_period_starts_at)
        ->not->toBeNull();

    expect($subscription->current_period_ends_at->isFuture())
        ->toBeTrue();

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/empresas')
        ->assertOk();

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/saas/renovacao')
        ->assertJsonPath('data.mode', 'active');

    app(BillingService::class)->confirmPaid(
        $payment->refresh()
    );

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);
});

test('5c2e referencia expirada gera nova tentativa sem duplicar acesso', function () {
    $tenant = renewalRegister($this);
    renewalExpired($tenant);
    renewalFakeIfthenpay();

    $first = $this
        ->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/referencia')
        ->assertCreated()
        ->json('data.id');

    $this->travel(8)->days();

    $second = $this
        ->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/referencia')
        ->assertCreated()
        ->json('data.id');

    expect($second)->not->toBe($first);
    expect(BillingCharge::count())->toBe(2);

    expect(
        BillingPayment::findOrFail($first)->status
    )->toBe(BillingPayment::STATUS_EXPIRED);

    expect(
        BillingPayment::findOrFail($second)->status
    )->toBe(BillingPayment::STATUS_PENDING);
});

test('5c2e subscricao suspensa nao permite nova referencia', function () {
    $tenant = renewalRegister($this);
    $subscription = renewalExpired($tenant);

    $subscription->status = SaasSubscription::STATUS_SUSPENDED;
    $subscription->save();

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/saas/renovacao')
        ->assertJsonPath('data.mode', 'manual');

    $this->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/referencia')
        ->assertUnprocessable();

    expect(BillingCharge::count())->toBe(0);
});

test('5c2e membro sem perfil de administrador nao emite referencia', function () {
    $tenant = renewalRegister($this);
    renewalExpired($tenant);

    UserRole::query()
        ->where('user_id', auth()->id())
        ->delete();

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/saas/renovacao')
        ->assertOk()
        ->assertJsonPath('data.can_manage', false);

    $this->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/referencia')
        ->assertForbidden();
});

test('5c2e pedido nao aceita preco ou tenant do cliente', function () {
    $tenant = renewalRegister($this);
    renewalExpired($tenant);

    $this->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/referencia', [
            'tenant_id' => $tenant->id,
            'price_amount' => '0.01',
        ])
        ->assertUnprocessable();

    expect(BillingCharge::count())->toBe(0);
});

test('5c2e primeiro pagamento requer cobranca previamente preparada', function () {
    renewalRegister($this);

    $this->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/referencia')
        ->assertUnprocessable();

    expect(BillingCharge::count())->toBe(0);
});
test('5c2g tres renovacoes consecutivas criam ciclos independentes', function () {
    $tenant = renewalRegister($this);

    $subscription = renewalExpired($tenant);

    renewalFakeIfthenpay();

    $paymentIds = [];
    $periodEnds = [];

    for ($cycle = 1; $cycle <= 3; $cycle++) {
        // A subscrição está expirada no início
        // de cada iteração.
        $this->withHeaders(renewalHeaders())
            ->getJson('/api/empresas')
            ->assertStatus(402);

        $response = $this
            ->withHeaders(renewalHeaders())
            ->postJson('/api/saas/renovacao/referencia')
            ->assertCreated();

        $paymentId = $response->json('data.id');

        expect($paymentId)->not->toBeNull();

        // Pedidos repetidos reutilizam a mesma
        // referência enquanto estiver pendente.
        $repeatId = $this
            ->withHeaders(renewalHeaders())
            ->postJson('/api/saas/renovacao/referencia')
            ->assertCreated()
            ->json('data.id');

        expect($repeatId)->toBe($paymentId);

        $paymentIds[] = $paymentId;

        $payment = BillingPayment::findOrFail(
            $paymentId
        );

        app(BillingService::class)->confirmPaid(
            $payment
        );

        $subscription->refresh();

        expect($subscription->status)
            ->toBe(SaasSubscription::STATUS_ACTIVE);

        expect($subscription->current_period_starts_at)
            ->not->toBeNull();

        expect($subscription->current_period_ends_at)
            ->not->toBeNull();

        expect($subscription->current_period_ends_at->isFuture())
            ->toBeTrue();

        $periodEnds[] = $subscription
            ->current_period_ends_at
            ->copy();

        $this->withHeaders(renewalHeaders())
            ->getJson('/api/empresas')
            ->assertOk();

        // Callback repetido não prolonga novamente
        // o período já liquidado.
        $periodBeforeRepeatedCallback = $subscription
            ->current_period_ends_at
            ->toDateTimeString();

        app(BillingService::class)->confirmPaid(
            $payment->refresh()
        );

        $subscription->refresh();

        expect(
            $subscription
                ->current_period_ends_at
                ->toDateTimeString()
        )->toBe($periodBeforeRepeatedCallback);

        // Avançar para o próximo vencimento.
        if ($cycle < 3) {
            $this->travel(40)->days();
        }
    }

    // Três ciclos, três pagamentos e três cobranças.
    expect(count(array_unique($paymentIds)))
        ->toBe(3);

    expect(BillingCharge::count())->toBe(3);

    expect(BillingPayment::count())->toBe(3);

    // Cada renovação deve ter um prazo posterior.
    expect($periodEnds[1]->gt($periodEnds[0]))
        ->toBeTrue();

    expect($periodEnds[2]->gt($periodEnds[1]))
        ->toBeTrue();

    // Apenas uma emissão externa por ciclo.
    Http::assertSentCount(3);
});
