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

test('checkout inicial emite referencia pelo total com cupao', function () {
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    renewalFakeIfthenpay();
    config()->set('billing.coupons.enabled', true);

    $tenant = renewalRegister($this);
    $plan = \App\Models\SaasPlan::where('codigo', 'starter')->firstOrFail();
    $plan->price_monthly = '19.90';
    $plan->save();

    \App\Models\SaasCoupon::create([
        'code' => 'REFERENCIA10',
        'name' => 'Teste de referencia',
        'discount_type' => \App\Models\SaasCoupon::TYPE_PERCENTAGE,
        'discount_value' => '10.00',
        'applies_to' => \App\Models\SaasCoupon::SCOPE_SAAS,
        'enabled' => true,
        'first_payment_only' => true,
    ]);

    $payload = [
        'plan_code' => 'starter',
        'billing_cycle' => 'monthly',
        'coupon_code' => 'REFERENCIA10',
    ];

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/saas/renovacao')
        ->assertOk()
        ->assertJsonPath('data.coupons_enabled', true);

    $this->postJson('/api/saas/checkout/cupao/cotacao', $payload)
        ->assertOk()
        ->assertJsonPath('data.total', '17.91');

    $chargeId = $this->postJson('/api/saas/checkout', $payload)
        ->assertCreated()
        ->assertJsonPath('data.total', '17.91')
        ->json('data.id');

    $paymentId = $this->postJson('/api/saas/renovacao/referencia')
        ->assertCreated()
        ->assertJsonPath('data.charge_id', $chargeId)
        ->assertJsonPath('data.amount', '17.91')
        ->json('data.id');

    $this->postJson('/api/saas/renovacao/referencia')
        ->assertCreated()
        ->assertJsonPath('data.id', $paymentId);

    Http::assertSent(fn ($request) => (string) $request['amount'] === '17.91');
    Http::assertSentCount(1);
    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);
    expect($tenant->saasSubscription()->firstOrFail()->status)
        ->toBe(SaasSubscription::STATUS_PENDING_PAYMENT);
});

function r33bRenewalFixture(
    $test,
    string $cycle = 'monthly',
    array $overrides = []
): array {
    $tenant = renewalRegister($test);
    $subscription = renewalExpired($tenant);

    $subscription->billing_cycle = $cycle;

    $subscription->price_amount = $cycle === 'yearly'
        ? '299.00'
        : '29.90';

    $subscription->save();

    // Criar um periodo anterior efetivamente pago.
    renewalFakeIfthenpay();

    $renewal = app(\App\Services\SaasRenewalService::class);

    $previous = $renewal->issue($tenant->id);

    app(BillingService::class)->confirmPaid($previous);

    $subscription->refresh();

    $test->travelTo(
        $subscription->current_period_ends_at
            ->copy()
            ->addDay()
            ->startOfSecond()
    );

    config(['billing.coupons.enabled' => true]);

    Http::fake();

    $coupon = \App\Models\SaasCoupon::create(array_merge([
        'code' => 'R33BFREE',
        'name' => 'Renovacao gratuita',
        'discount_type' => 'percentage',
        'discount_value' => '100.00',
        'applies_to' => 'saas_subscription',
        'enabled' => true,
        'first_payment_only' => false,
        'max_redemptions' => 1,
        'max_per_customer' => 1,
    ], $overrides));

    return [
        $tenant,
        $subscription,
        $coupon,
        $renewal,
    ];
}

