<?php

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use App\Services\Billing\BillingService;
use App\Services\SaasAdvancePaymentService;
use App\Services\SaasAdvanceQuoteService;
use App\Services\SaasRenewalService;
use App\Services\SaasSubscriptionService;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SaasPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();

    $this->seed([
        RoleSeeder::class,
        SaasPlanSeeder::class,
    ]);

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

    config()->set('billing.coupons.enabled', true);

    Http::fake([
        'https://frotapro-payments.invalid/*' =>
            fn ($request) => Http::response([
                'Status' => '0',
                'Message' => 'OK',
                'OrderId' => $request['orderId'],
                'Amount' => $request['amount'],
                'Entity' => '11990',
                'Reference' => '123456789',
                'RequestId' => 'FAKE-'.$request['orderId'],
            ]),
    ]);
});

function advancePaymentFixture(
    $test,
    string $status = 'trialing',
    string $cycle = 'yearly'
): SaasSubscription {
    $test->post('/registar', [
        'name' => 'Gestor Pagamento',
        'email' => 'advance-payment@frotapro.test',
        'phone' => '+351 910 000 000',
        'password' => 'SenhaTeste123',
        'password_confirmation' => 'SenhaTeste123',
        'company_name' => 'Frota Antecipacao Lda',
        'company_nif' => '500123454',
        'company_email' => 'geral@antecipacao.test',
        'company_phone' => '+351 210 000 000',
        'terms' => true,
    ])->assertRedirect('/onboarding');

    $s = Tenant::query()
        ->where('nif', '500123454')
        ->firstOrFail()
        ->saasSubscription()
        ->firstOrFail();

    $s->update([
        'status' => $status,
        'billing_cycle' => $cycle,

        'price_amount' =>
            $cycle === 'yearly' ? '49.98' : '29.90',

        'currency' => 'EUR',
        'metadata' => [],

        'trial_ends_at' =>
            $status === 'trialing'
                ? now()->addDay()
                : null,

        'current_period_starts_at' =>
            now()->subMonthNoOverflow(),

        'current_period_ends_at' =>
            now()->addDays(20),
    ]);

    return $s->refresh();
}

function advancePaymentQuote(
    SaasSubscription $s,
    int $periods = 1
): array {
    return app(SaasAdvanceQuoteService::class)
        ->quote($s->tenant_id, $periods);
}

function advancePaymentIssue(
    SaasSubscription $s,
    array $q
): BillingPayment {
    return app(SaasAdvancePaymentService::class)
        ->issue(
            $s->tenant_id,
            $q['periods'],
            $q['quote_key']
        );
}

test('advance payment preserves trial and is idempotent before and after settlement', function () {
    $s = advancePaymentFixture($this);

    $q = advancePaymentQuote($s);
    $before = $s->getAttributes();

    $p = advancePaymentIssue($s, $q);

    expect($p->amount)->toBe('49.98');

    expect(
        advancePaymentIssue($s, $q)->id
    )->toBe($p->id);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    $billing = app(BillingService::class);

    $billing->confirmPaid($p);

    expect($s->refresh()->status)->toBe('active');

    expect(
        $s->current_period_ends_at->toIso8601String()
    )->toBe($q['period_end']);

    $after = $s->getAttributes();

    $billing->confirmPaid($p);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($after);

    expect(
        advancePaymentIssue($s, $q)->id
    )->toBe($p->id);

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    Http::assertSentCount(1);
});

test('advance payment extends active monthly period without shortening current access', function () {
    $s = advancePaymentFixture(
        $this,
        'active',
        'monthly'
    );

    $start = $s->current_period_starts_at
        ->toIso8601String();

    $q = advancePaymentQuote($s, 6);

    $p = advancePaymentIssue($s, $q);

    expect($p->amount)->toBe('179.40');

    app(BillingService::class)->confirmPaid($p);

    expect(
        $s->refresh()
            ->current_period_starts_at
            ->toIso8601String()
    )->toBe($start);

    expect(
        $s->current_period_ends_at->toIso8601String()
    )->toBe($q['period_end']);
});

test('advance payment rejects stale quote before calling provider', function () {
    $s = advancePaymentFixture($this);

    $q = advancePaymentQuote($s);

    $s->update([
        'price_amount' => '59.98',
    ]);

    expect(
        fn () => advancePaymentIssue($s, $q)
    )->toThrow(ValidationException::class);

    expect(BillingCharge::count())->toBe(0);

    Http::assertNothingSent();
});

test('advance payment blocks competing quote and administrative billing while pending', function () {
    $s = advancePaymentFixture(
        $this,
        'active',
        'monthly'
    );

    $one = advancePaymentQuote($s, 1);
    $three = advancePaymentQuote($s, 3);

    advancePaymentIssue($s, $one);

    expect(
        fn () => advancePaymentIssue($s, $three)
    )->toThrow(ValidationException::class);

    expect(
        fn () => app(BillingService::class)
            ->createForSubscription($s)
    )->toThrow(ValidationException::class);

    expect(BillingCharge::count())->toBe(1);

    Http::assertSentCount(1);
});

test('advance payment uses pending reference when trial expires and grants full interval', function () {
    $s = advancePaymentFixture($this);

    $q = advancePaymentQuote($s);
    $p = advancePaymentIssue($s, $q);

    $this->travel(2)->days();

    $existing = app(SaasRenewalService::class)
        ->issue($s->tenant_id);

    expect($existing->id)->toBe($p->id);

    $expected = now()
        ->addYearNoOverflow()
        ->toDateTimeString();

    app(BillingService::class)->confirmPaid($p);

    expect(
        $s->refresh()
            ->current_period_ends_at
            ->toDateTimeString()
    )->toBe($expected);

    expect(BillingCharge::count())->toBe(1);

    Http::assertSentCount(1);
});

test('advance payment protects acquired period and allows suspension without reactivation', function () {
    $s = advancePaymentFixture($this);

    $p = advancePaymentIssue(
        $s,
        advancePaymentQuote($s)
    );

    $admin = app(SaasSubscriptionService::class);

    expect(
        fn () => $admin->updateTerms($s, [
            'billing_cycle' => 'monthly',
            'price_amount' => '29.90',
            'currency' => 'EUR',
        ])
    )->toThrow(ValidationException::class);

    $admin->applyAction($s, 'suspend');

    app(BillingService::class)->confirmPaid($p);

    expect($s->refresh()->status)->toBe('suspended');

    $end = $s->current_period_ends_at
        ->toDateTimeString();

    expect(
        fn () => $admin->applyAction($s, 'cancel_now')
    )->toThrow(ValidationException::class);

    $admin->applyAction($s, 'reactivate');

    expect($s->refresh()->status)->toBe('active');

    expect(
        $s->current_period_ends_at->toDateTimeString()
    )->toBe($end);
});

test('advance payment rollback preserves pending records on incompatible settlement', function () {
    $s = advancePaymentFixture($this);

    $p = advancePaymentIssue(
        $s,
        advancePaymentQuote($s)
    );

    $s->update([
        'price_amount' => '59.98',
    ]);

    expect(
        fn () => app(BillingService::class)
            ->confirmPaid($p)
    )->toThrow(ValidationException::class);

    expect(
        $p->refresh()->status
    )->toBe('pending');

    expect(
        $p->charge()->firstOrFail()->status
    )->toBe('pending');

    expect(
        $s->refresh()->status
    )->toBe('trialing');
});

test('advance payment does not reissue an expired reference', function () {
    $s = advancePaymentFixture($this);

    $q = advancePaymentQuote($s);

    $p = advancePaymentIssue($s, $q);

    $p->update([
        'expires_at' => now()->subSecond(),
    ]);

    expect(
        fn () => advancePaymentIssue($s, $q)
    )->toThrow(ValidationException::class);

    expect(BillingPayment::count())->toBe(1);

    Http::assertSentCount(1);
});


test('advance issue API requires authentication', function () {
    config()->set('billing.advance_payments.enabled', true);

    $this->postJson(
        '/api/saas/renovacao/antecipacao/referencia',
        [
            'periods' => 1,
            'quote_key' => str_repeat('a', 64),
        ]
    )->assertUnauthorized();

    expect(BillingCharge::count())->toBe(0);
    Http::assertNothingSent();
});

test('advance issue API is disabled by default while quote remains available', function () {
    $s = advancePaymentFixture($this);

    $this->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ]);

    expect(
        config('billing.advance_payments.enabled', false)
    )->toBeFalse();

    $q = $this->postJson(
        '/api/saas/renovacao/antecipacao/cotacao',
        ['periods' => 1]
    )->assertOk()
        ->assertJsonPath('data.issuance_enabled', false)
        ->assertJsonPath('data.total', '49.98')
        ->json('data');

    $this->postJson(
        '/api/saas/renovacao/antecipacao/referencia',
        [
            'periods' => 1,
            'quote_key' => $q['quote_key'],
        ]
    )->assertStatus(503);

    expect(BillingCharge::count())->toBe(0);
    expect(BillingPayment::count())->toBe(0);
    Http::assertNothingSent();
});

test('advance issue API requires tenant administrator even when enabled', function () {
    $s = advancePaymentFixture($this);

    config()->set('billing.advance_payments.enabled', true);

    \App\Models\UserRole::query()
        ->where('user_id', auth()->id())
        ->delete();

    $this->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ])->postJson(
        '/api/saas/renovacao/antecipacao/referencia',
        [
            'periods' => 1,
            'quote_key' => str_repeat('a', 64),
        ]
    )->assertForbidden();

    expect(BillingCharge::count())->toBe(0);
    Http::assertNothingSent();
});

test('advance issue API rejects manipulated fields and invalid quote identity', function () {
    $s = advancePaymentFixture($this);

    config()->set('billing.advance_payments.enabled', true);

    $this->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ]);

    $q = advancePaymentQuote($s);

    $url = '/api/saas/renovacao/antecipacao/referencia';

    $this->postJson($url, [
        'periods' => 1,
        'quote_key' => $q['quote_key'],
        'tenant_id' => 'another-tenant',
    ])->assertUnprocessable();

    $this->postJson($url, [
        'periods' => 1,
        'quote_key' => $q['quote_key'],
        'amount' => '0.01',
    ])->assertUnprocessable();

    $this->postJson($url, [
        'periods' => 1,
        'quote_key' => str_repeat('a', 64),
    ])->assertUnprocessable();

    expect(BillingCharge::count())->toBe(0);
    expect(BillingPayment::count())->toBe(0);
    Http::assertNothingSent();
});

test('advance issue API returns only permitted fields and reuses same payment', function () {
    $s = advancePaymentFixture($this);

    config()->set('billing.advance_payments.enabled', true);

    $this->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ]);

    $q = $this->postJson(
        '/api/saas/renovacao/antecipacao/cotacao',
        ['periods' => 1]
    )->assertOk()
        ->assertJsonPath('data.issuance_enabled', true)
        ->json('data');

    $payload = [
        'periods' => 1,
        'quote_key' => $q['quote_key'],
    ];

    $url = '/api/saas/renovacao/antecipacao/referencia';

    $first = $this->postJson($url, $payload)
        ->assertCreated()
        ->assertJsonPath('data.tenant_id', $s->tenant_id)
        ->assertJsonPath('data.amount', '49.98')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.entity', '11990')
        ->assertJsonPath('data.reference', '123456789')
        ->assertJsonMissingPath('data.metadata')
        ->assertJsonMissingPath('data.external_id')
        ->assertJsonMissingPath('data.provider_reference');

    $this->postJson($url, $payload)
        ->assertCreated()
        ->assertJsonPath(
            'data.id',
            $first->json('data.id')
        );

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);
    expect($s->refresh()->status)->toBe('trialing');

    Http::assertSentCount(1);
});


test('expired advance reference cannot be replaced automatically by ordinary renewal', function () {
    $s = advancePaymentFixture($this);

    $q = advancePaymentQuote($s);

    $p = advancePaymentIssue($s, $q);

    $p->update([
        'expires_at' => now()->subSecond(),
    ]);

    $this->travel(2)->days();

    expect(
        fn () => app(SaasRenewalService::class)
            ->issue($s->tenant_id)
    )->toThrow(ValidationException::class);

    expect($p->refresh()->status)
        ->toBe('pending');

    expect($p->charge()->firstOrFail()->status)
        ->toBe('pending');

    expect($s->refresh()->status)
        ->toBe('trialing');

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);

    Http::assertSentCount(1);
});


function advanceRecoveryAdmin($test): \App\Models\User
{
    $admin = \App\Models\User::factory()->create([
        'ativo' => true,
    ]);

    $role = \App\Models\Role::query()
        ->where('codigo', 'super_admin')
        ->firstOrFail();

    \App\Models\UserRole::create([
        'user_id' => $admin->id,
        'role_id' => $role->id,
        'tenant_id' => null,
    ]);

    $test->actingAs($admin);

    return $admin;
}

function advanceRecoveryEvidence(
    BillingPayment $p
): array {
    config()->set(
        'billing.providers.ifthenpay.backoffice_key',
        'RECOVERY-TEST-NOT-REAL'
    );

    config()->set(
        'billing.providers.ifthenpay.reconciliation_url',
        'https://frotapro-recovery.invalid/read'
    );

    return [
        'orderId' => $p->provider_reference,
        'requestId' => $p->external_id,
        'reference' => $p->reference,
        'entity' => 'MB',
        'amount' => $p->amount,
    ];
}

function advanceRecoveryUrl(
    BillingPayment $p
): string {
    return
        '/api/backoffice/faturacao/pagamentos-tardios/antecipacoes/'
        .$p->billing_charge_id
        .'/recuperar';
}

