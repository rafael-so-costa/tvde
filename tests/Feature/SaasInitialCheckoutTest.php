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

test('checkout inicial cota cupao sem criar cobranca', function () {
    config()->set('billing.coupons.enabled', true);
    saasInitialCheckoutPrice();
    $tenant = saasInitialCheckoutRegister($this);

    \App\Models\SaasCoupon::create([
        'code' => 'INICIAL10',
        'name' => 'Desconto inicial',
        'discount_type' => \App\Models\SaasCoupon::TYPE_PERCENTAGE,
        'discount_value' => '10.00',
        'applies_to' => \App\Models\SaasCoupon::SCOPE_SAAS,
        'enabled' => true,
        'first_payment_only' => true,
    ]);

    foreach ([
        ['monthly', '19.90', '1.99', '17.91'],
        ['yearly', '199.90', '19.99', '179.91'],
    ] as [$cycle, $subtotal, $discount, $total]) {
        $this->withHeaders(saasInitialCheckoutHeaders())
            ->postJson('/api/saas/checkout/cupao/cotacao', [
                'plan_code' => 'starter',
                'billing_cycle' => $cycle,
                'coupon_code' => 'inicial10',
            ])
            ->assertOk()
            ->assertJsonPath('data.code', 'INICIAL10')
            ->assertJsonPath('data.subtotal', $subtotal)
            ->assertJsonPath('data.discount', $discount)
            ->assertJsonPath('data.total', $total);
    }

    expect(BillingCharge::count())->toBe(0);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(0);
    expect($tenant->saasSubscription()->firstOrFail()->current_period_starts_at)
        ->toBeNull();
});

test('cotacao inicial exige autenticacao', function () {
    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout/cupao/cotacao', [])
        ->assertUnauthorized();
});

test('cupao inicial grava desconto uma unica vez', function () {
    config()->set('billing.coupons.enabled', true);
    saasInitialCheckoutPrice();
    $tenant = saasInitialCheckoutRegister($this);

    \App\Models\SaasCoupon::create([
        'code' => 'PRIMEIRO10',
        'name' => 'Primeiro checkout',
        'discount_type' => \App\Models\SaasCoupon::TYPE_PERCENTAGE,
        'discount_value' => '10.00',
        'applies_to' => \App\Models\SaasCoupon::SCOPE_SAAS,
        'enabled' => true,
        'first_payment_only' => true,
    ]);

    $payload = [
        'plan_code' => 'starter',
        'billing_cycle' => 'monthly',
        'coupon_code' => 'primeiro10',
    ];

    $first = $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', $payload)
        ->assertCreated()
        ->assertJsonPath('data.subtotal', '19.90')
        ->assertJsonPath('data.discount', '1.99')
        ->assertJsonPath('data.total', '17.91')
        ->json('data.id');

    $this->postJson('/api/saas/checkout', $payload)
        ->assertCreated()
        ->assertJsonPath('data.id', $first)
        ->assertJsonPath('data.total', '17.91');

    $this->postJson('/api/saas/checkout', array_merge($payload, [
        'coupon_code' => 'OUTRO10',
    ]))->assertUnprocessable();

    expect(BillingCharge::count())->toBe(1);
    $reservation = \App\Models\SaasCouponRedemption::query()->sole();
    expect((string) $reservation->billing_charge_id)->toBe((string) $first);
    expect($reservation->status)->toBe(\App\Models\SaasCouponRedemption::STATUS_RESERVED);
    expect(\App\Models\BillingPayment::count())->toBe(0);
    expect($tenant->saasSubscription()->firstOrFail()->status)
        ->toBe(SaasSubscription::STATUS_PENDING_PAYMENT);
});

test('cupao inicial invalido reverte a preparacao da cobranca', function () {
    config()->set('billing.coupons.enabled', true);
    saasInitialCheckoutPrice();
    saasInitialCheckoutRegister($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'monthly',
            'coupon_code' => 'INEXISTENTE',
        ])->assertUnprocessable();

    expect(BillingCharge::count())->toBe(0);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(0);
    expect(\App\Models\BillingPayment::count())->toBe(0);
});