test('r33b renovacao gratuita interna liquida um unico ciclo', function (
    string $cycle,
    string $price,
    array $overrides
): void {

    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this, $cycle, $overrides);

    $previousEnd = $subscription->current_period_ends_at->copy();

    $payment = $renewal->issueFreeRenewal(
        $tenant->id,
        strtolower($coupon->code)
    );

    $charge = $payment->charge;

    $subscription->refresh();

    expect($payment->provider)->toBe('internal_coupon');
    expect($payment->method)->toBe('coupon');
    expect($payment->status)->toBe('paid');
    expect((string) $payment->amount)->toBe('0.00');

    expect($payment->entity)->toBeNull();
    expect($payment->reference)->toBeNull();

    expect($charge->status)->toBe('paid');
    expect((string) $charge->subtotal)->toBe($price);
    expect((string) $charge->discount)->toBe($price);
    expect((string) $charge->total)->toBe('0.00');

    expect(
        data_get($charge->metadata, 'renewal')
    )->toBeTrue();

    expect(
        data_get($charge->metadata, 'previous_period_end')
    )->toBe($previousEnd->toIso8601String());

    expect($subscription->status)->toBe('active');

    expect(
        (string) $subscription->price_amount
    )->toBe($price);

    expect(
        $subscription->current_period_starts_at->gt($previousEnd)
    )->toBeTrue();

    $start = $subscription->current_period_starts_at->copy();
    $end = $subscription->current_period_ends_at->copy();

    expect(
        $end->equalTo(
            $cycle === 'yearly'
                ? $start->copy()->addYear()
                : $start->copy()->addMonth()
        )
    )->toBeTrue();

    $record = \App\Models\SaasCouponRedemption::query()->sole();

    expect($record->status)->toBe('redeemed');
    expect($record->customer_id)->toBe($tenant->id);
    expect($record->billing_charge_id)->toBe($charge->id);

    expect(
        data_get($record->metadata, 'settlement_payment_id')
    )->toBe($payment->id);

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/empresas')
        ->assertOk();

    // Repetir a operacao sem prolongar o periodo.

    $this->travel(5)->minutes();

    expect(
        $renewal->issueFreeRenewal(
            $tenant->id,
            $coupon->code
        )->id
    )->toBe($payment->id);

    expect(
        $subscription->fresh()->current_period_ends_at->equalTo($end)
    )->toBeTrue();

    // O mesmo cupao nao pode renovar outro periodo.

    $this->travelTo($end->copy()->addDay());

    expect(
        fn () => $renewal->issueFreeRenewal(
            $tenant->id,
            $coupon->code
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    expect(BillingCharge::count())->toBe(2);
    expect(BillingPayment::count())->toBe(2);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(1);

    expect(
        $subscription->fresh()->current_period_ends_at->equalTo($end)
    )->toBeTrue();

    Http::assertNothingSent();

})->with([
    'mensal percentual' => [
        'monthly',
        '29.90',
        [],
    ],
    'anual fixo' => [
        'yearly',
        '299.00',
        [
            'discount_type' => 'fixed',
            'discount_value' => '300.00',
        ],
    ],
]);

test('r33b renovacao gratuita recusa cupao invalido sem gravar', function (
    array $overrides,
    bool $moduleEnabled
): void {

    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this, 'monthly', $overrides);

    config([
        'billing.coupons.enabled' => $moduleEnabled,
    ]);

    $before = $subscription->fresh()->getAttributes();

    expect(
        fn () => $renewal->issueFreeRenewal(
            $tenant->id,
            $coupon->code
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    expect(
        $subscription->fresh()->getAttributes()
    )->toBe($before);

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    Http::assertNothingSent();

})->with([
    'parcial' => [
        ['discount_value' => '50.00'],
        true,
    ],
    'multiplo' => [
        ['max_redemptions' => 2],
        true,
    ],
    'desativado' => [
        ['enabled' => false],
        true,
    ],
    'expirado' => [
        ['expires_at' => '2020-01-01 00:00:00'],
        true,
    ],
    'primeira compra ja realizada' => [
        ['first_payment_only' => true],
        true,
    ],
    'modulo desativado' => [
        [],
        false,
    ],
]);

test('r33b renovacao gratuita nao substitui referencia pendente', function (): void {

    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this);

    renewalFakeIfthenpay();

    $pending = $renewal->issue($tenant->id);

    config(['billing.coupons.enabled' => true]);

    Http::fake();

    $beforePayment = $pending->fresh()->getAttributes();

    $beforeCharge = $pending->charge
        ->fresh()
        ->getAttributes();

    $beforeSubscription = $subscription->fresh()->getAttributes();

    expect(
        fn () => $renewal->issueFreeRenewal(
            $tenant->id,
            $coupon->code
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    expect(
        $pending->fresh()->getAttributes()
    )->toBe($beforePayment);

    expect(
        $pending->charge->fresh()->getAttributes()
    )->toBe($beforeCharge);

    expect(
        $subscription->fresh()->getAttributes()
    )->toBe($beforeSubscription);

    expect(BillingCharge::count())->toBe(2);
    expect(BillingPayment::count())->toBe(2);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    Http::assertNothingSent();
});

test('r33b renovacao gratuita respeita estado da subscricao', function (
    string $status
): void {

    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this);

    $subscription->status = $status;

    if ($status === 'active') {

        $subscription->current_period_ends_at =
            now()->addDay();
    }

    $subscription->save();

    $before = $subscription->fresh()->getAttributes();

    expect(
        fn () => $renewal->issueFreeRenewal(
            $tenant->id,
            $coupon->code
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    expect(
        $subscription->fresh()->getAttributes()
    )->toBe($before);

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    Http::assertNothingSent();

})->with([
    'active',
    'suspended',
    'canceled',
]);

test('r33b2 renovacao gratuita por API restaura acesso sem referencia', function (
    string $cycle,
    string $price,
    array $overrides
): void {
    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this, $cycle, $overrides);

    $payload = [
        'coupon_code' => strtolower($coupon->code),
    ];

    $before = $subscription->fresh()->getAttributes();

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402);

    $this->postJson(
        '/api/saas/renovacao/cupao/cotacao',
        $payload
    )
        ->assertOk()
        ->assertJsonPath('data.code', $coupon->code)
        ->assertJsonPath('data.subtotal', $price)
        ->assertJsonPath('data.discount', $price)
        ->assertJsonPath('data.total', '0.00');

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    expect(
        $subscription->fresh()->getAttributes()
    )->toBe($before);

    Http::assertNothingSent();

    $response = $this->postJson(
        '/api/saas/renovacao/cupao/ativar',
        $payload
    )
        ->assertCreated()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.provider', 'internal_coupon')
        ->assertJsonPath('data.method', 'coupon')
        ->assertJsonPath('data.settlement_kind', 'free_coupon')
        ->assertJsonPath('data.amount', '0.00')
        ->assertJsonPath('data.entity', null)
        ->assertJsonPath('data.reference', null);

    $paymentId = $response->json('data.id');
    $chargeId = $response->json('data.charge_id');

    $charge = BillingCharge::findOrFail($chargeId);

    expect($charge->tenant_id)->toBe($tenant->id);
    expect($charge->status)->toBe('paid');
    expect((string) $charge->total)->toBe('0.00');

    $subscription->refresh();

    expect($subscription->status)->toBe('active');

    expect(
        (string) $subscription->price_amount
    )->toBe($price);

    $start = $subscription->current_period_starts_at->copy();
    $end = $subscription->current_period_ends_at->copy();

    expect(
        $end->equalTo(
            $cycle === 'yearly'
                ? $start->copy()->addYear()
                : $start->copy()->addMonth()
        )
    )->toBeTrue();

    $redemption = \App\Models\SaasCouponRedemption::query()->sole();

    expect($redemption->status)->toBe('redeemed');
    expect($redemption->customer_id)->toBe($tenant->id);
    expect($redemption->billing_charge_id)->toBe($chargeId);

    $this->getJson('/api/empresas')->assertOk();

    $this->getJson('/api/saas/renovacao')
        ->assertOk()
        ->assertJsonPath('data.mode', 'active')
        ->assertJsonPath('data.needs_payment', false);

    // Repeticao da mesma confirmacao nao estende o periodo.
    $this->travel(5)->minutes();

    $this->postJson(
        '/api/saas/renovacao/cupao/ativar',
        $payload
    )
        ->assertCreated()
        ->assertJsonPath('data.id', $paymentId);

    expect(
        $subscription->fresh()->current_period_ends_at->equalTo($end)
    )->toBeTrue();

    $this->postJson('/api/saas/renovacao/referencia')
        ->assertUnprocessable();

    expect(BillingCharge::count())->toBe(2);
    expect(BillingPayment::count())->toBe(2);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(1);

    // O mesmo cupao nao pode liquidar o ciclo seguinte.
    $this->travelTo($end->copy()->addDay());

    $this->postJson(
        '/api/saas/renovacao/cupao/ativar',
        $payload
    )->assertUnprocessable();

    expect(BillingCharge::count())->toBe(2);
    expect(BillingPayment::count())->toBe(2);

    Http::assertNothingSent();

    // O ciclo seguinte conserva o preco integral.
    renewalFakeIfthenpay();

    $this->postJson('/api/saas/renovacao/referencia')
        ->assertCreated()
        ->assertJsonPath('data.amount', $price);

    expect(
        $subscription->fresh()->current_period_ends_at->equalTo($end)
    )->toBeTrue();

    expect(BillingCharge::count())->toBe(3);
    expect(BillingPayment::count())->toBe(3);

    Http::assertSentCount(1);

})->with([
    'mensal percentual' => [
        'monthly',
        '29.90',
        [],
    ],
    'anual fixo' => [
        'yearly',
        '299.00',
        [
            'discount_type' => 'fixed',
            'discount_value' => '300.00',
        ],
    ],
]);

test('r33b2 renovacao gratuita rejeita cupao inelegivel na API', function (
    array $overrides
): void {
    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this, 'monthly', $overrides);

    $before = $subscription->fresh()->getAttributes();

    $payload = ['coupon_code' => $coupon->code];

    $this->withHeaders(renewalHeaders())
        ->postJson('/api/saas/renovacao/cupao/cotacao', $payload)
        ->assertUnprocessable();

    $this->postJson('/api/saas/renovacao/cupao/ativar', $payload)
        ->assertUnprocessable();

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    expect(
        $subscription->fresh()->getAttributes()
    )->toBe($before);

    $this->getJson('/api/empresas')->assertStatus(402);

    Http::assertNothingSent();

})->with([
    'desconto parcial' => [
        ['discount_value' => '50.00'],
    ],
    'utilizacao multipla' => [
        ['max_redemptions' => 2],
    ],
    'primeira compra ja realizada' => [
        ['first_payment_only' => true],
    ],
    'cupao expirado' => [
        ['expires_at' => '2020-01-01 00:00:00'],
    ],
]);

test('r33b2 renovacao gratuita exige autenticacao', function (): void {
    foreach (['cotacao', 'ativar'] as $action) {

        $this->withHeaders(renewalHeaders())
            ->postJson(
                "/api/saas/renovacao/cupao/{$action}",
                ['coupon_code' => 'R33BFREE']
            )->assertUnauthorized();
    }

    expect(BillingCharge::count())->toBe(0);
    expect(BillingPayment::count())->toBe(0);
});

test('r33b2 renovacao gratuita exige administrador da empresa', function (): void {
    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this);

    UserRole::query()
        ->where('user_id', auth()->id())
        ->delete();

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/saas/renovacao')
        ->assertOk()
        ->assertJsonPath('data.can_manage', false);

    foreach (['cotacao', 'ativar'] as $action) {

        $this->postJson(
            "/api/saas/renovacao/cupao/{$action}",
            ['coupon_code' => $coupon->code]
        )->assertForbidden();
    }

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    Http::assertNothingSent();
});