test('admin recovers confirmed advance even after local reference expiry without duplicating access', function () {

    config()->set(
        'billing.providers.ifthenpay.sandbox',
        false
    );

    $s = advancePaymentFixture($this);

    $q = advancePaymentQuote($s);

    $p = advancePaymentIssue($s, $q);

    $p->update([
        'expires_at' => now()->subSecond(),
    ]);

    $admin = advanceRecoveryAdmin($this);

    $evidence = advanceRecoveryEvidence($p);

    Http::fake([
        'https://frotapro-recovery.invalid/read' =>
            Http::response([
                'status' => 200,
                'payments' => [$evidence],
            ]),
    ]);

    $this->postJson(
        advanceRecoveryUrl($p),
        []
    )->assertOk()
        ->assertJsonPath(
            'data.financial_state_changed',
            true
        );

    expect($p->refresh()->status)
        ->toBe('paid');

    expect($p->charge()->firstOrFail()->status)
        ->toBe('paid');

    expect($s->refresh()->status)
        ->toBe('active');

    expect(
        $s->current_period_ends_at->toIso8601String()
    )->toBe($q['period_end']);

    expect(data_get(
        $p->metadata,
        'advance_recovery.verified_by_user_id'
    ))->toBe($admin->id);

    $after = $s->getAttributes();

    $this->postJson(
        advanceRecoveryUrl($p),
        []
    )->assertNotFound();

    app(BillingService::class)
        ->confirmPaid($p);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($after);

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(1);
});

test('advance recovery refuses divergent pending duplicate and absent provider evidence', function () {

    config()->set(
        'billing.providers.ifthenpay.sandbox',
        false
    );

    $s = advancePaymentFixture($this);

    $p = advancePaymentIssue(
        $s,
        advancePaymentQuote($s)
    );

    advanceRecoveryAdmin($this);

    $e = advanceRecoveryEvidence($p);

    Http::fake([
        'https://frotapro-recovery.invalid/read' =>
            Http::sequence()
                ->push([
                    'payments' => [
                        array_replace($e, [
                            'amount' => '0.01',
                        ]),
                    ],
                ])
                ->push([
                    'payments' => [
                        array_replace($e, [
                            'status' => 'pending',
                        ]),
                    ],
                ])
                ->push([
                    'payments' => [
                        array_replace($e, [
                            'entity' => '99999',
                        ]),
                    ],
                ])
                ->push([
                    'payments' => [$e, $e],
                ])
                ->push([
                    'payments' => [],
                ]),
    ]);

    $url = advanceRecoveryUrl($p);

    $this->postJson($url, [
        'amount' => '0.01',
    ])->assertUnprocessable();

    for ($i = 0; $i < 5; $i++) {
        $this->postJson(
            $url,
            []
        )->assertUnprocessable();
    }

    expect($p->refresh()->status)
        ->toBe('pending');

    expect($p->charge()->firstOrFail()->status)
        ->toBe('pending');

    expect($s->refresh()->status)
        ->toBe('trialing');

    expect(data_get(
        $p->metadata,
        'advance_recovery'
    ))->toBeNull();
});

test('advance recovery refuses non-admin and simulated payments', function () {

    $s = advancePaymentFixture($this);

    $p = advancePaymentIssue(
        $s,
        advancePaymentQuote($s)
    );

    $url = advanceRecoveryUrl($p);

    $this->postJson(
        $url,
        []
    )->assertForbidden();

    advanceRecoveryAdmin($this);

    $metadata = $p->metadata;

    $metadata['sandbox'] = true;

    $p->update([
        'metadata' => $metadata,
    ]);

    advanceRecoveryEvidence($p);

    $this->postJson(
        $url,
        []
    )->assertUnprocessable();

    expect($p->refresh()->status)
        ->toBe('pending');

    Http::assertSentCount(1);
});

test('advance recovery without a local reference never manufactures a payment', function () {

    config()->set(
        'billing.providers.ifthenpay.sandbox',
        false
    );

    $s = advancePaymentFixture($this);

    $p = advancePaymentIssue(
        $s,
        advancePaymentQuote($s)
    );

    $url = advanceRecoveryUrl($p);

    advanceRecoveryAdmin($this);

    advanceRecoveryEvidence($p);

    $charge = $p->charge;

    // Isolated SQLite fixture only.
    $p->delete();

    $this->postJson(
        $url,
        []
    )->assertUnprocessable();

    expect($charge->refresh()->status)
        ->toBe('pending');

    expect(BillingPayment::count())
        ->toBe(0);

    Http::assertSentCount(1);
});

test('advance recovery rolls back when contracted price is no longer compatible', function () {

    config()->set(
        'billing.providers.ifthenpay.sandbox',
        false
    );

    $s = advancePaymentFixture($this);

    $p = advancePaymentIssue(
        $s,
        advancePaymentQuote($s)
    );

    advanceRecoveryAdmin($this);

    $e = advanceRecoveryEvidence($p);

    $s->update([
        'price_amount' => '59.98',
    ]);

    Http::fake([
        'https://frotapro-recovery.invalid/read' =>
            Http::response([
                'payments' => [$e],
            ]),
    ]);

    $this->postJson(
        advanceRecoveryUrl($p),
        []
    )->assertUnprocessable();

    expect($p->refresh()->status)
        ->toBe('pending');

    expect($p->charge()->firstOrFail()->status)
        ->toBe('pending');

    expect($s->refresh()->status)
        ->toBe('trialing');

    expect(data_get(
        $p->metadata,
        'advance_recovery'
    ))->toBeNull();
});


function advanceUncertainFixture($test): array
{
    config()->set(
        'billing.providers.ifthenpay.sandbox',
        false
    );

    $s = advancePaymentFixture($test);
    $q = advancePaymentQuote($s);

    config()->set(
        'billing.providers.ifthenpay.multibanco_url',
        'https://frotapro-uncertain.invalid/mb'
    );

    Http::fake([
        'https://frotapro-uncertain.invalid/mb' =>
            Http::response([], 503),
    ]);

    expect(
        fn () => advancePaymentIssue($s, $q)
    )->toThrow(\RuntimeException::class);

    $charge = BillingCharge::query()
        ->where('tenant_id', $s->tenant_id)
        ->firstOrFail();

    expect($charge->status)
        ->toBe('pending');

    expect(
        data_get(
            $charge->metadata,
            'advance_issuance.state'
        )
    )->toBe('started');

    expect(
        data_get(
            $charge->metadata,
            'advance_issuance.token_hash'
        )
    )->toBeNull();

    expect($charge->payments()->count())
        ->toBe(0);

    Http::assertSentCount(1);

    return [$s, $q, $charge];
}

function advanceMissingEvidence(
    BillingCharge $charge
): array {
    config()->set(
        'billing.providers.ifthenpay.backoffice_key',
        'MISSING-RECOVERY-TEST'
    );

    config()->set(
        'billing.providers.ifthenpay.reconciliation_url',
        'https://frotapro-missing.invalid/read'
    );

    return [
        'orderId' => $charge->number,

        'requestId' =>
            'RECOVER-'.$charge->number,

        'reference' =>
            '007875810',

        'entity' =>
            'MB',

        'subEntity' =>
            (string) config(
                'billing.providers.ifthenpay.mb_key'
            ),

        'amount' =>
            (string) $charge->total,

        'paymentDate' =>
            now()->format('d-m-Y H:i:s'),
    ];
}

function advanceMissingUrl(
    BillingCharge $charge
): string {
    return
        '/api/backoffice/faturacao/pagamentos-tardios/antecipacoes/'
        .$charge->id
        .'/recuperar-sem-referencia';
}

test('uncertain advance retains one-time issuance claim and cannot contact provider again', function () {

    [$s, $q, $charge] =
        advanceUncertainFixture($this);

    expect(
        fn () => advancePaymentIssue($s, $q)
    )->toThrow(ValidationException::class);

    expect(
        fn () => app(BillingService::class)
            ->createPayment(
                $charge,
                'ifthenpay',
                BillingPayment::METHOD_MULTIBANCO
            )
    )->toThrow(ValidationException::class);

    expect(
        fn () => app(BillingService::class)
            ->createAdvancePayment(
                $charge,
                'unauthorized-token'
            )
    )->toThrow(ValidationException::class);

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(0);

    expect($s->refresh()->status)
        ->toBe('trialing');

    Http::assertSentCount(1);
});

test('missing advance recovery reconstructs verified payment once and accepts later callback', function () {

    [$s, $q, $charge] =
        advanceUncertainFixture($this);

    $admin = advanceRecoveryAdmin($this);

    $e = advanceMissingEvidence($charge);

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::response([
                'status' => 200,
                'payments' => [$e],
            ]),
    ]);

    $url = advanceMissingUrl($charge);

    $this->postJson($url, [])
        ->assertOk()
        ->assertJsonPath(
            'data.financial_state_changed',
            true
        );

    $payment = $charge->payments()
        ->firstOrFail();

    expect($payment->status)
        ->toBe('paid');

    expect($payment->reference)
        ->toBe('007875810');

    expect($payment->entity)
        ->toBeNull();

    expect($payment->expires_at)
        ->toBeNull();

    expect($payment->external_id)
        ->toBe($e['requestId']);

    expect(data_get(
        $payment->metadata,
        'advance_recovery.verified_by_user_id'
    ))->toBe($admin->id);

    expect(data_get(
        $payment->metadata,
        'advance_recovery.provider_payment_date'
    ))->toBe($e['paymentDate']);

    expect(data_get(
        $charge->refresh()->metadata,
        'advance_issuance.state'
    ))->toBe('recovered');

    expect($charge->status)
        ->toBe('paid');

    expect($s->refresh()->status)
        ->toBe('active');

    expect(
        $s->current_period_ends_at->toIso8601String()
    )->toBe($q['period_end']);

    $after = $s->getAttributes();

    $this->postJson($url, [])
        ->assertNotFound();

    config()->set(
        'billing.providers.ifthenpay.callback_key',
        'RECOVERED-CALLBACK-TEST'
    );

    $callback = '/api/payments/ifthenpay/callback?' .
        http_build_query([
            'key' =>
                'RECOVERED-CALLBACK-TEST',

            'orderId' =>
                $e['orderId'],

            'requestId' =>
                $e['requestId'],

            'reference' =>
                $e['reference'],

            'entity' =>
                '11990',

            'amount' =>
                $e['amount'],

            'payment_datetime' =>
                $e['paymentDate'],
        ]);

    $this->get($callback)
        ->assertOk()
        ->assertSeeText('OK');

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($after);

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(1);
});

test('missing advance recovery rejects absent ambiguous and incompatible provider evidence', function () {

    [$s, $q, $charge] =
        advanceUncertainFixture($this);

    advanceRecoveryAdmin($this);

    $e = advanceMissingEvidence($charge);

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::sequence()
                ->push([
                    'status' => 200,
                    'payments' => [],
                ])
                ->push([
                    'status' => 200,
                    'payments' => [$e, $e],
                ])
                ->push([
                    'status' => 200,
                    'payments' => [
                        array_replace($e, [
                            'subEntity' => 'OTHER-ACCOUNT',
                        ]),
                    ],
                ])
                ->push([
                    'status' => 200,
                    'payments' => [
                        array_replace($e, [
                            'amount' => '0.01',
                        ]),
                    ],
                ])
                ->push([
                    'status' => 200,
                    'payments' => [
                        array_replace($e, [
                            'status' => 'pending',
                        ]),
                    ],
                ]),
    ]);

    $url = advanceMissingUrl($charge);

    $this->postJson($url, [
        'amount' => '0.01',
    ])->assertUnprocessable();

    for ($i = 0; $i < 5; $i++) {

        $this->postJson($url, [])
            ->assertUnprocessable();
    }

    expect($charge->refresh()->status)
        ->toBe('pending');

    expect($s->refresh()->status)
        ->toBe('trialing');

    expect(BillingPayment::count())
        ->toBe(0);
});

test('missing advance recovery rolls back reconstructed payment on incompatible subscription', function () {

    [$s, $q, $charge] =
        advanceUncertainFixture($this);

    advanceRecoveryAdmin($this);

    $e = advanceMissingEvidence($charge);

    $s->update([
        'price_amount' => '59.98',
    ]);

    $before = $charge->getAttributes();

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::response([
                'status' => 200,
                'payments' => [$e],
            ]),
    ]);

    $this->postJson(
        advanceMissingUrl($charge),
        []
    )->assertUnprocessable();

    expect(BillingPayment::count())
        ->toBe(0);

    expect(
        $charge->refresh()->getAttributes()
    )->toEqual($before);

    expect($s->refresh()->status)
        ->toBe('trialing');
});

test('missing advance recovery requires superadmin and verified production issuance evidence', function () {

    [$s, $q, $charge] =
        advanceUncertainFixture($this);

    $url = advanceMissingUrl($charge);

    $this->postJson($url, [])
        ->assertForbidden();

    advanceRecoveryAdmin($this);

    advanceMissingEvidence($charge);

    $original = $charge->metadata;

    $metadata = $original;

    unset($metadata['advance_issuance']);

    $charge->update([
        'metadata' => $metadata,
    ]);

    $this->postJson($url, [])
        ->assertUnprocessable();

    $metadata = $original;

    $metadata['advance_issuance']['sandbox'] =
        true;

    $charge->update([
        'metadata' => $metadata,
    ]);

    $this->postJson($url, [])
        ->assertUnprocessable();

    $charge->update([
        'metadata' => $original,
    ]);

    config()->set(
        'billing.providers.ifthenpay.mb_key',
        'DIFFERENT-TEST-KEY'
    );

    $this->postJson($url, [])
        ->assertUnprocessable();

    expect(BillingPayment::count())
        ->toBe(0);

    expect($charge->refresh()->status)
        ->toBe('pending');

    Http::assertSentCount(1);
});


function advanceClosureUrl(
    BillingCharge $charge
): string {
    return
        '/api/backoffice/faturacao/pagamentos-tardios/antecipacoes/'
        .$charge->id
        .'/encerrar';
}

function advanceClosureBody(
    BillingCharge $charge,
    bool $providerConfirmed = false
): array {
    $body = [
        'confirmation' => $charge->number,
        'notes' => 'Encerramento administrativo devidamente justificado.',
    ];

    if ($providerConfirmed) {
        $body['provider_confirmed'] = true;
        $body['external_reference'] = 'IFTHENPAY-TICKET-TEST';
    }

    return $body;
}

function expiredAdvanceClosureFixture($test): array
{
    config()->set(
        'billing.providers.ifthenpay.sandbox',
        false
    );

    $s = advancePaymentFixture($test);

    $q = advancePaymentQuote($s);

    $p = advancePaymentIssue($s, $q);

    $p->update([
        'expires_at' => now()->subSecond(),
    ]);

    $charge = $p->charge()->firstOrFail();

    advanceMissingEvidence($charge);

    return [$s, $q, $p, $charge];
}