function r32FreeFixture(
    $test,
    array $overrides = [],
    string $cycle = 'monthly'
): array {
    config(['billing.coupons.enabled' => true]);

    \Illuminate\Support\Facades\Http::fake();

    saasInitialCheckoutPrice();

    $tenant = saasInitialCheckoutRegister($test);

    $charge = app(\App\Services\SaasInitialCheckoutService::class)
        ->prepare($tenant->id, 'starter', $cycle);

    $coupon = \App\Models\SaasCoupon::create(array_merge([
        'code' => 'R32FREE',
        'name' => 'Cupao gratuito',
        'discount_type' => 'percentage',
        'discount_value' => '100.00',
        'applies_to' => 'saas_subscription',
        'enabled' => true,
        'first_payment_only' => true,
        'max_redemptions' => 1,
        'max_per_customer' => 1,
    ], $overrides));

    // Simula o snapshot que o checkout integrado criara em R3.3.
    $charge->metadata = array_merge(
        $charge->metadata ?? [],
        ['initial_coupon_code' => $coupon->code]
    );

    $charge->save();

    return [$tenant, $charge, $coupon];
}

test('r32 liquida cupao interno e ativa ciclo sem referencia', function (): void {

    [$tenant, $charge, $coupon] = r32FreeFixture($this);

    $billing = app(\App\Services\Billing\BillingService::class);

    $payment = $billing->settleFreeInitialCheckout(
        $charge->id,
        $coupon->code
    );

    $subscription = $tenant->saasSubscription()->firstOrFail();

    $charge->refresh();

    $record = \App\Models\SaasCouponRedemption::query()->sole();

    expect($payment->provider)->toBe('internal_coupon');
    expect($payment->method)->toBe('coupon');
    expect($payment->status)->toBe('paid');
    expect((string) $payment->amount)->toBe('0.00');

    expect($payment->entity)->toBeNull();
    expect($payment->reference)->toBeNull();
    expect($payment->external_id)->toBeNull();
    expect($payment->provider_reference)->toBeNull();

    expect($charge->status)->toBe('paid');
    expect((string) $charge->total)->toBe('0.00');
    expect((string) $charge->discount)->toBe('19.90');

    expect($record->status)->toBe('redeemed');
    expect($record->billing_charge_id)->toBe($charge->id);

    expect(
        data_get($record->metadata, 'settlement_payment_id')
    )->toBe($payment->id);

    expect($subscription->status)->toBe('active');

    expect(
        (string) $subscription->price_amount
    )->toBe('19.90');

    expect(
        $subscription->current_period_ends_at->equalTo(
            $subscription->current_period_starts_at
                ->copy()
                ->addMonth()
        )
    )->toBeTrue();

    $end = $subscription->current_period_ends_at
        ->toDateTimeString();

    $this->travel(5)->minutes();

    expect(
        $billing->settleFreeInitialCheckout(
            $charge->id,
            $coupon->code
        )->id
    )->toBe($payment->id);

    expect(
        $subscription->fresh()
            ->current_period_ends_at
            ->toDateTimeString()
    )->toBe($end);

    expect(\App\Models\BillingPayment::count())->toBe(1);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(1);

    \Illuminate\Support\Facades\Http::assertNothingSent();
});

test('r32 liquida desconto fixo integral no ciclo anual', function (): void {

    [$tenant, $charge, $coupon] = r32FreeFixture($this, [
        'discount_type' => 'fixed',
        'discount_value' => '200.00',
    ], 'yearly');

    app(\App\Services\Billing\BillingService::class)
        ->settleFreeInitialCheckout(
            $charge->id,
            $coupon->code
        );

    $subscription = $tenant->saasSubscription()->firstOrFail();

    expect(
        (string) $charge->fresh()->discount
    )->toBe('199.90');

    expect(
        (string) $subscription->price_amount
    )->toBe('199.90');

    expect(
        $subscription->current_period_ends_at->equalTo(
            $subscription->current_period_starts_at
                ->copy()
                ->addYear()
        )
    )->toBeTrue();

    \Illuminate\Support\Facades\Http::assertNothingSent();
});