test('r33b2 renovacao gratuita rejeita dados manipulados', function (): void {
    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this);

    $payload = [
        'coupon_code' => $coupon->code,
        'tenant_id' => (string) \Illuminate\Support\Str::uuid(),
        'amount' => '0.00',
        'billing_cycle' => 'yearly',
        'period_end' => '2099-12-31',
    ];

    foreach (['cotacao', 'ativar'] as $action) {

        $this->withHeaders(renewalHeaders())
            ->postJson(
                "/api/saas/renovacao/cupao/{$action}",
                $payload
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'tenant_id',
                'amount',
                'billing_cycle',
                'period_end',
            ]);
    }

    // Um codigo nao deve ser ignorado pela rota convencional.
    $this->postJson('/api/saas/renovacao/referencia', [
        'coupon_code' => $coupon->code,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['coupon_code']);

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    Http::assertNothingSent();
});

test('r33b2 renovacao gratuita nao substitui cobranca pendente', function (): void {
    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this);

    renewalFakeIfthenpay();

    $pending = $renewal->issue($tenant->id);

    config(['billing.coupons.enabled' => true]);

    Http::fake();

    $before = $pending->fresh()->getAttributes();
    $beforeCharge = $pending->charge->fresh()->getAttributes();

    foreach (['cotacao', 'ativar'] as $action) {

        $this->withHeaders(renewalHeaders())
            ->postJson(
                "/api/saas/renovacao/cupao/{$action}",
                ['coupon_code' => $coupon->code]
            )->assertUnprocessable();
    }

    expect($pending->fresh()->getAttributes())->toBe($before);

    expect(
        $pending->charge->fresh()->getAttributes()
    )->toBe($beforeCharge);

    expect(BillingCharge::count())->toBe(2);
    expect(BillingPayment::count())->toBe(2);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    Http::assertNothingSent();
});