test('unstarted advance can be closed without external request and receives a new quote identity', function () {

    [$s, $q, $p, $charge] =
        expiredAdvanceClosureFixture($this);

    // Synthetic SQLite fixture representing a charge
    // committed before its external issuance claim.

    $p->delete();

    $meta = $charge->metadata;

    $meta['advance_issuance']['state'] =
        'prepared';

    $meta['advance_issuance']['token_hash'] =
        hash('sha256', 'TEST-PREPARED-TOKEN');

    unset(
        $meta['advance_issuance']['started_at'],
        $meta['advance_issuance']['issued_at']
    );

    $charge->update([
        'metadata' => $meta,
    ]);

    $admin = advanceRecoveryAdmin($this);

    $originalKey = $charge->idempotency_key;

    $before = $s->getAttributes();

    $this->postJson(
        advanceClosureUrl($charge),
        advanceClosureBody($charge)
    )->assertOk()
        ->assertJsonPath('data.closed', true);

    $charge->refresh();

    expect($charge->status)
        ->toBe('canceled');

    expect($charge->idempotency_key)
        ->toBe($originalKey);

    expect(data_get(
        $charge->metadata,
        'advance_closure.closed_by_user_id'
    ))->toBe($admin->id);

    expect(data_get(
        $charge->metadata,
        'advance_issuance.token_hash'
    ))->toBeNull();

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(0);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    Http::assertSentCount(1);

    $newQuote = advancePaymentQuote($s);

    expect($newQuote['quote_key'])
        ->not->toBe($q['quote_key']);

    expect($newQuote['total'])
        ->toBe($q['total']);

    expect(
        fn () => advancePaymentIssue($s, $q)
    )->toThrow(ValidationException::class);

    expect(
        fn () => app(BillingService::class)
            ->createAdvancePayment(
                $charge,
                'TEST-PREPARED-TOKEN'
            )
    )->toThrow(ValidationException::class);

    $replacement = advancePaymentIssue(
        $s,
        $newQuote
    );

    expect($replacement->billing_charge_id)
        ->not->toBe($charge->id);

    expect(
        advancePaymentIssue($s, $newQuote)->id
    )->toBe($replacement->id);

    expect(BillingCharge::count())
        ->toBe(2);

    expect(BillingPayment::count())
        ->toBe(1);

    Http::assertSentCount(2);
});

test('expired issued advance closes with documented provider confirmation and preserves late callback review', function () {

    [$s, $q, $p, $charge] =
        expiredAdvanceClosureFixture($this);

    $admin = advanceRecoveryAdmin($this);

    $before = $s->getAttributes();

    $oldKey = $charge->idempotency_key;

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::response([
                'status' => 200,
                'payments' => [],
            ]),
    ]);

    $this->postJson(
        advanceClosureUrl($charge),
        advanceClosureBody($charge, true)
    )->assertOk()
        ->assertJsonPath('data.closed', true);

    expect($charge->refresh()->status)
        ->toBe('expired');

    expect($p->refresh()->status)
        ->toBe('expired');

    expect($charge->paid_at)
        ->toBeNull();

    expect($p->paid_at)
        ->toBeNull();

    expect($charge->idempotency_key)
        ->toBe($oldKey);

    expect(data_get(
        $charge->metadata,
        'advance_closure.closed_by_user_id'
    ))->toBe($admin->id);

    expect(data_get(
        $p->metadata,
        'advance_closure.external_reference'
    ))->toBe('IFTHENPAY-TICKET-TEST');

    expect($p->reference)
        ->toBe('123456789');

    expect(
        advancePaymentQuote($s)['quote_key']
    )->not->toBe($q['quote_key']);

    $this->postJson(
        advanceClosureUrl($charge),
        advanceClosureBody($charge, true)
    )->assertNotFound();

    config()->set(
        'billing.providers.ifthenpay.callback_key',
        'CLOSED-ADVANCE-CALLBACK-TEST'
    );

    $callback = '/api/payments/ifthenpay/callback?'
        .http_build_query([
            'key' => 'CLOSED-ADVANCE-CALLBACK-TEST',
            'orderId' => $p->provider_reference,
            'requestId' => $p->external_id,
            'entity' => $p->entity,
            'reference' => $p->reference,
            'amount' => $p->amount,
            'payment_datetime' => now()->format('d-m-Y H:i:s'),
        ]);

    $this->get($callback)
        ->assertOk()
        ->assertSeeText('OK');

    expect(data_get(
        $p->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('reported');

    expect($p->status)
        ->toBe('expired');

    expect($charge->refresh()->status)
        ->toBe('expired');

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(1);
});

test('advance closure blocks missing confirmation and unavailable or nonempty provider evidence', function () {

    [$s, $q, $p, $charge] =
        expiredAdvanceClosureFixture($this);

    advanceRecoveryAdmin($this);

    $evidence = advanceMissingEvidence($charge);

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::sequence()
                ->push([
                    'status' => 200,
                    'payments' => [$evidence],
                ])
                ->push([
                    'status' => 500,
                    'payments' => [],
                ])
                ->push([], 503),
    ]);

    $url = advanceClosureUrl($charge);

    $this->postJson(
        $url,
        advanceClosureBody($charge)
    )->assertUnprocessable();

    $body = advanceClosureBody($charge, true);

    $this->postJson(
        $url,
        $body + ['amount' => '0.01']
    )->assertUnprocessable();

    for ($i = 0; $i < 3; $i++) {

        $this->postJson(
            $url,
            $body
        )->assertUnprocessable();
    }

    expect($charge->refresh()->status)
        ->toBe('pending');

    expect($p->refresh()->status)
        ->toBe('pending');

    expect($s->refresh()->status)
        ->toBe('trialing');

    expect(data_get(
        $charge->metadata,
        'advance_closure'
    ))->toBeNull();
});

test('advance closure refuses tenant administrators and references still within validity', function () {

    [$s, $q, $p, $charge] =
        expiredAdvanceClosureFixture($this);

    $url = advanceClosureUrl($charge);

    $this->postJson(
        $url,
        advanceClosureBody($charge, true)
    )->assertForbidden();

    advanceRecoveryAdmin($this);

    $p->update([
        'expires_at' => now()->addDay(),
    ]);

    $this->postJson(
        $url,
        advanceClosureBody($charge, true)
    )->assertUnprocessable();

    expect($p->refresh()->status)
        ->toBe('pending');

    expect($charge->refresh()->status)
        ->toBe('pending');

    Http::assertSentCount(1);
});

test('advance closure refuses started uncertain issuance without local reference', function () {

    [$s, $q, $charge] =
        advanceUncertainFixture($this);

    advanceRecoveryAdmin($this);

    advanceMissingEvidence($charge);

    $this->postJson(
        advanceClosureUrl($charge),
        advanceClosureBody($charge, true)
    )->assertUnprocessable();

    expect($charge->refresh()->status)
        ->toBe('pending');

    expect(data_get(
        $charge->metadata,
        'advance_issuance.state'
    ))->toBe('started');

    expect(BillingPayment::count())
        ->toBe(0);

    expect(
        fn () => advancePaymentIssue($s, $q)
    )->toThrow(ValidationException::class);

    Http::assertSentCount(1);
});


function saasCreditGrantUrl(
    BillingPayment $payment
): string {
    return
        '/api/backoffice/faturacao/pagamentos-tardios/'
        .$payment->id
        .'/atribuir-credito';
}

function saasCreditGrantBody(): array
{
    return [
        'notes' =>
            'Crédito comercial por pagamento tardio confirmado pelo prestador.',
    ];
}

function saasCreditReviewFixture($test): array
{
    [$s, $q, $p, $charge] =
        expiredAdvanceClosureFixture($test);

    $admin = advanceRecoveryAdmin($test);

    $evidence = advanceMissingEvidence($charge);

    $evidence['requestId'] = $p->external_id;

    $evidence['reference'] = $p->reference;

    $evidence['amount'] = $p->amount;

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::sequence()
                ->push([
                    'status' => 200,
                    'payments' => [],
                ])
                ->push([
                    'status' => 200,
                    'payments' => [$evidence],
                ]),
    ]);

    $test->postJson(
        advanceClosureUrl($charge),
        advanceClosureBody($charge, true)
    )->assertOk();

    config()->set(
        'billing.providers.ifthenpay.callback_key',
        'CREDIT-CALLBACK-TEST'
    );

    $callback =
        '/api/payments/ifthenpay/callback?' .
        http_build_query([
            'key' =>
                'CREDIT-CALLBACK-TEST',

            'orderId' =>
                $p->provider_reference,

            'requestId' =>
                $p->external_id,

            'entity' =>
                $p->entity,

            'reference' =>
                $p->reference,

            'amount' =>
                $p->amount,

            'payment_datetime' =>
                now()->format('d-m-Y H:i:s'),
        ]);

    $test->get($callback)
        ->assertOk()
        ->assertSeeText('OK');

    $base =
        '/api/backoffice/faturacao/pagamentos-tardios/'
        .$p->id;

    $test->postJson(
        $base.'/verificar',
        []
    )->assertOk()
        ->assertJsonPath('data.verified', 1);

    $test->postJson(
        $base.'/acao',
        [
            'action' => 'start_review',

            'notes' =>
                'Análise do pagamento tardio para eventual atribuição de crédito.',
        ]
    )->assertOk()
        ->assertJsonPath(
            'data.review.state',
            'under_review'
        );

    $p->refresh();
    $charge->refresh();

    // Preparation used several administrative endpoints.
    // Advance the test clock beyond the shared rate-limit
    // window without weakening production middleware.

    $test->travel(61)->seconds();

    // Laravel accumulates HTTP fake callbacks.
    // Replace the factory to discard consumed sequences.

    Http::swap(
        new \Illuminate\Http\Client\Factory()
    );

    Http::preventStrayRequests();

    return [
        $s,
        $p,
        $charge,
        $admin,
        $evidence,
    ];
}

test('commercial credit grant records exact amount once and prevents later external resolution', function () {

    [$s, $p, $charge, $admin, $evidence] =
        saasCreditReviewFixture($this);

    config()->set(
        'billing.credits.enabled',
        true
    );

    $before = $s->refresh()->getAttributes();

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::response([
                'status' => 200,
                'payments' => [$evidence],
            ]),
    ]);

    $url = saasCreditGrantUrl($p);

    $response = $this->postJson(
        $url,
        saasCreditGrantBody()
    )->assertCreated()
        ->assertJsonPath(
            'data.amount_cents',
            4998
        )
        ->assertJsonPath(
            'data.currency',
            'EUR'
        );

    $grantId = $response->json('data.id');

    $this->assertDatabaseHas(
        'saas_credit_grants',
        [
            'id' =>
                $grantId,

            'tenant_id' =>
                $s->tenant_id,

            'billing_payment_id' =>
                $p->id,

            'billing_charge_id' =>
                $charge->id,

            'amount_cents' =>
                4998,

            'currency' =>
                'EUR',

            'granted_by_user_id' =>
                $admin->id,
        ]
    );

    expect(data_get(
        $p->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('resolution_recorded');

    expect(data_get(
        $p->metadata,
        'late_payment_review.resolution.type'
    ))->toBe('internal_credit_granted');

    expect(data_get(
        $p->metadata,
        'late_payment_review.resolution.credit_grant_id'
    ))->toBe($grantId);

    expect(data_get(
        $p->metadata,
        'late_payment_review.resolution.externally_declared'
    ))->toBeFalse();

    $this->postJson(
        $url,
        saasCreditGrantBody()
    )->assertUnprocessable();

    $this->postJson(
        '/api/backoffice/faturacao/pagamentos-tardios/'
        .$p->id
        .'/acao',
        [
            'action' => 'record_resolution',

            'notes' =>
                'Tentativa indevida de uma segunda regularização financeira.',

            'resolution_type' =>
                'external_refund_declared',

            'external_reference' =>
                'SECOND-RESOLUTION-TEST',
        ]
    )->assertUnprocessable();

    $this->assertDatabaseCount(
        'saas_credit_grants',
        1
    );

    expect($p->refresh()->status)
        ->toBe('expired');

    expect($p->paid_at)
        ->toBeNull();

    expect($charge->refresh()->status)
        ->toBe('expired');

    expect($charge->paid_at)
        ->toBeNull();

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);
});