test('r32 recusa liquidacao invalida sem consumir cupao', function (
    array $overrides
): void {

    [$tenant, $charge, $coupon] = r32FreeFixture(
        $this,
        $overrides
    );

    try {

        app(\App\Services\Billing\BillingService::class)
            ->settleFreeInitialCheckout(
                $charge->id,
                $coupon->code
            );

        throw new \RuntimeException(
            'Liquidacao invalida aceite.'
        );

    } catch (\Illuminate\Validation\ValidationException $exception) {

        expect($exception->errors())->not->toBeEmpty();
    }

    expect($charge->fresh()->status)->toBe('pending');

    expect(
        (string) $charge->fresh()->total
    )->toBe('19.90');

    expect(
        $tenant->saasSubscription()->firstOrFail()->status
    )->toBe('pending_payment');

    expect(\App\Models\BillingPayment::count())->toBe(0);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    \Illuminate\Support\Facades\Http::assertNothingSent();

})->with([
    'parcial' => [['discount_value' => '50.00']],
    'multiplo' => [['max_redemptions' => 2]],
    'inativo' => [['enabled' => false]],
    'expirado' => [['expires_at' => '2020-01-01 00:00:00']],
]);

test('r32b confirmacao convencional nao altera liquidacao interna', function (
    bool $couponsEnabled
): void {
    [$tenant, $charge, $coupon] = r32FreeFixture($this);

    $billing = app(\App\Services\Billing\BillingService::class);

    $payment = $billing->settleFreeInitialCheckout(
        $charge->id,
        $coupon->code
    );

    $subscription = $tenant->saasSubscription()->firstOrFail();

    $beforePayment = $payment->fresh()->getAttributes();
    $beforeCharge = $charge->fresh()->getAttributes();
    $beforeSubscription = $subscription->fresh()->getAttributes();

    $redemption = \App\Models\SaasCouponRedemption::query()->sole();

    $beforeRedemption = $redemption->getAttributes();

    config(['billing.coupons.enabled' => $couponsEnabled]);

    foreach (['confirmPaid', 'simulatePaid'] as $operation) {

        try {
            $billing->{$operation}($payment->fresh());

            throw new \RuntimeException(
                'Confirmacao convencional indevidamente aceite.'
            );

        } catch (\Illuminate\Validation\ValidationException $exception) {

            expect($exception->errors())->toHaveKey('payment');

            expect($exception->errors()['payment'][0])
                ->toContain('cobranca monetaria positiva');
        }
    }

    expect($payment->fresh()->getAttributes())->toBe($beforePayment);
    expect($charge->fresh()->getAttributes())->toBe($beforeCharge);

    expect($subscription->fresh()->getAttributes())
        ->toBe($beforeSubscription);

    expect($redemption->fresh()->getAttributes())
        ->toBe($beforeRedemption);

    expect(\App\Models\BillingPayment::count())->toBe(1);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(1);

    \Illuminate\Support\Facades\Http::assertNothingSent();

})->with([
    'modulo ativo' => [true],
    'modulo desativado' => [false],
]);

test('r32b confirmacao de pagamento externo zero e recusada', function (
    bool $couponsEnabled
): void {

    [$tenant, $charge, $coupon] = r32FreeFixture($this);

    config([
        'billing.coupons.enabled' => $couponsEnabled,
        'billing.providers.ifthenpay.sandbox' => true,
    ]);

    $payment = \App\Models\BillingPayment::create([
        'billing_charge_id' => $charge->id,
        'provider' => 'ifthenpay',
        'method' => 'multibanco',
        'status' => 'pending',
        'amount' => '0.00',
        'currency' => 'EUR',
        'metadata' => [
            'mock' => true,
        ],
    ]);

    $billing = app(\App\Services\Billing\BillingService::class);

    foreach (['confirmPaid', 'simulatePaid'] as $operation) {

        try {
            $billing->{$operation}($payment->fresh());

            throw new \RuntimeException(
                'Pagamento externo de zero euros aceite.'
            );

        } catch (\Illuminate\Validation\ValidationException $exception) {

            expect($exception->errors())->toHaveKey('payment');

            expect($exception->errors()['payment'][0])
                ->toContain('cobranca monetaria positiva');
        }
    }

    expect($payment->fresh()->status)->toBe('pending');
    expect($payment->fresh()->paid_at)->toBeNull();

    expect($charge->fresh()->status)->toBe('pending');
    expect($charge->fresh()->paid_at)->toBeNull();

    expect(
        $tenant->saasSubscription()->firstOrFail()->status
    )->toBe('pending_payment');

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    \Illuminate\Support\Facades\Http::assertNothingSent();

})->with([
    'modulo ativo' => [true],
    'modulo desativado' => [false],
]);

