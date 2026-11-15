<?php

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Services\Billing\IfthenpayLatePaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set(
        'billing.providers.ifthenpay.callback_key',
        'late-callback-test-key'
    );

    config()->set(
        'billing.providers.ifthenpay.backoffice_key',
        'late-backoffice-test-key'
    );

    config()->set(
        'billing.providers.ifthenpay.reconciliation_url',
        'https://frotapro-late-test.invalid/read'
    );

    Http::preventStrayRequests();
});

function lateTestFixture(): array
{
    $charge = BillingCharge::create([
        'tenant_id' => null,
        'source_type' =>
            BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
        'source_id' => (string) Str::uuid(),
        'number' => 'SAAS-LATE-TEST',
        'status' => BillingCharge::STATUS_EXPIRED,
        'description' => 'Renovação expirada',
        'subtotal' => '29.90',
        'discount' => '0.00',
        'total' => '29.90',
        'currency' => 'EUR',
        'period_start' => now()->subMonth(),
        'period_end' => now()->subDay(),
        'idempotency_key' => 'late-' . Str::uuid(),
        'metadata' => [
            'renewal' => true,
        ],
    ]);

    $payment = BillingPayment::create([
        'billing_charge_id' => $charge->id,
        'provider' => 'ifthenpay',
        'method' => BillingPayment::METHOD_MULTIBANCO,
        'status' => BillingPayment::STATUS_EXPIRED,
        'amount' => '29.90',
        'currency' => 'EUR',
        'external_id' => 'LATE-REQUEST-001',
        'provider_reference' => 'LATE-ORDER-001',
        'entity' => '11990',
        'reference' => '123456789',
        'expires_at' => now()->subDay(),
        'metadata' => [
            'mock' => false,
        ],
    ]);

    return [$charge, $payment];
}

function lateTestUrl(array $overrides = []): string
{
    return '/api/payments/ifthenpay/callback?' .
        http_build_query(array_merge([
            'key' => 'late-callback-test-key',
            'orderId' => 'LATE-ORDER-001',
            'amount' => '29.90',
            'requestId' => 'LATE-REQUEST-001',
            'entity' => '11990',
            'reference' => '123456789',
            'payment_datetime' => '15-11-2026 18:00:00',
        ], $overrides));
}

test('5c2i callback tardio regista evidencia sem ativar', function () {
    [$charge, $payment] = lateTestFixture();

    $this->get(lateTestUrl())
        ->assertOk()
        ->assertSeeText('OK');

    $payment->refresh();
    $charge->refresh();

    expect($payment->status)
        ->toBe(BillingPayment::STATUS_EXPIRED);

    expect($charge->status)
        ->toBe(BillingCharge::STATUS_EXPIRED);

    expect(data_get(
        $payment->metadata,
        'late_payment_review.state'
    ))->toBe('reported');

    expect($payment->paid_at)->toBeNull();
    expect($charge->paid_at)->toBeNull();
});

test('5c2i callback tardio repetido e idempotente', function () {
    [, $payment] = lateTestFixture();

    $this->get(lateTestUrl())->assertOk();

    $first = data_get(
        $payment->fresh()->metadata,
        'late_payment_review.reported_at'
    );

    $this->travel(5)->minutes();

    $this->get(lateTestUrl())->assertOk();

    expect(data_get(
        $payment->fresh()->metadata,
        'late_payment_review.reported_at'
    ))->toBe($first);

    expect(BillingPayment::count())->toBe(1);
    expect(BillingCharge::count())->toBe(1);
});

test('5c2i callback com chave invalida nao regista pagamento', function () {
    [, $payment] = lateTestFixture();

    $this->get(lateTestUrl([
        'key' => 'chave-invalida',
    ]))->assertStatus(400);

    expect(data_get(
        $payment->fresh()->metadata,
        'late_payment_review'
    ))->toBeNull();
});

test('5c2i callback com valor adulterado e rejeitado', function () {
    [, $payment] = lateTestFixture();

    $this->get(lateTestUrl([
        'amount' => '0.01',
    ]))->assertStatus(400);

    expect(data_get(
        $payment->fresh()->metadata,
        'late_payment_review'
    ))->toBeNull();
});

test('5c2i confirmacao externa sinaliza revisao sem desbloquear', function () {
    [$charge, $payment] = lateTestFixture();

    $this->get(lateTestUrl())->assertOk();

    Http::fake([
        'https://frotapro-late-test.invalid/read' =>
            Http::response([
                'payments' => [[
                    'reference' => '123456789',
                    'requestId' => 'LATE-REQUEST-001',
                    'orderId' => 'LATE-ORDER-001',
                    'amount' => '29.90',
                ]],
            ], 200),
    ]);

    $result = app(
        IfthenpayLatePaymentService::class
    )->reconcile();

    expect($result['verified'])->toBe(1);

    expect(data_get(
        $payment->fresh()->metadata,
        'late_payment_review.state'
    ))->toBe('verified_for_manual_review');

    expect($payment->fresh()->status)
        ->toBe(BillingPayment::STATUS_EXPIRED);

    expect($charge->fresh()->status)
        ->toBe(BillingCharge::STATUS_EXPIRED);

    $repeat = app(
        IfthenpayLatePaymentService::class
    )->reconcile();

    expect($repeat['checked'])->toBe(0);

    Http::assertSentCount(1);
});

test('5c2i pagamento externo divergente nao e confirmado', function () {
    [, $payment] = lateTestFixture();

    $this->get(lateTestUrl())->assertOk();

    Http::fake([
        'https://frotapro-late-test.invalid/read' =>
            Http::response([
                'payments' => [[
                    'reference' => '123456789',
                    'requestId' => 'OUTRO-REQUEST',
                    'orderId' => 'LATE-ORDER-001',
                    'amount' => '29.90',
                ]],
            ], 200),
    ]);

    $result = app(
        IfthenpayLatePaymentService::class
    )->reconcile();

    expect($result['verified'])->toBe(0);
    expect($result['unconfirmed'])->toBe(1);

    expect(data_get(
        $payment->fresh()->metadata,
        'late_payment_review.state'
    ))->toBe('reported');
});