test('r33b2 renovacao gratuita revalida cupao apos cotacao', function (): void {
    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this);

    $payload = ['coupon_code' => $coupon->code];

    $this->withHeaders(renewalHeaders())
        ->postJson(
            '/api/saas/renovacao/cupao/cotacao',
            $payload
        )
        ->assertOk()
        ->assertJsonPath('data.total', '0.00');

    // Simular desativacao da campanha entre os pedidos.
    $coupon->enabled = false;
    $coupon->save();

    $before = $subscription->fresh()->getAttributes();

    $this->postJson(
        '/api/saas/renovacao/cupao/ativar',
        $payload
    )->assertUnprocessable();

    expect(
        $subscription->fresh()->getAttributes()
    )->toBe($before);

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    expect(
        \App\Models\SaasCouponRedemption::count()
    )->toBe(0);

    Http::assertNothingSent();
});

test('r34a falha apos gravar renovacao preserva historico e liberta cupao', function (): void {
    [$tenant, $subscription, $coupon, $renewal] =
        r33bRenewalFixture($this);

    $before = $subscription->fresh()->getAttributes();

    $oldCharge = BillingCharge::query()->sole();
    $oldPayment = BillingPayment::query()->sole();

    $chargeBefore = $oldCharge->getAttributes();
    $paymentBefore = $oldPayment->getAttributes();

    $armed = true;
    $observed = false;

    SaasSubscription::updated(function (
        SaasSubscription $model
    ) use ($subscription, &$armed, &$observed): void {

        if (!$armed ||
            $model->id !== $subscription->id ||
            $model->status !== 'active' ||
            !$model->isDirty('current_period_ends_at')) {
            return;
        }

        $observed =
            BillingCharge::where('status', 'paid')->count() === 2 &&
            BillingPayment::where('provider', 'internal_coupon')->count() === 1 &&
            \App\Models\SaasCouponRedemption::where('status', 'redeemed')->count() === 1;

        throw new \RuntimeException('R34A_RENEWAL_FAILURE');
    });

    try {

        expect(fn () => $renewal->issueFreeRenewal(
            $tenant->id,
            $coupon->code
        ))->toThrow(
            \RuntimeException::class,
            'R34A_RENEWAL_FAILURE'
        );

    } finally {
        $armed = false;
    }

    expect($observed)->toBeTrue();

    expect(
        $subscription->fresh()->getAttributes()
    )->toBe($before);

    expect(
        $oldCharge->fresh()->getAttributes()
    )->toBe($chargeBefore);

    expect(
        $oldPayment->fresh()->getAttributes()
    )->toBe($paymentBefore);

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(0);

    $this->withHeaders(renewalHeaders())
        ->getJson('/api/empresas')
        ->assertStatus(402);

    // Retentar apos rollback, sem perder o historico.

    $payment = $renewal->issueFreeRenewal(
        $tenant->id,
        $coupon->code
    );

    expect($payment->provider)->toBe('internal_coupon');
    expect($subscription->fresh()->status)->toBe('active');

    expect(BillingCharge::count())->toBe(2);
    expect(BillingPayment::count())->toBe(2);
    expect(\App\Models\SaasCouponRedemption::count())->toBe(1);

    expect(
        $oldCharge->fresh()->getAttributes()
    )->toBe($chargeBefore);

    expect(
        $oldPayment->fresh()->getAttributes()
    )->toBe($paymentBefore);

    $this->getJson('/api/empresas')->assertOk();

    Http::assertNothingSent();
});