function r33aCheckoutFixture(
    $test,
    array $overrides = []
): array {
    config(['billing.coupons.enabled' => true]);

    \Illuminate\Support\Facades\Http::fake();

    saasInitialCheckoutPrice();

    $tenant = saasInitialCheckoutRegister($test);

    $coupon = \App\Models\SaasCoupon::create(array_merge([
        'code' => 'R33AFREE',
        'name' => 'Contratacao inicial gratuita',
        'discount_type' => 'percentage',
        'discount_value' => '100.00',
        'applies_to' => 'saas_subscription',
        'enabled' => true,
        'first_payment_only' => true,
        'max_redemptions' => 1,
        'max_per_customer' => 1,
    ], $overrides));

    return [$tenant, $coupon];
}

test('r33a checkout gratuito ativa ciclo e permite acesso sem referencia', function (
    string $cycle,
    string $price,
    array $overrides
): void {
    [$tenant, $coupon] = r33aCheckoutFixture(
        $this,
        $overrides
    );

    $payload = [
        'plan_code' => 'starter',
        'billing_cycle' => $cycle,
        'coupon_code' => strtolower($coupon->code),
    ];

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402);

    $this->postJson('/api/saas/checkout/cupao/cotacao', $payload)
        ->assertOk()
        ->assertJsonPath('data.code', $coupon->code)
        ->assertJsonPath('data.subtotal', $price)
        ->assertJsonPath('data.discount', $price)
        ->assertJsonPath('data.total', '0.00');

    expect(BillingCharge::count())->toBe(0);
    expect(\App\Models\BillingPayment::count())->toBe(0);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(0);

    expect(
        $tenant->saasSubscription()->firstOrFail()->status
    )->toBe('pending_payment');

    $chargeId = $this->postJson('/api/saas/checkout', $payload)
        ->assertCreated()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.settlement_kind', 'free_coupon')
        ->assertJsonPath('data.subtotal', $price)
        ->assertJsonPath('data.discount', $price)
        ->assertJsonPath('data.total', '0.00')
        ->json('data.id');

    $subscription = $tenant->saasSubscription()->firstOrFail();

    expect($subscription->status)->toBe('active');
    expect((string) $subscription->price_amount)->toBe($price);

    $periodStart = $subscription->current_period_starts_at;
    $periodEnd = $subscription->current_period_ends_at;

    expect($periodStart)->not->toBeNull();
    expect($periodEnd)->not->toBeNull();

    $expectedEnd = $cycle === 'yearly'
        ? $periodStart->copy()->addYear()
        : $periodStart->copy()->addMonth();

    expect($periodEnd->equalTo($expectedEnd))->toBeTrue();

    $payment = \App\Models\BillingPayment::query()->sole();

    expect($payment->billing_charge_id)->toBe($chargeId);
    expect($payment->provider)->toBe('internal_coupon');
    expect($payment->method)->toBe('coupon');
    expect($payment->status)->toBe('paid');
    expect((string) $payment->amount)->toBe('0.00');
    expect($payment->entity)->toBeNull();
    expect($payment->reference)->toBeNull();

    $record = \App\Models\SaasCouponRedemption::query()->sole();

    expect($record->status)->toBe('redeemed');
    expect($record->saas_coupon_id)->toBe($coupon->id);
    expect($record->billing_charge_id)->toBe($chargeId);
    expect($record->customer_id)->toBe($tenant->id);

    $this->getJson('/api/saas/renovacao')
        ->assertOk()
        ->assertJsonPath('data.mode', 'active')
        ->assertJsonPath('data.needs_payment', false);

    $this->getJson('/api/empresas')->assertOk();

    $this->postJson('/api/saas/checkout', $payload)
        ->assertCreated()
        ->assertJsonPath('data.id', $chargeId)
        ->assertJsonPath('data.settlement_kind', 'free_coupon');

    expect(
        $subscription->fresh()->current_period_ends_at
            ->equalTo($periodEnd)
    )->toBeTrue();

    // Uma chamada antiga ou indevida nao gera referencia.
    $this->postJson('/api/saas/renovacao/referencia')
        ->assertUnprocessable();

    // O cupao nao autoriza a troca do ciclo contratado.
    $this->postJson('/api/saas/checkout', array_merge($payload, [
        'billing_cycle' => $cycle === 'monthly' ? 'yearly' : 'monthly',
    ]))->assertUnprocessable();

    expect(BillingCharge::count())->toBe(1);
    expect(\App\Models\BillingPayment::count())->toBe(1);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(1);

    \Illuminate\Support\Facades\Http::assertNothingSent();

})->with([
    'mensal percentual' => [
        'monthly',
        '19.90',
        [],
    ],
    'anual fixo integral' => [
        'yearly',
        '199.90',
        [
            'discount_type' => 'fixed',
            'discount_value' => '200.00',
        ],
    ],
]);