test('commercial credit grant is disabled by default and rejects unauthorized or manipulated requests', function () {

    [$s, $p, $charge, $admin, $evidence] =
        saasCreditReviewFixture($this);

    $url = saasCreditGrantUrl($p);

    $this->postJson(
        $url,
        saasCreditGrantBody()
    )->assertStatus(503);

    config()->set(
        'billing.credits.enabled',
        true
    );

    $ordinary = \App\Models\User::factory()
        ->create(['ativo' => true]);

    $this->actingAs($ordinary)
        ->postJson(
            $url,
            saasCreditGrantBody()
        )->assertForbidden();

    $this->actingAs($admin)
        ->postJson(
            $url,
            saasCreditGrantBody() + [
                'amount' => '9999.99',
            ]
        )->assertUnprocessable();

    $this->postJson(
        $url,
        saasCreditGrantBody() + [
            'tenant_id' => $s->tenant_id,
        ]
    )->assertUnprocessable();

    $this->postJson(
        $url,
        ['notes' => 'Curto']
    )->assertUnprocessable();

    $this->assertDatabaseCount(
        'saas_credit_grants',
        0
    );

    expect(data_get(
        $p->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('under_review');
});

test('commercial credit grant rejects absent ambiguous and divergent external payments', function () {

    [$s, $p, $charge, $admin, $evidence] =
        saasCreditReviewFixture($this);

    config()->set(
        'billing.credits.enabled',
        true
    );

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::sequence()
                ->push([
                    'status' => 200,
                    'payments' => [],
                ])
                ->push([
                    'status' => 200,
                    'payments' => [
                        $evidence,
                        $evidence,
                    ],
                ])
                ->push([
                    'status' => 200,
                    'payments' => [
                        array_replace(
                            $evidence,
                            ['amount' => '0.01']
                        ),
                    ],
                ])
                ->push([
                    'status' => 200,
                    'payments' => [
                        array_replace(
                            $evidence,
                            ['subEntity' => 'OTHER-ACCOUNT']
                        ),
                    ],
                ])
                ->push([
                    'status' => 200,
                    'payments' => [
                        array_replace(
                            $evidence,
                            ['status' => 'pending']
                        ),
                    ],
                ]),
    ]);

    $expectedErrors = [
        'Não existe confirmação externa inequívoca.',
        'Não existe confirmação externa inequívoca.',
        'Identidade ou montante externo incompatível.',
        'Identidade ou montante externo incompatível.',
        'Identidade ou montante externo incompatível.',
    ];

    foreach ($expectedErrors as $expectedError) {

        $this->postJson(
            saasCreditGrantUrl($p),
            saasCreditGrantBody()
        )->assertUnprocessable()
            ->assertJsonPath(
                'errors.payment.0',
                $expectedError
            );
    }

    Http::assertSentCount(5);

    // The sixth request reaches validation.
    // The seventh request must be rate-limited.
    // Neither request may contact the provider.

    $invalidBody = saasCreditGrantBody() + [
        'amount' => '0.01',
    ];

    $this->postJson(
        saasCreditGrantUrl($p),
        $invalidBody
    )->assertUnprocessable();

    $this->postJson(
        saasCreditGrantUrl($p),
        $invalidBody
    )->assertStatus(429);

    Http::assertSentCount(5);

    $this->assertDatabaseCount(
        'saas_credit_grants',
        0
    );

    expect(data_get(
        $p->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('under_review');

    expect($charge->refresh()->status)
        ->toBe('expired');

    expect($s->refresh()->status)
        ->toBe('trialing');
});

test('commercial credit grant refuses duplicate provider identity and simulated payments', function () {

    [$s, $p, $charge, $admin, $evidence] =
        saasCreditReviewFixture($this);

    config()->set(
        'billing.credits.enabled',
        true
    );

    $metadata = $p->metadata;

    $simulated = $metadata;

    $simulated['sandbox'] = true;

    $p->update([
        'metadata' => $simulated,
    ]);

    $this->postJson(
        saasCreditGrantUrl($p),
        saasCreditGrantBody()
    )->assertUnprocessable();

    $p->update([
        'metadata' => $metadata,
    ]);

    $otherCharge = $charge->replicate();

    $otherCharge->number =
        'SAAS-DUPLICATE-CREDIT-TEST';

    $otherCharge->idempotency_key =
        (string) \Illuminate\Support\Str::uuid();

    $otherCharge->save();

    $otherPayment = $p->replicate();

    $otherPayment->billing_charge_id =
        $otherCharge->id;

    $otherPayment->provider_reference =
        $otherCharge->number;

    // Intentionally retain the original external_id.

    $otherPayment->save();

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::response([
                'status' => 200,
                'payments' => [$evidence],
            ]),
    ]);

    $this->postJson(
        saasCreditGrantUrl($p),
        saasCreditGrantBody()
    )->assertUnprocessable();

    $this->assertDatabaseCount(
        'saas_credit_grants',
        0
    );

    expect(data_get(
        $p->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('under_review');

    expect($charge->refresh()->status)
        ->toBe('expired');

    expect($p->status)
        ->toBe('expired');
});


function saasWalletHeaders(): array
{
    return [
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ];
}

function saasWalletTenantUrl(
    string $tenantId,
    array $parameters = []
): string {
    return '/api/saas/renovacao/historico/creditos?'
        .http_build_query(
            ['expected_tenant' => $tenantId] + $parameters
        );
}

function saasWalletAdminUrl(
    string $tenantId
): string {
    return '/api/backoffice/faturacao/pagamentos-tardios/creditos/'
        .$tenantId;
}

test('commercial wallet is disabled by default and requires authentication', function () {

    $unknown = (string) \Illuminate\Support\Str::uuid();

    $this->getJson(
        saasWalletTenantUrl($unknown)
    )->assertUnauthorized();

    $this->getJson(
        saasWalletAdminUrl($unknown)
    )->assertUnauthorized();

    $s = advancePaymentFixture($this);

    $this->withHeaders(
        saasWalletHeaders()
    );

    $this->getJson(
        saasWalletTenantUrl($s->tenant_id)
    )->assertOk()
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.tenant_id', $s->tenant_id)
        ->assertJsonPath('data.total_granted_cents', null)
        ->assertJsonPath('data.items', []);

    $this->getJson(
        saasWalletAdminUrl($s->tenant_id)
    )->assertForbidden();

    $this->assertDatabaseCount(
        'saas_credit_grants',
        0
    );

    Http::assertNothingSent();
});

test('commercial wallet displays granted credit once and isolates company data', function () {

    [$s, $p, $charge, $admin, $evidence] =
        saasCreditReviewFixture($this);

    config()->set(
        'billing.credits.enabled',
        true
    );

    $detail =
        '/api/backoffice/faturacao/pagamentos-tardios/'
        .$p->id;

    $this->getJson(
        $detail
    )->assertOk()
        ->assertJsonPath(
            'data.credit_grant_eligible',
            true
        );

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::response([
                'status' => 200,
                'payments' => [$evidence],
            ]),
    ]);

    $grant = $this->postJson(
        saasCreditGrantUrl($p),
        saasCreditGrantBody()
    )->assertCreated();

    $grantId = $grant->json('data.id');

    $this->getJson(
        $detail
    )->assertOk()
        ->assertJsonPath(
            'data.credit_grant_eligible',
            false
        );

    $this->getJson(
        saasWalletAdminUrl($s->tenant_id)
    )->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.total_granted_cents', '4998')
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.items.0.id', $grantId)
        ->assertJsonPath('data.items.0.kind', 'grant')
        ->assertJsonPath('data.items.0.amount_cents', '4998')
        ->assertJsonPath(
            'data.items.0.charge_number',
            $charge->number
        )
        ->assertJsonMissingPath('data.items.0.evidence')
        ->assertJsonMissingPath('data.items.0.notes')
        ->assertJsonMissingPath('data.items.0.provider_request_key');

    $otherId = (string) \Illuminate\Support\Str::uuid();

    \Illuminate\Support\Facades\DB::table('tenants')->insert([
        'id' => $otherId,
        'nome' => 'Empresa sem créditos',
        'slug' => 'wallet-isolation-test',
        'ativo' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->getJson(
        saasWalletAdminUrl($otherId)
    )->assertOk()
        ->assertJsonPath('data.tenant_id', $otherId)
        ->assertJsonPath('data.total_granted_cents', '0')
        ->assertJsonPath('data.items', []);

    $manager = \App\Models\User::query()
        ->where(
            'email',
            'advance-payment@frotapro.test'
        )
        ->firstOrFail();

    // Start a fresh browser session when switching
    // from the SaaS administrator to the tenant manager.

    session()->invalidate();

    session()->regenerateToken();

    $this->app['auth']->forgetGuards();

    $this->actingAs($manager, 'web');

    $webGuard = auth('web');

    $this->withHeaders(
        saasWalletHeaders()
    )->withSession([
        'tenant_id' => $s->tenant_id,

        $webGuard->getName() =>
            $manager->getAuthIdentifier(),
    ]);

    $this->assertAuthenticatedAs(
        $manager,
        'web'
    );

    expect($manager->isSuperAdmin())
        ->toBeFalse();

    $this->getJson(
        saasWalletTenantUrl($s->tenant_id)
    )->assertOk()
        ->assertJsonPath('data.total_granted_cents', '4998')
        ->assertJsonPath('data.items.0.id', $grantId)
        ->assertJsonMissingPath('data.items.0.evidence')
        ->assertJsonMissingPath('data.items.0.notes')
        ->assertJsonMissingPath('data.items.0.granted_by_user_id')
        ->assertSessionHas(
            'tenant_id',
            $s->tenant_id
        );

    // Verify that the first stateful request retained
    // the manager identity in both authentication guards.

    $this->assertAuthenticatedAs(
        $manager,
        'web'
    );

    $this->assertAuthenticatedAs(
        $manager,
        'sanctum'
    );



    $this->getJson(
        saasWalletTenantUrl(
            $s->tenant_id,
            ['page' => 2]
        )
    )->assertOk()
        ->assertJsonPath('data.total_granted_cents', '4998')
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.items', []);

    $this->assertAuthenticatedAs(
        $manager,
        'web'
    );

    $this->assertAuthenticatedAs(
        $manager,
        'sanctum'
    );

    // A valid authenticated session must still reject
    // an expected tenant different from its own context.

    $this->getJson(
        saasWalletTenantUrl($otherId)
    )->assertStatus(409);

    $this->getJson(
        saasWalletAdminUrl($otherId)
    )->assertForbidden();

    $this->withSession([
        'tenant_id' => $otherId,
    ])->getJson(
        saasWalletTenantUrl($otherId)
    )->assertForbidden();

    $this->assertDatabaseCount(
        'saas_credit_grants',
        1
    );

    expect($charge->refresh()->status)
        ->toBe('expired');

    expect($p->refresh()->status)
        ->toBe('expired');

    expect($s->refresh()->status)
        ->toBe('trialing');

    Http::assertSentCount(1);
});

test('commercial wallet rejects tenant overrides and users without administrator role', function () {

    $s = advancePaymentFixture($this);

    config()->set(
        'billing.credits.enabled',
        true
    );

    $this->withHeaders(
        saasWalletHeaders()
    );

    $this->getJson(
        saasWalletTenantUrl(
            $s->tenant_id,
            ['tenant_id' => $s->tenant_id]
        )
    )->assertUnprocessable();

    $this->getJson(
        saasWalletTenantUrl(
            $s->tenant_id,
            ['page' => 0]
        )
    )->assertUnprocessable();

    \App\Models\UserRole::query()
        ->where('user_id', auth()->id())
        ->delete();

    $this->getJson(
        saasWalletTenantUrl($s->tenant_id)
    )->assertForbidden();

    Http::assertNothingSent();
});

test('commercial wallet remains readable after trial expiry without unlocking other routes', function () {

    $s = advancePaymentFixture($this);

    config()->set(
        'billing.credits.enabled',
        true
    );

    $this->travel(2)->days();

    $this->withHeaders(
        saasWalletHeaders()
    );

    $this->getJson(
        saasWalletTenantUrl($s->tenant_id)
    )->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.total_granted_cents', '0')
        ->assertJsonPath('data.items', []);

    $this->getJson(
        '/api/saas/renovacao/historico'
    )->assertStatus(402);

    expect($s->refresh()->status)
        ->toBe('trialing');

    expect(BillingCharge::count())
        ->toBe(0);

    expect(BillingPayment::count())
        ->toBe(0);

    Http::assertNothingSent();
});


function saasCreditAllocationFixture($test): array
{
    [$s, $p, $charge, $admin, $evidence] =
        saasCreditReviewFixture($test);

    config()->set(
        'billing.credits.enabled',
        true
    );

    Http::fake([
        'https://frotapro-missing.invalid/read' =>
            Http::response([
                'status' => 200,
                'payments' => [$evidence],
            ]),
    ]);

    $test->postJson(
        saasCreditGrantUrl($p),
        saasCreditGrantBody()
    )->assertCreated();

    config()->set(
        'billing.credits.spending_enabled',
        true
    );

    return [
        $s,
        $charge,
        app(
            \App\Services\Billing\SaasCreditAllocationService::class
        ),
    ];
}

function saasAllocationCharge(
    BillingCharge $original,
    int $cents
): BillingCharge {
    // Synthetic target charge only.

    $charge = $original->replicate();

    $charge->number =
        'SAAS-'.strtoupper(
            substr(
                str_replace(
                    '-',
                    '',
                    (string) \Illuminate\Support\Str::uuid()
                ),
                0,
                20
            )
        );

    $charge->idempotency_key =
        (string) \Illuminate\Support\Str::uuid();

    $charge->status =
        BillingCharge::STATUS_PENDING;

    $charge->paid_at = null;

    $charge->metadata = [
        'renewal' => true,

        'credit_settlement' => [
            'version' => 1,
            'amount_cents' => $cents,
        ],
    ];

    $charge->save();

    return $charge;
}

test('credit allocation reserves exact cents once without granting access', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $charge = saasAllocationCharge(
        $original,
        3000
    );

    $before = $s->refresh()->getAttributes();

    $db = \Illuminate\Support\Facades\DB::class;

    expect(
        $db::transaction(
            fn () => $wallet->reserve($charge)
        )
    )->toBe(3000);

    expect(
        $db::transaction(
            fn () => $wallet->reserve($charge)
        )
    )->toBe(3000);

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 3000,
        'consumed_cents' => 0,
        'available_cents' => 1998,
    ]);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        1
    );

    expect($charge->refresh()->status)
        ->toBe('pending');

    expect($charge->payments()->count())
        ->toBe(0);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    Http::assertSentCount(1);
});

test('credit allocation prevents spending the same balance on competing charges', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $db = \Illuminate\Support\Facades\DB::class;

    $first = saasAllocationCharge(
        $original,
        3000
    );

    $second = saasAllocationCharge(
        $original,
        1998
    );

    $third = saasAllocationCharge(
        $original,
        1
    );

    $db::transaction(
        fn () => $wallet->reserve($first)
    );

    $db::transaction(
        fn () => $wallet->reserve($second)
    );

    expect(
        fn () => $db::transaction(
            fn () => $wallet->reserve($third)
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class,
        'Crédito comercial insuficiente.'
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(0);

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        2
    );

    Http::assertSentCount(1);
});

