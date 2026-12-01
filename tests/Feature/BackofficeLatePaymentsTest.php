<?php

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

function lateAdminUser(bool $admin = true): User
{
    $user = User::factory()->create([
        'ativo' => true,
    ]);

    if ($admin) {
        $role = Role::query()
            ->where('codigo', 'super_admin')
            ->firstOrFail();

        UserRole::create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => null,
        ]);
    }

    return $user;
}

function lateAdminFixture(
    string $state = 'verified_for_manual_review'
): BillingPayment {
    $charge = BillingCharge::create([
        'tenant_id' => null,
        'source_type' =>
            BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
        'source_id' => (string) Str::uuid(),
        'number' => 'SAAS-REVIEW-' . Str::upper(
            Str::random(8)
        ),
        'status' => BillingCharge::STATUS_EXPIRED,
        'subtotal' => '29.90',
        'discount' => '0.00',
        'total' => '29.90',
        'currency' => 'EUR',
        'idempotency_key' => (string) Str::uuid(),
        'metadata' => [
            'renewal' => true,
        ],
    ]);

    return BillingPayment::create([
        'billing_charge_id' => $charge->id,
        'provider' => 'ifthenpay',
        'method' => BillingPayment::METHOD_MULTIBANCO,
        'status' => BillingPayment::STATUS_EXPIRED,
        'amount' => '29.90',
        'currency' => 'EUR',
        'entity' => '11990',
        'reference' => '123456789',
        'external_id' => 'REVIEW-REQ',
        'provider_reference' => 'REVIEW-ORDER',
        'expires_at' => now()->subDay(),
        'metadata' => [
            'late_payment_review' => [
                'state' => $state,
                'reported_at' => now()->subHour()->toIso8601String(),
                'verified_at' => now()->toIso8601String(),
            ],
        ],
    ]);
}

function lateAdminUrl(string $suffix = ''): string
{
    return '/api/backoffice/faturacao/pagamentos-tardios' .
        $suffix;
}

test('5c2j lista exige autenticacao', function () {
    $this->getJson(lateAdminUrl())
        ->assertUnauthorized();
});

test('5c2j utilizador comum nao consulta regularizacoes', function () {
    lateAdminFixture();

    $this->actingAs(lateAdminUser(false))
        ->getJson(lateAdminUrl())
        ->assertForbidden();
});

test('5c2j superadmin lista apenas pagamentos tardios', function () {
    $payment = lateAdminFixture();
    lateAdminFixture('reported');

    $this->actingAs(lateAdminUser())
        ->getJson(lateAdminUrl())
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath(
            'data.0.payment_status',
            BillingPayment::STATUS_EXPIRED
        )
        ->assertJsonPath('meta.total', 2);

    $this->getJson(
        lateAdminUrl('?state=verified_for_manual_review')
    )
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $payment->id);
});

test('5c2j pagamento comunicado mas nao verificado nao e resolvido', function () {
    $payment = lateAdminFixture('reported');

    $this->actingAs(lateAdminUser())
        ->postJson(
            lateAdminUrl('/' . $payment->id . '/acao'),
            [
                'action' => 'start_review',
                'notes' =>
                    'Foi iniciado um pedido sem confirmação financeira.',
            ]
        )
        ->assertUnprocessable();

    expect(data_get(
        $payment->fresh()->metadata,
        'late_payment_review.state'
    ))->toBe('reported');
});

test('5c2j superadmin inicia analise com autoria', function () {
    $payment = lateAdminFixture();
    $admin = lateAdminUser();

    $this->actingAs($admin)
        ->postJson(
            lateAdminUrl('/' . $payment->id . '/acao'),
            [
                'action' => 'start_review',
                'notes' =>
                    'Pagamento confirmado pelo prestador e enviado para análise.',
            ]
        )
        ->assertOk()
        ->assertJsonPath(
            'data.review.state',
            'under_review'
        );

    $review = data_get(
        $payment->fresh()->metadata,
        'late_payment_review'
    );

    expect($review['events'])->toHaveCount(1);
    expect($review['events'][0]['by_user_id'])
        ->toBe($admin->id);
});