test('r33a checkout integral invalido nao cria cobranca nem ativa subscricao', function (
    array $overrides
): void {
    [$tenant, $coupon] = r33aCheckoutFixture(
        $this,
        $overrides
    );

    $payload = [
        'plan_code' => 'starter',
        'billing_cycle' => 'monthly',
        'coupon_code' => $coupon->code,
    ];

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout/cupao/cotacao', $payload)
        ->assertUnprocessable();

    $this->postJson('/api/saas/checkout', $payload)
        ->assertUnprocessable();

    expect(BillingCharge::count())->toBe(0);
    expect(\App\Models\BillingPayment::count())->toBe(0);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(0);

    expect(
        $tenant->saasSubscription()->firstOrFail()->status
    )->toBe('pending_payment');

    $this->getJson('/api/empresas')->assertStatus(402);

    \Illuminate\Support\Facades\Http::assertNothingSent();

})->with([
    'percentual multiplo' => [
        ['max_redemptions' => 2],
    ],
    'fixo integral multiplo' => [
        [
            'discount_type' => 'fixed',
            'discount_value' => '25.00',
            'max_redemptions' => 2,
        ],
    ],
    'cupao desativado' => [
        ['enabled' => false],
    ],
    'cupao expirado' => [
        ['expires_at' => '2020-01-01 00:00:00'],
    ],
]);

test('r33a cupao gratuito nao altera retroativamente cobranca preparada', function (): void {
    [$tenant, $coupon] = r33aCheckoutFixture($this);

    $payload = [
        'plan_code' => 'starter',
        'billing_cycle' => 'monthly',
    ];

    $chargeId = $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', $payload)
        ->assertCreated()
        ->assertJsonPath('data.total', '19.90')
        ->json('data.id');

    $this->postJson('/api/saas/checkout', array_merge($payload, [
        'coupon_code' => $coupon->code,
    ]))->assertUnprocessable();

    $charge = BillingCharge::findOrFail($chargeId);

    expect($charge->status)->toBe('pending');
    expect((string) $charge->total)->toBe('19.90');

    expect(
        $tenant->saasSubscription()->firstOrFail()->status
    )->toBe('pending_payment');

    expect(BillingCharge::count())->toBe(1);
    expect(\App\Models\BillingPayment::count())->toBe(0);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(0);

    \Illuminate\Support\Facades\Http::assertNothingSent();
});

test('r33a checkout gratuito rejeita manipulacao da empresa', function (): void {
    [$tenant, $coupon] = r33aCheckoutFixture($this);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/checkout', [
            'plan_code' => 'starter',
            'billing_cycle' => 'monthly',
            'coupon_code' => $coupon->code,
            'tenant_id' => (string) \Illuminate\Support\Str::uuid(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['tenant_id']);

    expect(BillingCharge::count())->toBe(0);
    expect(\App\Models\BillingPayment::count())->toBe(0);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(0);

    expect(
        $tenant->saasSubscription()->firstOrFail()->status
    )->toBe('pending_payment');

    \Illuminate\Support\Facades\Http::assertNothingSent();
});

