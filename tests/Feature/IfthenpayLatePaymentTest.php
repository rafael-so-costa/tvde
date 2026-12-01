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


test('callback rejects oversized and malformed monetary amounts without writes', function () {
    [$charge, $payment] = lateTestFixture();
    $before = $payment->refresh()->getAttributes();
    $chargeBefore = $charge->refresh()->getAttributes();

    foreach ([
        '999999999999999999999999999999',
        '10000000000.00',
        '29.900',
        '2.99e1',
        '-29.90',
        '0.00',
    ] as $amount) {
        $this->get(
            lateTestUrl(['amount' => $amount])
        )->assertStatus(400);
    }

    expect($payment->refresh()->getAttributes())
        ->toEqual($before);

    expect($charge->refresh()->getAttributes())
        ->toEqual($chargeBefore);

    $this->get(
        lateTestUrl(['amount' => '29,90'])
    )->assertOk();

    Http::assertNothingSent();
});

test('callback rejects malformed identity and oversized evidence before recording payment', function () {
    [$charge, $payment] = lateTestFixture();
    $before = $payment->refresh()->getAttributes();
    $chargeBefore = $charge->refresh()->getAttributes();

    foreach ([
        ['entity' => 'x11990'],
        ['reference' => '123-456-789'],
        ['requestId' => str_repeat('x', 256)],
        ['orderId' => str_repeat('x', 256)],
        ['payment_datetime' => str_repeat('x', 101)],
    ] as $override) {
        $this->get(lateTestUrl($override))
            ->assertStatus(400);
    }

    expect($payment->refresh()->getAttributes())
        ->toEqual($before);

    expect($charge->refresh()->getAttributes())
        ->toEqual($chargeBefore);

    $this->get(lateTestUrl())->assertOk();

    Http::assertNothingSent();
});

test('callback refuses ambiguous provider identity without selecting the latest payment', function () {
    [$charge, $payment] = lateTestFixture();

    // Create an inconsistent historical fixture.
    // Copy only writable fields, not generated columns.

    $other = BillingPayment::create(
        $payment->only($payment->getFillable())
    );

    $before = $payment->refresh()->getAttributes();
    $otherBefore = $other->refresh()->getAttributes();
    $chargeBefore = $charge->refresh()->getAttributes();

    $this->get(lateTestUrl())->assertStatus(400);

    expect($payment->refresh()->getAttributes())
        ->toEqual($before);

    expect($other->refresh()->getAttributes())
        ->toEqual($otherBefore);

    expect($charge->refresh()->getAttributes())
        ->toEqual($chargeBefore);

    expect(BillingPayment::count())->toBe(2);

    Http::assertNothingSent();
});

test('late callback rejects stale locked identity and preserves idempotent review', function () {
    [$charge, $payment] = lateTestFixture();
    $snapshot = $payment->fresh()->load('charge');
    $evidence = [
        'order_id' => $snapshot->provider_reference,
        'request_id' => $snapshot->external_id,
        'entity' => $snapshot->entity,
        'reference' => $snapshot->reference,
        'amount' => (string) $snapshot->amount,
        'payment_datetime' => '15-11-2026 18:00:00',
    ];

    $payment->update(['entity' => '11991']);

    $before = $payment->refresh()->getAttributes();
    $chargeBefore = $charge->refresh()->getAttributes();

    $late = app(IfthenpayLatePaymentService::class);

    expect(fn () => $late->recordCallback($snapshot, $evidence))
        ->toThrow(\Illuminate\Validation\ValidationException::class);

    expect($payment->refresh()->getAttributes())->toEqual($before);
    expect($charge->refresh()->getAttributes())->toEqual($chargeBefore);

    $this->get(lateTestUrl(['entity' => '11991']))->assertOk();

    $reported = $payment->refresh()->getAttributes();

    $this->travel(5)->minutes();

    $this->get(lateTestUrl(['entity' => '11991']))->assertOk();

    expect($payment->refresh()->getAttributes())->toEqual($reported);
    expect($charge->refresh()->getAttributes())->toEqual($chargeBefore);

    Http::assertNothingSent();
});