test('credit allocation releases only a closed unissued charge and retains its history', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $db = \Illuminate\Support\Facades\DB::class;

    $charge = saasAllocationCharge(
        $original,
        4998
    );

    $db::transaction(
        fn () => $wallet->reserve($charge)
    );

    expect(
        fn () => $db::transaction(
            fn () => $wallet->releaseUnissued($charge)
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    $metadata = $charge->metadata;

    $charge->update([
        'status' =>
            BillingCharge::STATUS_CANCELED,

        'metadata' =>
            $metadata + [
                'advance_issuance' => [
                    'state' => 'started',
                ],
            ],
    ]);

    expect(
        fn () => $db::transaction(
            fn () => $wallet->releaseUnissued($charge)
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    // Restore the synthetic fixture.

    $charge->update([
        'metadata' => $metadata,
    ]);

    config()->set(
        'billing.credits.spending_enabled',
        false
    );

    expect(
        $db::transaction(
            fn () => $wallet->releaseUnissued($charge)
        )
    )->toBe(4998);

    expect(
        $db::transaction(
            fn () => $wallet->releaseUnissued($charge)
        )
    )->toBe(4998);

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    $this->assertDatabaseHas(
        'saas_credit_allocations',
        [
            'billing_charge_id' => $charge->id,
            'amount_cents' => 4998,
            'state' => 'released',
        ]
    );

    expect(
        $db::table('saas_credit_allocations')
            ->where('billing_charge_id', $charge->id)
            ->value('released_at')
    )->not->toBeNull();

    config()->set(
        'billing.credits.spending_enabled',
        true
    );

    // Synthetic replay of a previously closed charge.

    $charge->update([
        'status' => BillingCharge::STATUS_PENDING,
    ]);

    expect(
        fn () => $db::transaction(
            fn () => $wallet->reserve($charge)
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        1
    );
});

test('credit allocation refuses tenant mismatch excessive amount and disabled spending', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $db = \Illuminate\Support\Facades\DB::class;

    $charge = saasAllocationCharge(
        $original,
        1000
    );

    $other =
        (string) \Illuminate\Support\Str::uuid();

    $db::table('tenants')->insert([
        'id' => $other,
        'nome' => 'Empresa isolada',
        'slug' => 'credit-allocation-isolation',
        'ativo' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $charge->update([
        'tenant_id' => $other,
    ]);

    expect(
        fn () => $db::transaction(
            fn () => $wallet->reserve($charge)
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    expect(
        $wallet->balance($other)['available_cents']
    )->toBe(0);

    $charge->update([
        'tenant_id' => $s->tenant_id,
    ]);

    $excess = saasAllocationCharge(
        $original,
        4999
    );

    expect(
        fn () => $db::transaction(
            fn () => $wallet->reserve($excess)
        )
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    config()->set(
        'billing.credits.spending_enabled',
        false
    );

    expect(
        fn () => $db::transaction(
            fn () => $wallet->reserve($charge)
        )
    )->toThrow(
        \Symfony\Component\HttpKernel\Exception\HttpException::class
    );

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);
});

test('credit allocation rolls back with the enclosing financial transaction', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $db = \Illuminate\Support\Facades\DB::class;

    $charge = saasAllocationCharge(
        $original,
        4998
    );

    expect(
        fn () => $db::transaction(
            function () use (
                $wallet,
                $charge
            ): void {

                $wallet->reserve($charge);

                throw new \RuntimeException(
                    'ROLLBACK-CREDIT-TEST'
                );
            }
        )
    )->toThrow(
        \RuntimeException::class,
        'ROLLBACK-CREDIT-TEST'
    );

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    expect($charge->refresh()->status)
        ->toBe('pending');

    expect($s->refresh()->status)
        ->toBe('trialing');

    Http::assertSentCount(1);
});


test('full credit renewal consumes balance and restores access exactly once', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $this->travel(2)->days();

    $requestId =
        (string) \Illuminate\Support\Str::uuid();

    $service = app(SaasRenewalService::class);

    $payment = $service->issueCreditRenewal(
        $s->tenant_id,
        $requestId
    );

    $charge = $payment->charge;

    expect($payment->provider)
        ->toBe('internal_credit');

    expect($payment->method)
        ->toBe('credit');

    expect($payment->status)
        ->toBe('paid');

    expect($payment->amount)
        ->toBe('49.98');

    expect($payment->currency)
        ->toBe('EUR');

    expect($payment->entity)
        ->toBeNull();

    expect($payment->reference)
        ->toBeNull();

    expect($payment->external_id)
        ->toBeNull();

    expect($payment->expires_at)
        ->toBeNull();

    expect($charge->status)
        ->toBe('paid');

    expect($charge->subtotal)
        ->toBe('49.98');

    expect($charge->discount)
        ->toBe('0.00');

    expect($charge->total)
        ->toBe('49.98');

    expect(data_get(
        $charge->metadata,
        'settlement_kind'
    ))->toBe('full_credit');

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 0,
        'consumed_cents' => 4998,
        'available_cents' => 0,
    ]);

    $this->assertDatabaseHas(
        'saas_credit_allocations',
        [
            'tenant_id' => $s->tenant_id,
            'billing_charge_id' => $charge->id,
            'amount_cents' => 4998,
            'state' => 'consumed',
        ]
    );

    $db = \Illuminate\Support\Facades\DB::class;

    expect(
        $db::table('saas_credit_allocations')
            ->where('billing_charge_id', $charge->id)
            ->value('consumed_at')
    )->not->toBeNull();

    expect($s->refresh()->status)
        ->toBe('active');

    expect(
        $s->current_period_starts_at
            ->equalTo($payment->paid_at)
    )->toBeTrue();

    expect(
        $s->current_period_ends_at
            ->equalTo(
                $payment->paid_at->copy()->addYear()
            )
    )->toBeTrue();

    expect($s->trial_ends_at)
        ->toBeNull();

    $after = $s->getAttributes();

    $replayed = $service->issueCreditRenewal(
        $s->tenant_id,
        $requestId
    );

    expect($replayed->id)
        ->toBe($payment->id);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($after);

    expect(
        fn () => $service->issueCreditRenewal(
            $s->tenant_id,
            (string) \Illuminate\Support\Str::uuid()
        )
    )->toThrow(ValidationException::class);

    expect(
        fn () => app(BillingService::class)
            ->confirmPaid($payment)
    )->toThrow(ValidationException::class);

    expect(
        fn () => app(BillingService::class)
            ->createPayment(
                $charge,
                'ifthenpay',
                BillingPayment::METHOD_MULTIBANCO
            )
    )->toThrow(ValidationException::class);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        1
    );

    expect(BillingCharge::count())
        ->toBe(2);

    expect(BillingPayment::count())
        ->toBe(2);

    expect($original->refresh()->status)
        ->toBe('expired');

    // The sole HTTP call belongs to the
    // original credit grant fixture.

    Http::assertSentCount(1);
});

test('full credit renewal rejects insufficient balance and rolls back new charge', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $this->travel(2)->days();

    // Synthetic commercial terms for this isolated test.

    $s->update([
        'price_amount' => '59.98',
    ]);

    $before = $s->refresh()->getAttributes();

    expect(
        fn () => app(SaasRenewalService::class)
            ->issueCreditRenewal(
                $s->tenant_id,
                (string) \Illuminate\Support\Str::uuid()
            )
    )->toThrow(
        ValidationException::class,
        'Crédito comercial insuficiente.'
    );

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 0,
        'consumed_cents' => 0,
        'available_cents' => 4998,
    ]);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(1);

    Http::assertSentCount(1);
});

test('full credit renewal cannot replace competing charges or bypass the external issuance guard', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $this->travel(2)->days();

    $pending = saasAllocationCharge(
        $original,
        3000
    );

    expect(
        fn () => app(SaasRenewalService::class)
            ->issueCreditRenewal(
                $s->tenant_id,
                (string) \Illuminate\Support\Str::uuid()
            )
    )->toThrow(
        ValidationException::class,
        'Existe outra cobrança pendente.'
    );

    expect(
        fn () => app(BillingService::class)
            ->createPayment(
                $pending,
                'ifthenpay',
                BillingPayment::METHOD_MULTIBANCO
            )
    )->toThrow(
        ValidationException::class,
        'A cobrança exige o fluxo próprio de liquidação por créditos.'
    );

    expect($pending->refresh()->status)
        ->toBe('pending');

    expect($pending->payments()->count())
        ->toBe(0);

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    Http::assertSentCount(1);
});

test('full credit renewal respects disabled spending trial suspension and scheduled cancellation', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $service = app(SaasRenewalService::class);

    $id = (string) \Illuminate\Support\Str::uuid();

    // A valid trial cannot be renewed through this flow.

    expect(
        fn () => $service->issueCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(ValidationException::class);

    $this->travel(2)->days();

    config()->set(
        'billing.credits.spending_enabled',
        false
    );

    expect(
        fn () => $service->issueCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(
        \Symfony\Component\HttpKernel\Exception\HttpException::class
    );

    config()->set(
        'billing.credits.spending_enabled',
        true
    );

    // Synthetic subscription state changes.

    $s->update([
        'status' => SaasSubscription::STATUS_SUSPENDED,
    ]);

    expect(
        fn () => $service->issueCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(ValidationException::class);

    $s->update([
        'status' => SaasSubscription::STATUS_CANCELED,
    ]);

    expect(
        fn () => $service->issueCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(ValidationException::class);

    $s->update([
        'status' => SaasSubscription::STATUS_TRIALING,
        'cancels_at' => now()->addDay(),
    ]);

    expect(
        fn () => $service->issueCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(ValidationException::class);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(1);

    Http::assertSentCount(1);
});

test('full credit renewal rolls back consumed credits when subscription activation fails', function () {

    [$s, $original, $wallet] =
        saasCreditAllocationFixture($this);

    $this->travel(2)->days();

    $before = $s->refresh()->getAttributes();

    $db = \Illuminate\Support\Facades\DB::class;

    // Fail after consumption but before activation
    // commits. Verify all financial writes roll back.

    SaasSubscription::updating(
        function (SaasSubscription $model) use ($db): void {

            if (
                $model->status ===
                    SaasSubscription::STATUS_ACTIVE
            ) {
                $consumed = $db::table(
                    'saas_credit_allocations'
                )
                    ->where('tenant_id', $model->tenant_id)
                    ->where('state', 'consumed')
                    ->sum('amount_cents');

                if ((int) $consumed !== 4998) {
                    throw new \LogicException(
                        'Credit rollback test did not reach consumption.'
                    );
                }

                throw new \RuntimeException(
                    'CREDIT-ACTIVATION-ROLLBACK-TEST'
                );
            }
        }
    );

    expect(
        fn () => app(SaasRenewalService::class)
            ->issueCreditRenewal(
                $s->tenant_id,
                (string) \Illuminate\Support\Str::uuid()
            )
    )->toThrow(
        \RuntimeException::class,
        'CREDIT-ACTIVATION-ROLLBACK-TEST'
    );

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 0,
        'consumed_cents' => 0,
        'available_cents' => 4998,
    ]);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(1);

    Http::assertSentCount(1);
});


function saasCreditApiQuoteUrl(): string
{
    return '/api/saas/renovacao/credito/cotacao';
}

function saasCreditApiConfirmUrl(): string
{
    return '/api/saas/renovacao/credito/confirmar';
}

function saasCreditApiManager(
    $test,
    SaasSubscription $s
): \App\Models\User {
    $manager = \App\Models\User::query()
        ->where(
            'email',
            'advance-payment@frotapro.test'
        )
        ->firstOrFail();

    session()->invalidate();

    session()->regenerateToken();

    app('auth')->forgetGuards();

    $test->actingAs($manager, 'web');

    $webGuard = auth('web');

    $test->withHeaders(
        saasWalletHeaders()
    )->withSession([
        'tenant_id' => $s->tenant_id,

        $webGuard->getName() =>
            $manager->getAuthIdentifier(),
    ]);

    $test->assertAuthenticatedAs(
        $manager,
        'web'
    );

    expect($manager->isSuperAdmin())
        ->toBeFalse();

    return $manager;
}

function saasCreditApiFixture($test): array
{
    [$s, $original, $wallet] =
        saasCreditAllocationFixture($test);

    $test->travel(2)->days();

    $manager = saasCreditApiManager(
        $test,
        $s
    );

    return [
        $s,
        $original,
        $wallet,
        $manager,
    ];
}

function saasCreditApiQuote(
    $test,
    SaasSubscription $s
): array {
    return $test->postJson(
        saasCreditApiQuoteUrl(),
        [
            'expected_tenant' =>
                $s->tenant_id,
        ]
    )->assertOk()->json('data');
}

function saasCreditApiBody(
    array $quote
): array {
    return [
        'expected_tenant' =>
            $quote['tenant_id'],

        'request_id' =>
            $quote['request_id'],

        'expires_at' =>
            $quote['expires_at'],

        'quote_key' =>
            $quote['quote_key'],

        'confirmed' =>
            true,
    ];
}

test('credit renewal API requires authentication and remains disabled by default', function () {

    $unknown =
        (string) \Illuminate\Support\Str::uuid();

    $this->postJson(
        saasCreditApiQuoteUrl(),
        [
            'expected_tenant' => $unknown,
        ]
    )->assertUnauthorized();

    $this->postJson(
        saasCreditApiConfirmUrl(),
        []
    )->assertUnauthorized();

    $s = advancePaymentFixture($this);

    $this->travel(2)->days();

    $this->withHeaders(
        saasWalletHeaders()
    );

    expect(
        config('billing.credits.enabled', false)
    )->toBeFalse();

    expect(
        config('billing.credits.spending_enabled', false)
    )->toBeFalse();

    $this->postJson(
        saasCreditApiQuoteUrl(),
        [
            'expected_tenant' => $s->tenant_id,
        ]
    )->assertStatus(503);

    $this->postJson(
        saasCreditApiConfirmUrl(),
        [
            'expected_tenant' => $s->tenant_id,
        ]
    )->assertStatus(503);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(BillingCharge::count())
        ->toBe(0);

    expect(BillingPayment::count())
        ->toBe(0);

    Http::assertNothingSent();
});

test('credit renewal API quotes without writes and settles once with authorized replay', function () {

    [$s, $original, $wallet, $manager] =
        saasCreditApiFixture($this);

    $before = $s->refresh()->getAttributes();

    $quote = saasCreditApiQuote(
        $this,
        $s
    );

    expect($quote['tenant_id'])
        ->toBe($s->tenant_id);

    expect($quote['total_cents'])
        ->toBe(4998);

    expect($quote['credit_cents'])
        ->toBe(4998);

    expect($quote['available_cents'])
        ->toBe('4998');

    expect($quote['remaining_cents'])
        ->toBe(0);

    expect($quote['balance_after_cents'])
        ->toBe('0');

    expect($quote['expires_at'])
        ->toBe(now()->timestamp + 600);

    expect(
        preg_match(
            '/\A[a-f0-9]{64}\z/',
            $quote['quote_key']
        )
    )->toBe(1);

    expect(
        \Illuminate\Support\Str::isUuid(
            $quote['request_id']
        )
    )->toBeTrue();

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(1);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    $body = saasCreditApiBody(
        $quote
    );

    $response = $this->postJson(
        saasCreditApiConfirmUrl(),
        $body
    )->assertOk()
        ->assertJsonPath(
            'data.tenant_id',
            $s->tenant_id
        )
        ->assertJsonPath(
            'data.status',
            'paid'
        )
        ->assertJsonPath(
            'data.settlement_kind',
            'full_credit'
        )
        ->assertJsonPath(
            'data.amount',
            '49.98'
        )
        ->assertJsonMissingPath('data.metadata')
        ->assertJsonMissingPath('data.quote_key')
        ->assertJsonMissingPath('data.entity')
        ->assertJsonMissingPath('data.reference');

    $id = $response->json(
        'data.payment_id'
    );

    $payment = BillingPayment::findOrFail($id);

    $charge = $payment->charge;

    expect(data_get(
        $charge->metadata,
        'credit_confirmation.actor_id'
    ))->toBe($manager->id);

    expect(data_get(
        $charge->metadata,
        'credit_confirmation.quote_key_hash'
    ))->toBe(
        hash('sha256', $quote['quote_key'])
    );

    expect(data_get(
        $charge->metadata,
        'credit_confirmation.terms.total_cents'
    ))->toBe(4998);

    expect($s->refresh()->status)
        ->toBe('active');

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 0,
        'consumed_cents' => 4998,
        'available_cents' => 0,
    ]);

    $after = $s->getAttributes();

    // Replay after expiry must return the original
    // settlement rather than purchase another cycle.

    $this->travel(11)->minutes();

    $this->postJson(
        saasCreditApiConfirmUrl(),
        $body
    )->assertOk()
        ->assertJsonPath(
            'data.payment_id',
            $id
        );

    $this->assertAuthenticatedAs(
        $manager,
        'web'
    );

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($after);

    $this->getJson(
        '/api/saas/renovacao/historico'
    )->assertOk();

    expect(BillingCharge::count())
        ->toBe(2);

    expect(BillingPayment::count())
        ->toBe(2);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        1
    );

    // Sole HTTP request belongs to credit origin.

    Http::assertSentCount(1);
});