test('r34a limite global impede segunda empresa de consumir cupao integral', function (): void {
    [$tenant, $coupon] = r33aCheckoutFixture($this, [
        'first_payment_only' => false,
    ]);

    $second = Tenant::create([
        'nome' => 'Empresa B R34',
        'slug' => 'empresa-b-r34',
        'ativo' => true,
    ]);

    $secondSubscription = SaasSubscription::create([
        'tenant_id' => $second->id,
        'saas_plan_id' => $tenant->saasSubscription()->firstOrFail()->saas_plan_id,
        'status' => SaasSubscription::STATUS_PENDING_PAYMENT,
        'billing_cycle' => 'monthly',
        'currency' => 'EUR',
        'starts_at' => now(),
        'metadata' => ['checkout_required' => true],
    ]);

    $checkout = app(\App\Services\SaasInitialCheckoutService::class);

    $first = $checkout->prepare(
        $tenant->id,
        'starter',
        'monthly',
        $coupon->code
    );

    $before = $secondSubscription->fresh()->getAttributes();

    try {

        $checkout->prepare(
            $second->id,
            'starter',
            'monthly',
            $coupon->code
        );

        throw new \RuntimeException(
            'Segunda utilizacao indevidamente aceite.'
        );

    } catch (\Illuminate\Validation\ValidationException $exception) {

        expect(collect($exception->errors())->flatten()->implode(' '))
            ->toContain('Limite global');
    }

    expect(
        $secondSubscription->fresh()->getAttributes()
    )->toBe($before);

    expect(BillingCharge::count())->toBe(1);
    expect(\App\Models\BillingPayment::count())->toBe(1);

    $record = \App\Models\SaasCouponRedemption::query()->sole();

    expect($record->customer_id)->toBe($tenant->id);
    expect($record->billing_charge_id)->toBe($first->id);
    expect($record->status)->toBe('redeemed');
    expect($first->fresh()->status)->toBe('paid');

    \Illuminate\Support\Facades\Http::assertNothingSent();
});

test('r34a cupao consumido na adesao nao pode renovar outro ciclo', function (): void {
    [$tenant, $coupon] = r33aCheckoutFixture($this, [
        'first_payment_only' => false,
    ]);

    $first = app(\App\Services\SaasInitialCheckoutService::class)
        ->prepare(
            $tenant->id,
            'starter',
            'monthly',
            $coupon->code
        );

    $subscription = $tenant->saasSubscription()->firstOrFail();

    $this->travelTo(
        $subscription->current_period_ends_at->copy()->addDay()
    );

    $before = $subscription->fresh()->getAttributes();

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->postJson('/api/saas/renovacao/cupao/ativar', [
            'coupon_code' => $coupon->code,
        ])
        ->assertUnprocessable();

    expect(
        $subscription->fresh()->getAttributes()
    )->toBe($before);

    expect($first->fresh()->status)->toBe('paid');

    expect(BillingCharge::count())->toBe(1);
    expect(\App\Models\BillingPayment::count())->toBe(1);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(1);

    $this->getJson('/api/empresas')->assertStatus(402);

    \Illuminate\Support\Facades\Http::assertNothingSent();
});

