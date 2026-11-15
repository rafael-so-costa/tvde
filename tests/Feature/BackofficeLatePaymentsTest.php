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
        'resolution_type' => 'external_refund_declared',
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
                'resolution_type' => 'external_refund_declared',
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