test('credit renewal API rejects manipulated scope amounts confirmation and quote identity', function () {

    [$s, $original, $wallet, $manager] =
        saasCreditApiFixture($this);

    $quote = saasCreditApiQuote(
        $this,
        $s
    );

    $body = saasCreditApiBody(
        $quote
    );

    $other =
        (string) \Illuminate\Support\Str::uuid();

    $this->postJson(
        saasCreditApiQuoteUrl(),
        [
            'expected_tenant' => $other,
        ]
    )->assertStatus(409);

    $this->postJson(
        saasCreditApiQuoteUrl(),
        [
            'expected_tenant' => $s->tenant_id,
            'amount' => '0.01',
        ]
    )->assertUnprocessable();

    $this->postJson(
        saasCreditApiConfirmUrl(),
        $body + ['amount' => '0.01']
    )->assertUnprocessable();

    $this->postJson(
        saasCreditApiConfirmUrl(),
        array_replace(
            $body,
            ['confirmed' => false]
        )
    )->assertUnprocessable();

    $this->postJson(
        saasCreditApiConfirmUrl(),
        array_replace(
            $body,
            ['expected_tenant' => $other]
        )
    )->assertStatus(409);

    $this->postJson(
        saasCreditApiConfirmUrl(),
        array_replace(
            $body,
            ['quote_key' => str_repeat('a', 64)]
        )
    )->assertUnprocessable()
        ->assertJsonPath(
            'errors.credit.0',
            'Cotação desatualizada ou inválida.'
        );

    $this->postJson(
        saasCreditApiConfirmUrl(),
        array_replace(
            $body,
            [
                'request_id' =>
                    (string) \Illuminate\Support\Str::uuid(),
            ]
        )
    )->assertUnprocessable();

    // Verify binding to the original actor.

    expect(
        fn () => app(
            \App\Services\Billing\SaasCreditRenewalQuoteService::class
        )->confirm(
            $s->tenant_id,
            $other,
            $body['request_id'],
            $body['expires_at'],
            $body['quote_key']
        )
    )->toThrow(ValidationException::class);

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(1);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    Http::assertSentCount(1);
});

test('credit renewal API revalidates changed commercial terms before consuming balance', function () {

    [$s, $original, $wallet, $manager] =
        saasCreditApiFixture($this);

    $quote = saasCreditApiQuote(
        $this,
        $s
    );

    // The balance still covers the changed price,
    // but the old commercial confirmation is invalid.

    $s->update([
        'price_amount' => '39.98',
    ]);

    $this->postJson(
        saasCreditApiConfirmUrl(),
        saasCreditApiBody($quote)
    )->assertUnprocessable()
        ->assertJsonPath(
            'errors.credit.0',
            'Cotação desatualizada ou inválida.'
        );

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    expect(BillingCharge::count())
        ->toBe(1);

    expect($s->refresh()->status)
        ->toBe('trialing');

    $fresh = saasCreditApiQuote(
        $this,
        $s
    );

    expect($fresh['total_cents'])
        ->toBe(3998);

    expect($fresh['balance_after_cents'])
        ->toBe('1000');

    $this->postJson(
        saasCreditApiConfirmUrl(),
        saasCreditApiBody($fresh)
    )->assertOk()
        ->assertJsonPath(
            'data.amount',
            '39.98'
        );

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 0,
        'consumed_cents' => 3998,
        'available_cents' => 1000,
    ]);

    Http::assertSentCount(1);
});

test('credit renewal API rejects expired and unconfirmed quotations without financial writes', function () {

    [$s, $original, $wallet, $manager] =
        saasCreditApiFixture($this);

    $quote = saasCreditApiQuote(
        $this,
        $s
    );

    $body = saasCreditApiBody(
        $quote
    );

    $this->travel(11)->minutes();

    $this->postJson(
        saasCreditApiConfirmUrl(),
        $body
    )->assertUnprocessable()
        ->assertJsonPath(
            'errors.credit.0',
            'Cotação expirada. Solicite uma nova cotação.'
        );

    // Extending the client-supplied expiry cannot
    // restore validity because expiry is signed.

    $this->postJson(
        saasCreditApiConfirmUrl(),
        array_replace(
            $body,
            [
                'expires_at' =>
                    now()->timestamp + 600,
            ]
        )
    )->assertUnprocessable()
        ->assertJsonPath(
            'errors.credit.0',
            'Cotação desatualizada ou inválida.'
        );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(BillingCharge::count())
        ->toBe(1);

    expect(BillingPayment::count())
        ->toBe(1);

    Http::assertSentCount(1);
});

test('credit renewal API rejects insufficient balance competing charges and unauthorized managers', function () {

    [$s, $original, $wallet, $manager] =
        saasCreditApiFixture($this);

    $s->update([
        'price_amount' => '59.98',
    ]);

    $this->postJson(
        saasCreditApiQuoteUrl(),
        [
            'expected_tenant' => $s->tenant_id,
        ]
    )->assertUnprocessable()
        ->assertJsonPath(
            'errors.credit.0',
            'Crédito comercial insuficiente.'
        );

    $s->update([
        'price_amount' => '49.98',
    ]);

    $quote = saasCreditApiQuote(
        $this,
        $s
    );

    $pending = saasAllocationCharge(
        $original,
        1000
    );

    $this->postJson(
        saasCreditApiConfirmUrl(),
        saasCreditApiBody($quote)
    )->assertUnprocessable()
        ->assertJsonPath(
            'errors.credit.0',
            'Existe outra cobrança pendente.'
        );

    // Synthetic test-only closure.

    $pending->update([
        'status' => BillingCharge::STATUS_CANCELED,
    ]);

    \App\Models\UserRole::query()
        ->where('user_id', $manager->id)
        ->delete();

    $this->postJson(
        saasCreditApiQuoteUrl(),
        [
            'expected_tenant' => $s->tenant_id,
        ]
    )->assertForbidden();

    $this->postJson(
        saasCreditApiConfirmUrl(),
        saasCreditApiBody($quote)
    )->assertForbidden();

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    expect($s->refresh()->status)
        ->toBe('trialing');

    expect(BillingPayment::count())
        ->toBe(1);

    Http::assertSentCount(1);
});


function saasPartialCreditFixture($test): array
{
    [$s, $original, $wallet] =
        saasCreditAllocationFixture($test);

    $test->travel(2)->days();

    $s->update([
        'price_amount' => '69.98',
    ]);

    config()->set(
        'billing.credits.partial_enabled',
        true
    );

    return [
        $s,
        $original,
        $wallet,
        app(SaasRenewalService::class),
    ];
}

function saasPartialRequestId(): string
{
    return (string) \Illuminate\Support\Str::uuid();
}

test('partial credit preparation reserves exact cents without provider or access and replays once', function () {

    [$s, $original, $wallet, $renewal] =
        saasPartialCreditFixture($this);

    $before = $s->refresh()->getAttributes();

    $id = saasPartialRequestId();

    $c = $renewal->preparePartialCreditRenewal(
        $s->tenant_id,
        $id
    );

    expect($c->total)->toBe('69.98');

    expect($c->subtotal)->toBe('69.98');

    expect($c->discount)->toBe('0.00');

    expect($c->status)->toBe('pending');

    expect(data_get(
        $c->metadata,
        'credit_settlement.amount_cents'
    ))->toBe(4998);

    expect(data_get(
        $c->metadata,
        'credit_settlement.external_cents'
    ))->toBe(2000);

    expect(data_get(
        $c->metadata,
        'credit_settlement.total_cents'
    ))->toBe(6998);

    expect(data_get(
        $c->metadata,
        'credit_issuance.state'
    ))->toBe('prepared');

    expect($c->payments()->count())->toBe(0);

    expect(
        $renewal->preparePartialCreditRenewal(
            $s->tenant_id,
            $id
        )->id
    )->toBe($c->id);

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 4998,
        'consumed_cents' => 0,
        'available_cents' => 0,
    ]);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        1
    );

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    expect(BillingCharge::count())->toBe(2);

    expect(BillingPayment::count())->toBe(1);

    Http::assertSentCount(1);
});

test('prepared partial credit blocks competing renewal issuance and subscription mutation', function () {

    [$s, $original, $wallet, $renewal] =
        saasPartialCreditFixture($this);

    $c = $renewal->preparePartialCreditRenewal(
        $s->tenant_id,
        saasPartialRequestId()
    );

    expect(
        fn () => $renewal->preparePartialCreditRenewal(
            $s->tenant_id,
            saasPartialRequestId()
        )
    )->toThrow(
        ValidationException::class,
        'Existe outra cobrança pendente.'
    );

    expect(
        fn () => $renewal->issue($s->tenant_id)
    )->toThrow(ValidationException::class);

    expect(
        fn () => $renewal->issueCreditRenewal(
            $s->tenant_id,
            saasPartialRequestId()
        )
    )->toThrow(ValidationException::class);

    expect(
        fn () => app(BillingService::class)
            ->createForSubscription($s)
    )->toThrow(ValidationException::class);

    expect(
        fn () => app(BillingService::class)
            ->subscriptionCharge($s)
    )->toThrow(ValidationException::class);

    expect(
        fn () => app(BillingService::class)
            ->createPayment(
                $c,
                'ifthenpay',
                BillingPayment::METHOD_MULTIBANCO
            )
    )->toThrow(ValidationException::class);

    expect(
        fn () => \Illuminate\Support\Facades\DB::transaction(
            fn () => SaasAdvancePaymentService::guardMutation(
                $s,
                'change_plan'
            )
        )
    )->toThrow(ValidationException::class);

    expect($c->refresh()->status)->toBe('pending');

    expect($c->payments()->count())->toBe(0);

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    expect(BillingCharge::count())->toBe(2);

    Http::assertSentCount(1);
});