test('late reconciliation refuses changed identity during provider lookup in both modes', function () {
    [$charge, $payment] = lateTestFixture();

    $this->get(lateTestUrl())->assertOk();

    $chargeBefore = $charge->refresh()->getAttributes();
    $nextEntity = '11991';

    Http::fake(function () use ($payment, &$nextEntity) {
        $current = $payment->fresh();

        $row = [
            'reference' => $current->reference,
            'requestId' => $current->external_id,
            'orderId' => $current->provider_reference,
            'amount' => (string) $current->amount,
            'entity' => $current->entity,
        ];

        // Simulate a change between lookup and lock.

        $current->update(['entity' => $nextEntity]);

        return Http::response(['payments' => [$row]]);
    });

    $late = app(IfthenpayLatePaymentService::class);

    foreach ([null, $payment->id] as $id) {

        $result = $late->reconcile(null, $id);

        expect($result)->toMatchArray([
            'checked' => 1,
            'verified' => 0,
            'unconfirmed' => 1,
            'errors' => 0,
        ]);

        expect($payment->refresh()->entity)->toBe($nextEntity);

        expect(data_get(
            $payment->metadata,
            'late_payment_review.state'
        ))->toBe('reported');

        expect($payment->paid_at)->toBeNull();

        expect($charge->refresh()->getAttributes())
            ->toEqual($chargeBefore);

        $nextEntity = '11992';
    }

    Http::assertSentCount(2);
});

test('late reconciliation rejects ambiguous and incompatible provider rows without financial changes', function () {
    [$charge, $payment] = lateTestFixture();

    $this->get(lateTestUrl())->assertOk();

    $before = $payment->refresh()->getAttributes();
    $chargeBefore = $charge->refresh()->getAttributes();

    $row = [
        'reference' => $payment->reference,
        'requestId' => $payment->external_id,
        'orderId' => $payment->provider_reference,
        'amount' => (string) $payment->amount,
        'entity' => $payment->entity,
    ];

    Http::fake([
        config('billing.providers.ifthenpay.reconciliation_url') =>
            Http::sequence()
                ->push(['payments' => [$row, $row]])
                ->push([
                    'payments' => [
                        array_replace($row, ['status' => 'pending']),
                    ],
                ])
                ->push([
                    'payments' => [
                        array_replace($row, ['entity' => '99999']),
                    ],
                ])
                ->push([
                    'payments' => [
                        array_replace($row, ['amount' => '29.900']),
                    ],
                ])
                ->push(['payments' => [$row]]),
    ]);

    $late = app(IfthenpayLatePaymentService::class);

    foreach (range(1, 4) as $i) {

        expect($late->reconcile()['unconfirmed'])->toBe(1);

        expect($payment->refresh()->getAttributes())
            ->toEqual($before);

        expect($charge->refresh()->getAttributes())
            ->toEqual($chargeBefore);
    }

    expect($late->reconcile()['verified'])->toBe(1);

    expect(data_get(
        $payment->refresh()->metadata,
        'late_payment_review.state'
    ))->toBe('verified_for_manual_review');

    expect($payment->paid_at)->toBeNull();

    expect($charge->refresh()->getAttributes())
        ->toEqual($chargeBefore);

    Http::assertSentCount(5);
});

test('automatic late reconciliation refuses simulated receipts before HTTP', function () {
    [$charge, $payment] = lateTestFixture();

    $this->get(lateTestUrl())->assertOk();

    $metadata = $payment->refresh()->metadata;
    $metadata['mock'] = true;

    $payment->update(['metadata' => $metadata]);

    $before = $payment->refresh()->getAttributes();
    $chargeBefore = $charge->refresh()->getAttributes();

    $result = app(
        IfthenpayLatePaymentService::class
    )->reconcile();

    expect($result['verified'])->toBe(0);
    expect($result['errors'])->toBe(1);

    expect($payment->refresh()->getAttributes())
        ->toEqual($before);

    expect($charge->refresh()->getAttributes())
        ->toEqual($chargeBefore);

    Http::assertNothingSent();
});