test('r34a falha apos gravar ativacao inicial reverte toda a operacao', function (): void {
    [$tenant, $coupon] = r33aCheckoutFixture($this);

    $subscription = $tenant->saasSubscription()->firstOrFail();

    $before = $subscription->getAttributes();
    $tenantBefore = $tenant->fresh()->getAttributes();

    $armed = true;
    $observed = false;

    // Falha injetada depois do UPDATE da subscricao.
    // Existe apenas no ambiente deste teste.

    SaasSubscription::updated(function (
        SaasSubscription $model
    ) use ($subscription, &$armed, &$observed): void {

        if (!$armed ||
            $model->id !== $subscription->id ||
            $model->status !== 'active') {
            return;
        }

        $observed =
            BillingCharge::where('status', 'paid')->count() === 1 &&
            \App\Models\BillingPayment::where('provider', 'internal_coupon')->count() === 1 &&
            \App\Models\SaasCouponRedemption::where('status', 'redeemed')->count() === 1;

        throw new \RuntimeException('R34A_INITIAL_FAILURE');
    });

    $checkout = app(\App\Services\SaasInitialCheckoutService::class);

    try {

        expect(fn () => $checkout->prepare(
            $tenant->id,
            'starter',
            'monthly',
            $coupon->code
        ))->toThrow(
            \RuntimeException::class,
            'R34A_INITIAL_FAILURE'
        );

    } finally {
        $armed = false;
    }

    // Confirmar que a falha ocorreu depois da liquidacao.

    expect($observed)->toBeTrue();

    expect(
        $subscription->fresh()->getAttributes()
    )->toBe($before);

    expect(
        $tenant->fresh()->getAttributes()
    )->toBe($tenantBefore);

    expect(BillingCharge::count())->toBe(0);
    expect(\App\Models\BillingPayment::count())->toBe(0);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(0);

    $this->withHeaders(saasInitialCheckoutHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402);

    // O mesmo cupao deve continuar disponivel apos rollback.

    $charge = $checkout->prepare(
        $tenant->id,
        'starter',
        'monthly',
        $coupon->code
    );

    expect($charge->status)->toBe('paid');
    expect($subscription->fresh()->status)->toBe('active');

    expect(BillingCharge::count())->toBe(1);
    expect(\App\Models\BillingPayment::count())->toBe(1);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(1);

    $this->getJson('/api/empresas')->assertOk();

    \Illuminate\Support\Facades\Http::assertNothingSent();
});