test('unissued partial renewal can close once and allows a new operation without erasing history', function () {

    [$s, $original, $wallet, $renewal] =
        saasPartialCreditFixture($this);

    $id = saasPartialRequestId();

    $c = $renewal->preparePartialCreditRenewal(
        $s->tenant_id,
        $id
    );

    config()->set(
        'billing.credits.partial_enabled',
        false
    );

    config()->set(
        'billing.credits.spending_enabled',
        false
    );

    expect(
        $renewal->cancelPreparedPartialCreditRenewal(
            $s->tenant_id,
            $id
        )->status
    )->toBe('canceled');

    expect(
        $renewal->cancelPreparedPartialCreditRenewal(
            $s->tenant_id,
            $id
        )->id
    )->toBe($c->id);

    expect(data_get(
        $c->refresh()->metadata,
        'credit_issuance.state'
    ))->toBe('closed');

    $this->assertDatabaseHas(
        'saas_credit_allocations',
        [
            'billing_charge_id' => $c->id,
            'amount_cents' => 4998,
            'state' => 'released',
        ]
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    config()->set(
        'billing.credits.partial_enabled',
        true
    );

    config()->set(
        'billing.credits.spending_enabled',
        true
    );

    expect(
        fn () => $renewal->preparePartialCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(ValidationException::class);

    $replacement =
        $renewal->preparePartialCreditRenewal(
            $s->tenant_id,
            saasPartialRequestId()
        );

    expect($replacement->id)->not->toBe($c->id);

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        2
    );

    expect($s->refresh()->status)->toBe('trialing');

    Http::assertSentCount(1);
});

test('uncertain partial issuance cannot release credits even without a local payment', function () {

    [$s, $original, $wallet, $renewal] =
        saasPartialCreditFixture($this);

    $id = saasPartialRequestId();

    $c = $renewal->preparePartialCreditRenewal(
        $s->tenant_id,
        $id
    );

    // Synthetic uncertain issuance state.

    $meta = $c->metadata;

    $meta['credit_issuance']['state'] =
        'started';

    $meta['credit_issuance']['started_at'] =
        now()->toIso8601String();

    $c->update([
        'metadata' => $meta,
    ]);

    expect(
        fn () => $renewal->cancelPreparedPartialCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(ValidationException::class);

    expect(
        fn () => $renewal->preparePartialCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(ValidationException::class);

    expect(
        fn () => $renewal->issue($s->tenant_id)
    )->toThrow(ValidationException::class);

    expect($c->refresh()->status)->toBe('pending');

    // Synthetic invalid state, used to verify
    // the allocation service independently.

    $c->update([
        'status' => BillingCharge::STATUS_EXPIRED,
    ]);

    expect(
        fn () => \Illuminate\Support\Facades\DB::transaction(
            fn () => $wallet->releaseUnissued($c)
        )
    )->toThrow(ValidationException::class);

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    expect($c->payments()->count())->toBe(0);

    Http::assertSentCount(1);
});

test('partial credit preparation rejects full coverage disabled mode and rolls back reservation', function () {

    [$s, $original, $wallet, $renewal] =
        saasPartialCreditFixture($this);

    $id = saasPartialRequestId();

    $s->update([
        'price_amount' => '49.98',
    ]);

    expect(
        fn () => $renewal->preparePartialCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(
        ValidationException::class,
        'O pagamento parcial exige saldo positivo inferior ao preço.'
    );

    $s->update([
        'price_amount' => '69.98',
    ]);

    config()->set(
        'billing.credits.partial_enabled',
        false
    );

    expect(
        fn () => $renewal->preparePartialCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(
        \Symfony\Component\HttpKernel\Exception\HttpException::class
    );

    config()->set(
        'billing.credits.partial_enabled',
        true
    );

    expect(
        fn () => \Illuminate\Support\Facades\DB::transaction(
            function () use (
                $s,
                $renewal,
                $id
            ) {
                $renewal->preparePartialCreditRenewal(
                    $s->tenant_id,
                    $id
                );

                throw new \RuntimeException(
                    'PARTIAL-RESERVATION-ROLLBACK'
                );
            }
        )
    )->toThrow(
        \RuntimeException::class,
        'PARTIAL-RESERVATION-ROLLBACK'
    );

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    expect(BillingCharge::count())->toBe(1);

    expect(BillingPayment::count())->toBe(1);

    Http::assertSentCount(1);
});


function saasMixedIssuanceFixture($test): array
{
    [$s, $original, $wallet, $renewal] =
        saasPartialCreditFixture($test);

    $id = saasPartialRequestId();

    $c = $renewal->preparePartialCreditRenewal(
        $s->tenant_id,
        $id
    );

    config()->set(
        'billing.providers.ifthenpay.sandbox',
        false
    );

    config()->set(
        'billing.providers.ifthenpay.multibanco_url',
        'https://frotapro-mixed.invalid/mb'
    );

    Http::swap(
        new \Illuminate\Http\Client\Factory()
    );

    Http::preventStrayRequests();

    return [
        $s,
        $original,
        $wallet,
        $renewal,
        $id,
        $c,
    ];
}

function saasMixedIssueFake(
    BillingCharge $c,
    array $overrides = []
): void {
    Http::fake([
        'https://frotapro-mixed.invalid/mb' =>
            Http::response(
                array_replace([
                    'Status' => '0',
                    'Message' => 'OK',
                    'OrderId' => $c->number,
                    'Amount' => '20.00',
                    'Entity' => '11990',
                    'Reference' => '987654321',
                    'RequestId' => 'MIXED-'.$c->number,
                ], $overrides)
            ),
    ]);
}

test('mixed issuance sends only remaining cents and replays existing reference without consumption', function () {

    [$s, $original, $wallet, $renewal, $id, $c] =
        saasMixedIssuanceFixture($this);

    $before = $s->refresh()->getAttributes();

    saasMixedIssueFake($c);

    $billing = app(BillingService::class);

    $p = $billing->createPartialCreditPayment($c);

    Http::assertSent(
        fn ($request) =>
            $request->url() === 'https://frotapro-mixed.invalid/mb' &&
            $request['orderId'] === $c->number &&
            $request['amount'] === '20.00'
    );

    expect($p->amount)->toBe('20.00');
    expect($p->currency)->toBe('EUR');
    expect($p->provider)->toBe('ifthenpay');
    expect($p->method)->toBe('multibanco');
    expect($p->status)->toBe('pending');
    expect($p->reference)->toBe('987654321');
    expect($p->external_id)->toBe('MIXED-'.$c->number);
    expect($p->provider_reference)->toBe($c->number);
    expect($p->paid_at)->toBeNull();

    expect($c->refresh()->total)->toBe('69.98');
    expect($c->discount)->toBe('0.00');
    expect($c->status)->toBe('pending');

    expect(data_get(
        $c->metadata,
        'credit_issuance.state'
    ))->toBe('issued');

    expect(data_get(
        $c->metadata,
        'credit_issuance.started_at'
    ))->not->toBeNull();

    expect(data_get(
        $c->metadata,
        'credit_issuance.issued_at'
    ))->not->toBeNull();

    expect(data_get(
        $c->metadata,
        'credit_issuance.mb_key_hash'
    ))->toBe(
        hash_hmac(
            'sha256',
            trim((string) config('billing.providers.ifthenpay.mb_key')),
            (string) config('app.key')
        )
    );

    expect(
        $billing->createPartialCreditPayment($c)->id
    )->toBe($p->id);

    expect(
        fn () => $billing->confirmPaid($p)
    )->toThrow(ValidationException::class);

    expect(
        fn () => $renewal->cancelPreparedPartialCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(ValidationException::class);

    // An expired reference cannot cause a new
    // issuance or release.

    $p->update([
        'expires_at' => now()->subSecond(),
    ]);

    expect(
        fn () => $billing->createPartialCreditPayment($c)
    )->toThrow(ValidationException::class);

    expect($c->payments()->count())->toBe(1);

    expect($p->refresh()->status)->toBe('pending');

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 4998,
        'consumed_cents' => 0,
        'available_cents' => 0,
    ]);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    Http::assertSentCount(1);
});

test('mixed issuance HTTP failure preserves durable claim and prohibits retry and cancellation', function () {

    [$s, $original, $wallet, $renewal, $id, $c] =
        saasMixedIssuanceFixture($this);

    Http::fake([
        'https://frotapro-mixed.invalid/mb' =>
            Http::response([], 503),
    ]);

    $billing = app(BillingService::class);

    expect(
        fn () => $billing->createPartialCreditPayment($c)
    )->toThrow(
        \RuntimeException::class,
        'Emissão Multibanco incerta. Reserva preservada.'
    );

    expect(data_get(
        $c->refresh()->metadata,
        'credit_issuance.state'
    ))->toBe('started');

    expect($c->payments()->count())->toBe(0);

    expect(
        fn () => $billing->createPartialCreditPayment($c)
    )->toThrow(ValidationException::class);

    expect(
        fn () => $renewal->cancelPreparedPartialCreditRenewal(
            $s->tenant_id,
            $id
        )
    )->toThrow(ValidationException::class);

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    expect($c->refresh()->status)->toBe('pending');

    expect($s->refresh()->status)->toBe('trialing');

    Http::assertSentCount(1);
});

test('mixed issuance rejects fractional cent provider response without rounding', function () {

    [$s, $original, $wallet, $renewal, $id, $c] =
        saasMixedIssuanceFixture($this);

    saasMixedIssueFake(
        $c,
        ['Amount' => '20.001']
    );

    expect(
        fn () => app(BillingService::class)
            ->createPartialCreditPayment($c)
    )->toThrow(\RuntimeException::class);

    expect(data_get(
        $c->refresh()->metadata,
        'credit_issuance.state'
    ))->toBe('started');

    expect($c->payments()->count())->toBe(0);

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    Http::assertSentCount(1);
});

test('mixed issuance refuses duplicate external identity and preserves original payment', function () {

    [$s, $original, $wallet, $renewal, $id, $c] =
        saasMixedIssuanceFixture($this);

    $old = $original->payments()->firstOrFail();

    $before = $old->getAttributes();

    saasMixedIssueFake(
        $c,
        ['RequestId' => $old->external_id]
    );

    expect(
        fn () => app(BillingService::class)
            ->createPartialCreditPayment($c)
    )->toThrow(
        \RuntimeException::class,
        'Identidade externa incompatível. Reserva preservada.'
    );

    expect(data_get(
        $c->refresh()->metadata,
        'credit_issuance.state'
    ))->toBe('started');

    expect($c->payments()->count())->toBe(0);

    expect(
        $old->refresh()->getAttributes()
    )->toEqual($before);

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    Http::assertSentCount(1);
});

test('mixed issuance rejects disabled feature sandbox and changed contracted price before claim', function () {

    [$s, $original, $wallet, $renewal, $id, $c] =
        saasMixedIssuanceFixture($this);

    $billing = app(BillingService::class);

    config()->set(
        'billing.credits.partial_enabled',
        false
    );

    expect(
        fn () => $billing->createPartialCreditPayment($c)
    )->toThrow(
        \Symfony\Component\HttpKernel\Exception\HttpException::class
    );

    config()->set(
        'billing.credits.partial_enabled',
        true
    );

    config()->set(
        'billing.providers.ifthenpay.sandbox',
        true
    );

    expect(
        fn () => $billing->createPartialCreditPayment($c)
    )->toThrow(ValidationException::class);

    config()->set(
        'billing.providers.ifthenpay.sandbox',
        false
    );

    $s->update([
        'price_amount' => '79.98',
    ]);

    expect(
        fn () => $billing->createPartialCreditPayment($c)
    )->toThrow(ValidationException::class);

    expect(data_get(
        $c->refresh()->metadata,
        'credit_issuance.state'
    ))->toBe('prepared');

    expect($c->payments()->count())->toBe(0);

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    Http::assertNothingSent();
});

test('mixed issuance refuses missing reservation instead of creating a replacement', function () {

    [$s, $original, $wallet, $renewal, $id, $c] =
        saasMixedIssuanceFixture($this);

    // Deliberate test-only corruption
    // of an isolated SQLite fixture.

    \Illuminate\Support\Facades\DB::table(
        'saas_credit_allocations'
    )
        ->where('billing_charge_id', $c->id)
        ->delete();

    expect(
        fn () => app(BillingService::class)
            ->createPartialCreditPayment($c)
    )->toThrow(
        ValidationException::class,
        'Reserva de pagamento misto incompatível.'
    );

    expect(data_get(
        $c->refresh()->metadata,
        'credit_issuance.state'
    ))->toBe('prepared');

    expect($c->payments()->count())->toBe(0);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    Http::assertNothingSent();
});


function saasMixedSettlementFixture($test): array
{
    [$s, $original, $wallet, $renewal, $id, $c] =
        saasMixedIssuanceFixture($test);

    saasMixedIssueFake($c);

    $p = app(BillingService::class)
        ->createPartialCreditPayment($c);

    config()->set(
        'billing.providers.ifthenpay.callback_key',
        'MIXED-CALLBACK-TEST'
    );

    return [
        $s,
        $original,
        $wallet,
        $c,
        $p,
    ];
}

function saasMixedCallbackUrl(
    BillingPayment $p,
    array $overrides = []
): string {
    return '/api/payments/ifthenpay/callback?' .
        http_build_query(
            array_replace([
                'key' => 'MIXED-CALLBACK-TEST',
                'orderId' => $p->provider_reference,
                'requestId' => $p->external_id,
                'entity' => $p->entity,
                'reference' => $p->reference,
                'amount' => $p->amount,
                'payment_datetime' => now()->format('d-m-Y H:i:s'),
            ], $overrides)
        );
}

test('mixed callback settles original charge and consumes exact credit once even when new spending is disabled', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $preparedStart =
        $c->refresh()->period_start->toIso8601String();

    $originalAttributes =
        $original->refresh()->getAttributes();

    $this->travel(1)->days();

    config()->set(
        'billing.credits.enabled',
        false
    );

    config()->set(
        'billing.credits.spending_enabled',
        false
    );

    config()->set(
        'billing.credits.partial_enabled',
        false
    );

    $url = saasMixedCallbackUrl($p);

    $this->get($url)
        ->assertOk()
        ->assertSeeText('OK');

    $c->refresh();
    $p->refresh();
    $s->refresh();

    expect($c->status)->toBe('paid');
    expect($p->status)->toBe('paid');
    expect($c->total)->toBe('69.98');
    expect($c->discount)->toBe('0.00');
    expect($p->amount)->toBe('20.00');
    expect($c->payments()->count())->toBe(1);

    expect(data_get(
        $c->metadata,
        'settlement_kind'
    ))->toBe('partial_credit');

    expect(data_get(
        $c->metadata,
        'credit_issuance.state'
    ))->toBe('settled');

    expect(data_get(
        $c->metadata,
        'credit_settlement.prepared_period_start'
    ))->toBe($preparedStart);

    expect($s->status)->toBe('active');

    expect($s->trial_ends_at)->toBeNull();

    expect(
        $c->period_start->equalTo($p->paid_at)
    )->toBeTrue();

    expect(
        $c->period_end->equalTo(
            $p->paid_at->copy()->addYear()
        )
    )->toBeTrue();

    expect(
        $s->current_period_ends_at->equalTo(
            $c->period_end
        )
    )->toBeTrue();

    $this->assertDatabaseHas(
        'saas_credit_allocations',
        [
            'billing_charge_id' => $c->id,
            'state' => 'consumed',
            'amount_cents' => 4998,
        ]
    );

    config()->set(
        'billing.credits.enabled',
        true
    );

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 0,
        'consumed_cents' => 4998,
        'available_cents' => 0,
    ]);

    $after = [
        $s->getAttributes(),
        $c->getAttributes(),
        $p->getAttributes(),
    ];

    $this->travel(1)->days();

    $this->get($url)->assertOk();

    expect([
        $s->refresh()->getAttributes(),
        $c->refresh()->getAttributes(),
        $p->refresh()->getAttributes(),
    ])->toEqual($after);

    expect(
        $original->refresh()->getAttributes()
    )->toEqual($originalAttributes);

    expect(BillingCharge::count())->toBe(2);
    expect(BillingPayment::count())->toBe(2);

    Http::assertSentCount(1);
});

test('mixed callback rejects invalid secret full amount fractional cents and modified reference', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $before = $s->refresh()->getAttributes();

    foreach ([
        ['key' => 'wrong'],
        ['amount' => '69.98'],
        ['amount' => '20.001'],
        ['reference' => 'x'.$p->reference],
        ['entity' => 'x'.$p->entity],
        ['requestId' => 'wrong'],
    ] as $bad) {

        $this->get(
            saasMixedCallbackUrl($p, $bad)
        )->assertStatus(400);
    }

    expect($c->refresh()->status)->toBe('pending');
    expect($p->refresh()->status)->toBe('pending');

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    Http::assertSentCount(1);
});