test('5c2j registo de resolucao nao altera estados financeiros', function () {
    $payment = lateAdminFixture();
    $admin = lateAdminUser();

    $this->actingAs($admin);

    $url = lateAdminUrl(
        '/' . $payment->id . '/acao'
    );

    $this->postJson($url, [
        'action' => 'start_review',
        'notes' =>
            'A equipa financeira confirmou que este caso deve ser analisado.',
    ])->assertOk();

    $this->postJson($url, [
        'action' => 'record_resolution',
        'notes' =>
            'Foi registado o comprovativo externo da operação declarada.',
        'resolution_type' => 'external_credit_declared',
        'external_reference' => 'TRANSFER-TEST-001',
    ])
        ->assertOk()
        ->assertJsonPath(
            'data.review.state',
            'resolution_recorded'
        )
        ->assertJsonPath(
            'data.review.resolution.external_reference',
            'TRANSFER-TEST-001'
        );

    $payment->refresh();

    expect($payment->status)
        ->toBe(BillingPayment::STATUS_EXPIRED);

    expect($payment->paid_at)->toBeNull();

    expect($payment->charge->fresh()->status)
        ->toBe(BillingCharge::STATUS_EXPIRED);

    expect($payment->charge->fresh()->paid_at)
        ->toBeNull();

    expect(data_get(
        $payment->metadata,
        'late_payment_review.events'
    ))->toHaveCount(2);
});

test('5c2j resolucao sem referencia e rejeitada', function () {
    $payment = lateAdminFixture('under_review');

    $this->actingAs(lateAdminUser())
        ->postJson(
            lateAdminUrl('/' . $payment->id . '/acao'),
            [
                'action' => 'record_resolution',
                'notes' =>
                    'Foi analisada a situação financeira com detalhe.',
                'resolution_type' => 'external_credit_declared',
            ]
        )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('external_reference');
});

test('5c2j resolucao repetida nao duplica eventos', function () {
    $payment = lateAdminFixture('under_review');

    $this->actingAs(lateAdminUser());

    $url = lateAdminUrl(
        '/' . $payment->id . '/acao'
    );

    $payload = [
        'action' => 'record_resolution',
        'notes' =>
            'Foi documentado um crédito financeiro realizado externamente.',
        'resolution_type' => 'external_credit_declared',
        'external_reference' => 'CREDIT-TEST-001',
    ];

    $this->postJson($url, $payload)->assertOk();

    $this->postJson($url, $payload)
        ->assertUnprocessable();

    expect(data_get(
        $payment->fresh()->metadata,
        'late_payment_review.events'
    ))->toHaveCount(1);
});

test('5c2j cliente nao controla estado ou valor', function () {
    $payment = lateAdminFixture();

    $this->actingAs(lateAdminUser())
        ->postJson(
            lateAdminUrl('/' . $payment->id . '/acao'),
            [
                'action' => 'start_review',
                'notes' =>
                    'Registo de tentativa de alteração indevida dos campos.',
                'amount' => '0.01',
                'payment_status' => 'paid',
            ]
        )
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'amount',
            'payment_status',
        ]);
});