test('S6 checkout valida capacidade efetiva do plano selecionado', function (
    ?int $companies,
    ?int $users,
    array $overrides,
    bool $multiCompany,
    ?string $extraResource,
    bool $allowed
) {
    [$tenant, $coupon] = r33aCheckoutFixture($this);

    if ($overrides !== []) {
        $settings = $tenant->settings ?? [];

        data_set(
            $settings,
            'saas_overrides.limits',
            $overrides
        );

        $tenant->settings = $settings;
        $tenant->save();
    }

    if ($extraResource === 'empresas') {
        $tenant->empresas()->create([
            'nome_empresa' => 'Empresa adicional S6',
            'nif' => '500000018',
        ]);
    }

    if ($extraResource === 'motoristas') {
        $tenant->motoristas()->create([
            'nome_completo' => 'Motorista adicional S6',
        ]);
    }

    if ($extraResource === 'veiculos') {
        $tenant->veiculos()->create([
            'matricula' => 'AA-00-AA',
            'marca' => 'Tesla',
            'modelo' => 'Model 3',
        ]);
    }

    $plan = SaasPlan::create([
        'codigo' => 's6-capacidade',
        'nome' => 'Plano capacidade S6',
        'ativo' => true,
        'ordem' => 80,
        'price_monthly' => '19.90',
        'price_yearly' => '199.90',
        'limits' => [
            'empresas' => $companies,
            'utilizadores' => $users,
            'veiculos' => 0,
            'motoristas' => 0,
        ],
        'features' => [
            'multi_company' => $multiCompany,
        ],
    ]);

    $subscription = $tenant
        ->saasSubscription()
        ->firstOrFail();

    $beforeTenant = $tenant->fresh()->getAttributes();
    $beforeSubscription = $subscription->getAttributes();

    $counts = [
        'empresas' => $tenant->empresas()->count(),
        'veiculos' => $tenant->veiculos()->count(),
        'motoristas' => $tenant->motoristas()->count(),
        'utilizadores' => $tenant->tenantUsers()->count(),
    ];

    $payload = [
        'plan_code' => $plan->codigo,
        'billing_cycle' => 'monthly',
    ];

    $couponPayload = array_merge($payload, [
        'coupon_code' => $coupon->code,
    ]);

    $this->withHeaders(
        saasInitialCheckoutHeaders()
    );

    $quote = $this->postJson(
        '/api/saas/checkout/cupao/cotacao',
        $couponPayload
    );

    if (!$allowed) {
        $quote->assertUnprocessable()
            ->assertJsonValidationErrors('plan_code');

        $this->postJson(
            '/api/saas/checkout',
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors('plan_code');

        $this->postJson(
            '/api/saas/checkout',
            $couponPayload
        )->assertUnprocessable()
            ->assertJsonValidationErrors('plan_code');

        expect(BillingCharge::count())->toBe(0);
        expect(\App\Models\BillingPayment::count())->toBe(0);
        expect(\App\Models\SaasCouponRedemption::count())->toBe(0);

        expect($tenant->fresh()->getAttributes())
            ->toBe($beforeTenant);

        expect($subscription->fresh()->getAttributes())
            ->toBe($beforeSubscription);

        expect($subscription->fresh()->status)
            ->toBe(SaasSubscription::STATUS_PENDING_PAYMENT);
    } else {
        $quote->assertOk()
            ->assertJsonPath('data.total', '0.00');

        expect(BillingCharge::count())->toBe(0);
        expect(\App\Models\SaasCouponRedemption::count())->toBe(0);

        $this->postJson(
            '/api/saas/checkout',
            $payload
        )->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.total', '19.90');

        expect($tenant->fresh()->saas_plan_id)
            ->toBe($plan->id);

        expect($subscription->fresh()->saas_plan_id)
            ->toBe($plan->id);

        expect($subscription->fresh()->status)
            ->toBe(SaasSubscription::STATUS_PENDING_PAYMENT);

        expect(BillingCharge::count())->toBe(1);
        expect(\App\Models\BillingPayment::count())->toBe(0);
    }

    expect($tenant->empresas()->count())
        ->toBe($counts['empresas']);

    expect($tenant->veiculos()->count())
        ->toBe($counts['veiculos']);

    expect($tenant->motoristas()->count())
        ->toBe($counts['motoristas']);

    expect($tenant->tenantUsers()->count())
        ->toBe($counts['utilizadores']);

    \Illuminate\Support\Facades\Http::assertNothingSent();

})->with([
    'empresas insuficientes' => [
        0, 10, [], true, null, false,
    ],
    'utilizadores insuficientes' => [
        1, 0, [], true, null, false,
    ],
    'ambos insuficientes' => [
        0, 0, [], true, null, false,
    ],
    'capacidade exatamente suficiente' => [
        1, 1, [], false, null, true,
    ],
    'capacidade ilimitada' => [
        null, null, [], true, null, true,
    ],
    'override aumenta capacidade' => [
        0, 0,
        ['empresas' => 1, 'utilizadores' => 1],
        false, null, true,
    ],
    'override reduz capacidade' => [
        10, 10,
        ['utilizadores' => 0],
        true, null, false,
    ],
    'multiempresa desativada' => [
        null, 10, [], false, 'empresas', false,
    ],
    'motorista existente sem capacidade' => [
        1, 1, [], true, 'motoristas', false,
    ],
    'veiculo existente sem capacidade' => [
        1, 1, [], true, 'veiculos', false,
    ],
]);

test('S6 cobranca ja preparada permanece idempotente apos reducao do limite', function () {
    saasInitialCheckoutPrice();

    $tenant = saasInitialCheckoutRegister($this);

    $payload = [
        'plan_code' => 'starter',
        'billing_cycle' => 'monthly',
    ];

    $first = $this->withHeaders(
        saasInitialCheckoutHeaders()
    )->postJson(
        '/api/saas/checkout',
        $payload
    )->assertCreated()->json('data.id');

    $plan = $tenant->saasPlan()->firstOrFail();

    $limits = $plan->limits ?? [];
    $limits['utilizadores'] = 0;

    $plan->limits = $limits;
    $plan->save();

    $this->postJson(
        '/api/saas/checkout',
        $payload
    )->assertCreated()
        ->assertJsonPath('data.id', $first)
        ->assertJsonPath('data.total', '19.90');

    expect(BillingCharge::count())->toBe(1);

    expect(
        $tenant->saasSubscription()->firstOrFail()->status
    )->toBe(SaasSubscription::STATUS_PENDING_PAYMENT);
});