test('mixed callback cannot consume a missing reservation or recreate it', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    // Deliberate test-only corruption.

    \Illuminate\Support\Facades\DB::table(
        'saas_credit_allocations'
    )
        ->where('billing_charge_id', $c->id)
        ->delete();

    $this->get(
        saasMixedCallbackUrl($p)
    )->assertStatus(400);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        0
    );

    expect(
        $wallet->balance($s->tenant_id)['available_cents']
    )->toBe(4998);

    expect($p->refresh()->status)->toBe('pending');
    expect($c->refresh()->status)->toBe('pending');
    expect($s->refresh()->status)->toBe('trialing');

    Http::assertSentCount(1);
});

test('mixed callback preserves reserve when contracted price changes or subscription is suspended', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $s->update([
        'price_amount' => '79.98',
    ]);

    $this->get(
        saasMixedCallbackUrl($p)
    )->assertStatus(400);

    $s->update([
        'price_amount' => '69.98',
        'status' => SaasSubscription::STATUS_SUSPENDED,
    ]);

    $this->get(
        saasMixedCallbackUrl($p)
    )->assertStatus(400);

    expect($s->refresh()->status)->toBe('suspended');
    expect($p->refresh()->status)->toBe('pending');
    expect($c->refresh()->status)->toBe('pending');

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    Http::assertSentCount(1);
});

test('mixed callback rolls back payment charge and consumption if activation fails', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $before = [
        $s->refresh()->getAttributes(),
        $c->refresh()->getAttributes(),
        $p->refresh()->getAttributes(),
    ];

    SaasSubscription::updating(
        function (SaasSubscription $model): void {

            if (
                $model->status ===
                    SaasSubscription::STATUS_ACTIVE
            ) {

                $consumed = \Illuminate\Support\Facades\DB::table(
                    'saas_credit_allocations'
                )
                    ->where('tenant_id', $model->tenant_id)
                    ->where('state', 'consumed')
                    ->sum('amount_cents');

                if ((int) $consumed !== 4998) {
                    throw new \LogicException(
                        'Rollback test did not reach credit consumption.'
                    );
                }

                throw ValidationException::withMessages([
                    'payment' => 'MIXED-ROLLBACK-TEST',
                ]);
            }
        }
    );

    $this->get(
        saasMixedCallbackUrl($p)
    )->assertStatus(400);

    expect([
        $s->refresh()->getAttributes(),
        $c->refresh()->getAttributes(),
        $p->refresh()->getAttributes(),
    ])->toEqual($before);

    expect(
        $wallet->balance($s->tenant_id)['reserved_cents']
    )->toBe(4998);

    expect(
        $wallet->balance($s->tenant_id)['consumed_cents']
    )->toBe(0);

    Http::assertSentCount(1);
});

test('mixed callback honours confirmed residual payment after reference expiry while original obligation is pending', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $this->travel(9)->days();

    expect(
        $p->expires_at->isPast()
    )->toBeTrue();

    $this->get(
        saasMixedCallbackUrl($p)
    )->assertOk();

    expect($p->refresh()->status)->toBe('paid');
    expect($c->refresh()->status)->toBe('paid');
    expect($s->refresh()->status)->toBe('active');

    expect(
        $wallet->balance($s->tenant_id)['consumed_cents']
    )->toBe(4998);

    Http::assertSentCount(1);
});

test('mixed reconciliation uses an order scoped lookup without conventional fallback', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    saasMixedReadFake([]);

    expect(
        saasMixedReadRun()
    )->toBe([
        'checked' => 1,
        'confirmed' => 0,
        'pending' => 1,
        'errors' => 0,
    ]);

    Http::assertSent(
        fn ($request) =>
            $request->url() ===
                'https://frotapro-mixed.invalid/read' &&

            $request->method() === 'POST' &&

            $request['orderId'] ===
                $c->number &&

            $request['boKey'] ===
                'MIXED-BO-TEST'
    );

    expect($p->refresh()->status)
        ->toBe('pending');

    expect($c->refresh()->status)
        ->toBe('pending');

    expect(
        $wallet->balance(
            $s->tenant_id
        )['reserved_cents']
    )->toBe(4998);

    Http::assertSentCount(1);
});


function saasMixedReadRow(
    BillingPayment $p
): array {
    return [
        'orderId' => $p->provider_reference,

        'requestId' => $p->external_id,

        'reference' => $p->reference,

        'entity' => 'MB',

        'subEntity' =>
            (string) config(
                'billing.providers.ifthenpay.mb_key'
            ),

        'amount' => '20.00',

        'paymentDate' =>
            now()->copy()
                ->setTimezone('Europe/Lisbon')
                ->format('d-m-Y H:i:s'),

        'status' => 'paid',
    ];
}

function saasMixedReadFake(
    array $rows,
    int $httpStatus = 200,
    int $apiStatus = 200
): void {
    config()->set(
        'billing.providers.ifthenpay.backoffice_key',
        'MIXED-BO-TEST'
    );

    config()->set(
        'billing.providers.ifthenpay.reconciliation_url',
        'https://frotapro-mixed.invalid/read'
    );

    Http::swap(
        new \Illuminate\Http\Client\Factory()
    );

    Http::preventStrayRequests();

    Http::fake([
        'https://frotapro-mixed.invalid/read' =>
            Http::response([
                'status' => $apiStatus,
                'payments' => $rows,
            ], $httpStatus),
    ]);
}

function saasMixedReadRun(): array
{
    return app(
        \App\Services\Billing\IfthenpayReconciliationService::class
    )->reconcilePending();
}

test('mixed reconciliation settles verified residual and accepts later callback without duplicate credit', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $this->travel(1)->days();

    $row = saasMixedReadRow($p);

    saasMixedReadFake([$row]);

    config()->set(
        'billing.credits.enabled',
        false
    );

    config()->set(
        'billing.credits.spending_enabled',
        false
    );

    config()->set(
        'billing.credits.partial_enabled',
        false
    );

    expect(
        saasMixedReadRun()
    )->toBe([
        'checked' => 1,
        'confirmed' => 1,
        'pending' => 0,
        'errors' => 0,
    ]);

    Http::assertSent(
        fn ($request) =>
            $request->url() ===
                'https://frotapro-mixed.invalid/read' &&

            $request['boKey'] ===
                'MIXED-BO-TEST' &&

            $request['orderId'] ===
                $c->number
    );

    expect($p->refresh()->status)
        ->toBe('paid');

    expect($p->amount)
        ->toBe('20.00');

    expect($c->refresh()->total)
        ->toBe('69.98');

    expect($c->status)
        ->toBe('paid');

    expect($s->refresh()->status)
        ->toBe('active');

    expect(data_get(
        $p->metadata,
        'ifthenpay_reconciliation.source'
    ))->toBe('ifthenpay_reconciliation');

    expect(data_get(
        $p->metadata,
        'ifthenpay_reconciliation.payment_datetime'
    ))->toBe($row['paymentDate']);

    expect(data_get(
        $p->metadata,
        'ifthenpay_reconciliation.provider_entity'
    ))->toBe('MB');

    expect(data_get(
        $p->metadata,
        'ifthenpay_callback'
    ))->toBeNull();

    expect(
        json_encode($p->metadata)
    )->not->toContain(
        (string) config(
            'billing.providers.ifthenpay.mb_key'
        )
    );

    expect(
        json_encode($p->metadata)
    )->not->toContain('MIXED-BO-TEST');

    config()->set(
        'billing.credits.enabled',
        true
    );

    expect(
        $wallet->balance($s->tenant_id)
    )->toBe([
        'granted_cents' => 4998,
        'reserved_cents' => 0,
        'consumed_cents' => 4998,
        'available_cents' => 0,
    ]);

    $before = [
        $s->getAttributes(),
        $c->getAttributes(),
        $p->getAttributes(),
    ];

    // The callback may arrive after reconciliation.

    $this->get(
        saasMixedCallbackUrl($p)
    )->assertOk();

    expect([
        $s->refresh()->getAttributes(),
        $c->refresh()->getAttributes(),
        $p->refresh()->getAttributes(),
    ])->toEqual($before);

    expect(
        saasMixedReadRun()
    )->toBe([
        'checked' => 0,
        'confirmed' => 0,
        'pending' => 0,
        'errors' => 0,
    ]);

    expect(
        BillingCharge::count()
    )->toBe(2);

    expect(
        BillingPayment::count()
    )->toBe(2);

    $this->assertDatabaseCount(
        'saas_credit_allocations',
        1
    );

    Http::assertSentCount(1);
});

test('mixed reconciliation preserves an expired reference and credit when provider returns no payment', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $this->travel(9)->days();

    expect(
        $p->expires_at->isPast()
    )->toBeTrue();

    saasMixedReadFake([]);

    expect(
        saasMixedReadRun()
    )->toBe([
        'checked' => 1,
        'confirmed' => 0,
        'pending' => 1,
        'errors' => 0,
    ]);

    expect($p->refresh()->status)
        ->toBe('pending');

    expect($c->refresh()->status)
        ->toBe('pending');

    expect(
        $wallet->balance(
            $s->tenant_id
        )['reserved_cents']
    )->toBe(4998);

    expect(
        $wallet->balance(
            $s->tenant_id
        )['consumed_cents']
    )->toBe(0);

    Http::assertSentCount(1);
});

test('mixed reconciliation rejects ambiguous and divergent external evidence', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $row = saasMixedReadRow($p);

    $cases = [
        [$row, $row],
    ];

    foreach ([
        ['subEntity' => 'OTHER-ACCOUNT'],

        ['orderId' => 'wrong'],

        ['requestId' => 'wrong'],

        ['reference' => '111111111'],

        ['amount' => '69.98'],

        ['amount' => '20.001'],

        ['entity' => '00000'],

        ['status' => 'pending'],

        ['paymentStatus' => 'pending'],

        ['paymentDate' => '31-02-2026 12:00:00'],

        [
            'paymentDate' =>
                now()->copy()
                    ->subDay()
                    ->setTimezone('Europe/Lisbon')
                    ->format('d-m-Y H:i:s'),
        ],

        [
            'paymentDate' =>
                now()->copy()
                    ->addDay()
                    ->setTimezone('Europe/Lisbon')
                    ->format('d-m-Y H:i:s'),
        ],

        ['currency' => 'USD'],

    ] as $change) {

        $cases[] = [
            array_replace(
                $row,
                $change
            ),
        ];
    }

    $before = [
        $s->refresh()->getAttributes(),
        $c->refresh()->getAttributes(),
        $p->refresh()->getAttributes(),
    ];

    foreach ($cases as $rows) {

        saasMixedReadFake($rows);

        expect(
            saasMixedReadRun()
        )->toBe([
            'checked' => 1,
            'confirmed' => 0,
            'pending' => 0,
            'errors' => 1,
        ]);

        expect([
            $s->refresh()->getAttributes(),
            $c->refresh()->getAttributes(),
            $p->refresh()->getAttributes(),
        ])->toEqual($before);

        Http::assertSentCount(1);
    }

    expect(
        $wallet->balance(
            $s->tenant_id
        )['reserved_cents']
    )->toBe(4998);

    expect(
        $wallet->balance(
            $s->tenant_id
        )['consumed_cents']
    )->toBe(0);
});

test('mixed reconciliation leaves suspended subscription and reservation intact until resolution', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $s->update([
        'status' =>
            SaasSubscription::STATUS_SUSPENDED,
    ]);

    saasMixedReadFake([
        saasMixedReadRow($p),
    ]);

    expect(
        saasMixedReadRun()
    )->toBe([
        'checked' => 1,
        'confirmed' => 0,
        'pending' => 0,
        'errors' => 1,
    ]);

    expect($s->refresh()->status)
        ->toBe('suspended');

    expect($p->refresh()->status)
        ->toBe('pending');

    expect($c->refresh()->status)
        ->toBe('pending');

    expect(
        $wallet->balance(
            $s->tenant_id
        )['reserved_cents']
    )->toBe(4998);

    Http::assertSentCount(1);
});

test('mixed reconciliation preserves reservation on transport error or changed account', function () {

    [$s, $original, $wallet, $c, $p] =
        saasMixedSettlementFixture($this);

    $row = saasMixedReadRow($p);

    $error = [
        'checked' => 1,
        'confirmed' => 0,
        'pending' => 0,
        'errors' => 1,
    ];

    saasMixedReadFake(
        [$row],
        503
    );

    expect(
        saasMixedReadRun()
    )->toBe($error);

    Http::assertSentCount(1);

    saasMixedReadFake(
        [$row],
        200,
        403
    );

    expect(
        saasMixedReadRun()
    )->toBe($error);

    Http::assertSentCount(1);

    saasMixedReadFake([$row]);

    config()->set(
        'billing.providers.ifthenpay.mb_key',
        'CHANGED-TEST-KEY'
    );

    expect(
        saasMixedReadRun()
    )->toBe($error);

    Http::assertNothingSent();

    expect($p->refresh()->status)
        ->toBe('pending');

    expect($c->refresh()->status)
        ->toBe('pending');

    expect(
        $wallet->balance(
            $s->tenant_id
        )['reserved_cents']
    )->toBe(4998);
});