test('advance late payment review preserves financial states and is filterable', function () {
    $ordinary = lateAdminFixture();
    $advance = lateAdminFixture();

    $charge = $advance->charge;

    $charge->update([
        'metadata' => [
            'renewal' => true,
            'advance_payment' => true,
        ],
        'period_start' => now()->addMonthNoOverflow(),
        'period_end' => now()->addMonthsNoOverflow(2),
    ]);

    $admin = lateAdminUser();

    $this->actingAs($admin);

    $this->getJson(
        lateAdminUrl('?advance_only=1')
    )->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $advance->id)
        ->assertJsonPath(
            'data.0.charge.advance_payment',
            true
        )
        ->assertJsonPath(
            'data.0.charge.period_start',
            $charge->period_start->toIso8601String()
        )
        ->assertJsonPath(
            'data.0.charge.period_end',
            $charge->period_end->toIso8601String()
        );

    $this->getJson(
        lateAdminUrl('?advance_only=invalid')
    )->assertUnprocessable();

    $this->getJson(
        lateAdminUrl()
    )->assertOk()
        ->assertJsonPath('meta.total', 2);

    $classifier = \App\Support\BillingChargeSituation::class;

    expect(
        $classifier::describe(
            $charge->fresh()->load('payments')
        )['payment_situation']
    )->toBe('late_review');

    $url = lateAdminUrl(
        '/'.$advance->id.'/acao'
    );

    $this->postJson($url, [
        'action' => 'start_review',
        'notes' =>
            'Pagamento antecipado confirmado para análise administrativa.',
    ])->assertOk()
        ->assertJsonPath(
            'data.review.state',
            'under_review'
        );

    expect(
        $classifier::describe(
            $charge->fresh()->load('payments')
        )['payment_situation']
    )->toBe('late_review');

    $this->postJson($url, [
        'action' => 'record_resolution',
        'notes' =>
            'Registo declarativo do crédito efetuado externamente.',
        'resolution_type' =>
            'external_credit_declared',
        'external_reference' =>
            'ADVANCE-EXTERNAL-CREDIT-TEST',
    ])->assertOk()
        ->assertJsonPath(
            'data.review.state',
            'resolution_recorded'
        );

    expect(
        $classifier::describe(
            $charge->fresh()->load('payments')
        )['payment_situation']
    )->toBe('resolution_recorded');

    expect($advance->refresh()->status)
        ->toBe('expired');

    expect($advance->paid_at)
        ->toBeNull();

    expect($charge->refresh()->status)
        ->toBe('expired');

    expect($charge->paid_at)
        ->toBeNull();

    expect(data_get(
        $advance->metadata,
        'late_payment_review.events.1.by_user_id'
    ))->toBe($admin->id);

    expect(data_get(
        $ordinary->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('verified_for_manual_review');
});


function manualLateVerificationConfig(): void
{
    config()->set(
        'billing.providers.ifthenpay.backoffice_key',
        'BACKOFFICE-TEST-NOT-REAL'
    );

    config()->set(
        'billing.providers.ifthenpay.reconciliation_url',
        'https://frotapro-manual-review.invalid/read'
    );

    \Illuminate\Support\Facades\Http::preventStrayRequests();
}

test('manual late verification requires authentication and superadmin', function () {
    manualLateVerificationConfig();

    $payment = lateAdminFixture('reported');

    \Illuminate\Support\Facades\Http::fake();

    $url = lateAdminUrl(
        '/'.$payment->id.'/verificar'
    );

    $this->postJson($url, [])
        ->assertUnauthorized();

    $this->actingAs(lateAdminUser(false))
        ->postJson($url, [])
        ->assertForbidden();

    \Illuminate\Support\Facades\Http::assertNothingSent();
});

test('manual late verification confirms selected payment once and records administrator', function () {
    manualLateVerificationConfig();

    $payment = lateAdminFixture('reported');

    $other = lateAdminFixture('reported');

    $admin = lateAdminUser();

    \Illuminate\Support\Facades\Http::fake([
        'https://frotapro-manual-review.invalid/read' =>
            \Illuminate\Support\Facades\Http::response([
                'payments' => [[
                    'reference' => $payment->reference,
                    'requestId' => $payment->external_id,
                    'orderId' => $payment->provider_reference,
                    'amount' => $payment->amount,
                ]],
            ]),
    ]);

    $url = lateAdminUrl(
        '/'.$payment->id.'/verificar'
    );

    $this->actingAs($admin)
        ->postJson($url, [])
        ->assertOk()
        ->assertJsonPath('data.checked', 1)
        ->assertJsonPath('data.verified', 1)
        ->assertJsonPath('data.errors', 0);

    $payment->refresh();

    expect(data_get(
        $payment->metadata,
        'late_payment_review.state'
    ))->toBe('verified_for_manual_review');

    expect(data_get(
        $payment->metadata,
        'late_payment_review.verified_by_user_id'
    ))->toBe($admin->id);

    expect(data_get(
        $payment->metadata,
        'late_payment_review.verification_trigger'
    ))->toBe('backoffice_manual');

    expect(data_get(
        $other->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('reported');

    expect($payment->status)->toBe('expired');

    expect($payment->paid_at)->toBeNull();

    expect(
        $payment->charge->fresh()->status
    )->toBe('expired');

    expect(
        $payment->charge->fresh()->paid_at
    )->toBeNull();

    $this->postJson($url, [])
        ->assertUnprocessable();

    \Illuminate\Support\Facades\Http::assertSentCount(1);
});

test('manual late verification rejects financial manipulation and divergent provider evidence', function () {
    manualLateVerificationConfig();

    $payment = lateAdminFixture('reported');

    \Illuminate\Support\Facades\Http::fake([
        'https://frotapro-manual-review.invalid/read' =>
            \Illuminate\Support\Facades\Http::response([
                'payments' => [[
                    'reference' => $payment->reference,
                    'requestId' => 'WRONG-REQUEST',
                    'orderId' => $payment->provider_reference,
                    'amount' => $payment->amount,
                ]],
            ]),
    ]);

    $url = lateAdminUrl(
        '/'.$payment->id.'/verificar'
    );

    $this->actingAs(lateAdminUser())
        ->postJson($url, [
            'amount' => '0.01',
        ])
        ->assertUnprocessable();

    \Illuminate\Support\Facades\Http::assertNothingSent();

    $this->postJson($url, [])
        ->assertOk()
        ->assertJsonPath('data.checked', 1)
        ->assertJsonPath('data.verified', 0)
        ->assertJsonPath('data.unconfirmed', 1);

    expect(data_get(
        $payment->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('reported');

    \Illuminate\Support\Facades\Http::assertSentCount(1);
});

test('manual late verification refuses missing configuration and simulated payments', function () {
    manualLateVerificationConfig();

    $payment = lateAdminFixture('reported');

    \Illuminate\Support\Facades\Http::fake();

    $url = lateAdminUrl(
        '/'.$payment->id.'/verificar'
    );

    config()->set(
        'billing.providers.ifthenpay.backoffice_key',
        ''
    );

    $this->actingAs(lateAdminUser())
        ->postJson($url, [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('provider');

    manualLateVerificationConfig();

    $metadata = $payment->metadata;
    $metadata['mock'] = true;

    $payment->update([
        'metadata' => $metadata,
    ]);

    $this->postJson($url, [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payment');

    expect(data_get(
        $payment->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('reported');

    \Illuminate\Support\Facades\Http::assertNothingSent();
});


function pendingAdvanceAdminFixture(
    bool $withPayment = true
): BillingCharge {
    $payment = lateAdminFixture('reported');
    $charge = $payment->charge;

    $charge->update([
        'status' => 'pending',

        'metadata' => [
            'advance_payment' => true,
            'renewal' => true,
        ],

        'period_start' => now()->addMonthNoOverflow(),
        'period_end' => now()->addMonthsNoOverflow(2),
    ]);

    if ($withPayment) {
        $payment->update([
            'status' => 'pending',
            'provider_reference' => $charge->number,
            'expires_at' => now()->subDay(),
            'metadata' => [
                'mock' => false,
                'sandbox' => false,
            ],
        ]);
    } else {
        // Isolated test fixture only.
        $payment->delete();
    }

    return $charge->fresh();
}

test('pending advance queue and inspection require superadmin', function () {
    manualLateVerificationConfig();

    $charge = pendingAdvanceAdminFixture();

    $url = lateAdminUrl(
        '/antecipacoes/'.$charge->id.'/verificar'
    );

    \Illuminate\Support\Facades\Http::fake();

    $this->getJson(
        lateAdminUrl('/antecipacoes-pendentes')
    )->assertUnauthorized();

    $this->postJson($url, [])
        ->assertUnauthorized();

    $this->actingAs(lateAdminUser(false))
        ->getJson(
            lateAdminUrl('/antecipacoes-pendentes')
        )->assertForbidden();

    $this->postJson($url, [])
        ->assertForbidden();

    \Illuminate\Support\Facades\Http::assertNothingSent();
});

test('pending advance queue includes expired and uncertain advances only', function () {
    $known = pendingAdvanceAdminFixture();
    $uncertain = pendingAdvanceAdminFixture(false);

    $ordinary = lateAdminFixture();

    $ordinary->charge->update([
        'status' => 'pending',
    ]);

    lateAdminFixture();

    $response = $this->actingAs(lateAdminUser())
        ->getJson(
            lateAdminUrl('/antecipacoes-pendentes')
        )
        ->assertOk()
        ->assertJsonPath('meta.total', 2);

    $items = collect(
        $response->json('data')
    )->keyBy('id');

    expect(
        $items[$known->id]['payment_situation']
    )->toBe('expired');

    expect(
        $items[$known->id]['has_reference']
    )->toBeTrue();

    expect(
        $items[$uncertain->id]['payment_situation']
    )->toBe('issuance_review');

    expect(
        $items[$uncertain->id]['has_reference']
    )->toBeFalse();

    expect(
        $items->has($ordinary->billing_charge_id)
    )->toBeFalse();

    expect($known->refresh()->status)
        ->toBe('pending');

    expect($uncertain->refresh()->status)
        ->toBe('pending');
});

test('uncertain advance lookup never releases charge without local payment', function () {
    manualLateVerificationConfig();

    $charge = pendingAdvanceAdminFixture(false);

    $url = lateAdminUrl(
        '/antecipacoes/'.$charge->id.'/verificar'
    );

    \Illuminate\Support\Facades\Http::fake([
        'https://frotapro-manual-review.invalid/read' =>
            \Illuminate\Support\Facades\Http::sequence()
                ->push([
                    'payments' => [],
                ])
                ->push([
                    'payments' => [[
                        'orderId' => $charge->number,
                        'reference' => '123456789',
                        'requestId' => 'RECOVERY-TEST',
                        'amount' => '29.90',
                    ]],
                ]),
    ]);

    $this->actingAs(lateAdminUser())
        ->postJson($url, [])
        ->assertOk()
        ->assertJsonPath(
            'data.outcome',
            'not_found'
        )
        ->assertJsonPath(
            'data.financial_state_changed',
            false
        );

    $this->postJson($url, [])
        ->assertOk()
        ->assertJsonPath(
            'data.outcome',
            'candidate_found'
        )
        ->assertJsonPath(
            'data.financial_state_changed',
            false
        );

    expect($charge->refresh()->status)
        ->toBe('pending');

    expect($charge->paid_at)->toBeNull();
    expect($charge->payments()->count())->toBe(0);

    \Illuminate\Support\Facades\Http::assertSentCount(2);
});

test('advance inspection identifies exact matches divergences and rejects simulations', function () {
    manualLateVerificationConfig();

    $charge = pendingAdvanceAdminFixture();

    $payment = $charge->payments()->firstOrFail();

    $url = lateAdminUrl(
        '/antecipacoes/'.$charge->id.'/verificar'
    );

    $match = [
        'orderId' => $charge->number,
        'reference' => $payment->reference,
        'requestId' => $payment->external_id,
        'amount' => '29.90',
    ];

    \Illuminate\Support\Facades\Http::fake([
        'https://frotapro-manual-review.invalid/read' =>
            \Illuminate\Support\Facades\Http::sequence()
                ->push([
                    'payments' => [
                        array_replace($match, [
                            'amount' => '0.01',
                        ]),
                    ],
                ])
                ->push([
                    'payments' => [$match],
                ])
                ->push([
                    'payments' => [$match, $match],
                ]),
    ]);

    $this->actingAs(lateAdminUser());

    $this->postJson($url, [
        'amount' => '0.01',
    ])->assertUnprocessable();

    \Illuminate\Support\Facades\Http::assertNothingSent();

    $this->postJson($url, [])
        ->assertOk()
        ->assertJsonPath(
            'data.outcome',
            'review'
        );

    $this->postJson($url, [])
        ->assertOk()
        ->assertJsonPath(
            'data.outcome',
            'match_found'
        );

    $this->postJson($url, [])
        ->assertOk()
        ->assertJsonPath(
            'data.outcome',
            'review'
        )
        ->assertJsonPath('data.found', 2);

    $payment->update([
        'metadata' => [
            'mock' => true,
        ],
    ]);

    $this->postJson($url, [])
        ->assertUnprocessable();

    expect($charge->refresh()->status)
        ->toBe('pending');

    expect($payment->refresh()->status)
        ->toBe('pending');

    expect($charge->paid_at)->toBeNull();
    expect($payment->paid_at)->toBeNull();

    \Illuminate\Support\Facades\Http::assertSentCount(3);
});
