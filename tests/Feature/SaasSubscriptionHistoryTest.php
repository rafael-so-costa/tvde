<?php

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use App\Models\UserRole;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SaasPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();

    $this->seed([
        RoleSeeder::class,
        SaasPlanSeeder::class,
    ]);

    $this->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ]);
});

function subscriptionHistoryTenant($test): Tenant
{
    $test->post('/registar', [
        'name' => 'Gestor Subscricao',
        'email' => 'subscricao@frotapro.test',
        'phone' => '+351 910 000 000',
        'password' => 'SenhaTeste123',
        'password_confirmation' => 'SenhaTeste123',
        'company_name' => 'Frota Subscricao Lda',
        'company_nif' => '500123454',
        'company_email' => 'geral@subscricao.test',
        'company_phone' => '+351 210 000 000',
        'terms' => true,
    ])->assertRedirect('/onboarding');

    $tenant = Tenant::query()
        ->where('nif', '500123454')
        ->firstOrFail();

    $tenant->saasSubscription()->firstOrFail()->update([
        'status' => SaasSubscription::STATUS_TRIALING,
        'trial_ends_at' => now()->addDays(14),
        'price_amount' => '29.90',
    ]);

    return $tenant;
}

function subscriptionHistoryCharge(
    Tenant $tenant,
    array $attributes = []
): BillingCharge {
    $uuid = (string) Str::uuid();

    return BillingCharge::query()->create(array_replace([
        'tenant_id' => $tenant->id,
        'source_type' => BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
        'source_id' => $tenant->saasSubscription()->firstOrFail()->id,
        'number' => 'SAAS-'.$uuid,
        'idempotency_key' => 'history-'.$uuid,
        'status' => BillingCharge::STATUS_PAID,
        'subtotal' => '29.90',
        'discount' => '0.00',
        'total' => '29.90',
        'currency' => 'EUR',
        'paid_at' => now(),
    ], $attributes));
}

function subscriptionHistoryPayment(
    BillingCharge $charge,
    array $attributes = []
): BillingPayment {
    return $charge->payments()->create(array_replace([
        'provider' => 'ifthenpay',
        'method' => 'multibanco',
        'status' => BillingPayment::STATUS_PAID,
        'amount' => $charge->total,
        'currency' => $charge->currency,
        'paid_at' => now(),
        'metadata' => [
            'mock' => false,
            'private_marker' => 'DO-NOT-EXPOSE',
        ],
        'external_id' => 'PRIVATE-EXTERNAL-ID',
    ], $attributes));
}

test('subscription history requires authentication', function () {
    $this->getJson('/api/saas/renovacao/historico')
        ->assertUnauthorized();
});

test('subscription history requires a tenant administrator', function () {
    subscriptionHistoryTenant($this);

    UserRole::query()
        ->where('user_id', auth()->id())
        ->delete();

    $this->getJson('/api/saas/renovacao/historico')
        ->assertForbidden();
});

test('subscription history excludes ads, other tenants and private payment metadata', function () {
    $tenant = subscriptionHistoryTenant($this);

    $paid = subscriptionHistoryCharge($tenant, [
        'discount' => '10.00',
        'total' => '19.90',
    ]);

    subscriptionHistoryPayment($paid);

    $mock = subscriptionHistoryCharge($tenant);

    subscriptionHistoryPayment($mock, [
        'metadata' => ['mock' => true],
    ]);

    $free = subscriptionHistoryCharge($tenant, [
        'discount' => '29.90',
        'total' => '0.00',
        'metadata' => [
            'settlement_kind' => 'free_coupon',
        ],
    ]);

    subscriptionHistoryPayment($free, [
        'provider' => 'internal_coupon',
        'method' => 'coupon',
        'metadata' => null,
    ]);

    $pending = subscriptionHistoryCharge($tenant, [
        'status' => 'pending',
        'paid_at' => null,
    ]);

    subscriptionHistoryPayment($pending, [
        'status' => 'pending',
        'paid_at' => null,
        'expires_at' => now()->subDay(),
    ]);

    subscriptionHistoryPayment(
        subscriptionHistoryCharge($tenant, [
            'source_type' => BillingCharge::SOURCE_AD_ORDER,
        ])
    );

    subscriptionHistoryPayment(
        subscriptionHistoryCharge($tenant, [
            'source_id' => (string) Str::uuid(),
        ])
    );

    $other = Tenant::query()->create([
        'nome' => 'Outro tenant',
        'slug' => 'outro-history',
        'ativo' => true,
    ]);

    subscriptionHistoryPayment(
        subscriptionHistoryCharge($tenant, [
            'tenant_id' => $other->id,
        ])
    );

    $response = $this->getJson('/api/saas/renovacao/historico')
        ->assertOk()
        ->assertJsonPath('data.tenant_id', $tenant->id)
        ->assertJsonPath('data.totals.0.settled', '19.90')
        ->assertJsonPath('data.totals.0.discount', '39.90')
        ->assertJsonPath('data.totals.0.pending', '29.90')
        ->assertJsonPath('data.history.total', 4)
        ->assertDontSee('DO-NOT-EXPOSE')
        ->assertDontSee('PRIVATE-EXTERNAL-ID');

    $items = collect(
        $response->json('data.history.items')
    )->keyBy('id');

    expect(
        $items->get($pending->id)['payments'][0]['status']
    )->toBe('expired');

    expect(
        $items->get($free->id)['free_coupon']
    )->toBeTrue();

    expect(
        $items->get($mock->id)['payments'][0]['mock']
    )->toBeTrue();

    expect(
        $pending->payments()->firstOrFail()->status
    )->toBe('pending');
});

test('subscription history validates scope and paginates without changing totals', function () {
    $tenant = subscriptionHistoryTenant($this);

    for ($i = 0; $i < 11; $i++) {
        subscriptionHistoryCharge($tenant, [
            'status' => 'pending',
            'paid_at' => null,
        ]);
    }

    $this->getJson('/api/saas/renovacao/historico?status=pending&page=2')
        ->assertOk()
        ->assertJsonPath('data.history.total', 11)
        ->assertJsonPath('data.history.page', 2)
        ->assertJsonCount(1, 'data.history.items')
        ->assertJsonPath('data.totals.0.pending', '328.90');

    $this->getJson('/api/saas/renovacao/historico?tenant_id=other')
        ->assertUnprocessable();

    $this->getJson('/api/saas/renovacao/historico?status=invalid')
        ->assertUnprocessable();
});


test('subscription documents require authentication and administrator', function () {
    $this->getJson('/api/saas/renovacao/historico/extrato')
        ->assertUnauthorized();

    $tenant = subscriptionHistoryTenant($this);

    UserRole::query()
        ->where('user_id', auth()->id())
        ->delete();

    $this->getJson(
        '/api/saas/renovacao/historico/extrato?expected_tenant='.$tenant->id
    )->assertForbidden();
});

test('subscription statement exports all filtered charges without private metadata or formula injection', function () {
    $tenant = subscriptionHistoryTenant($this);

    for ($i = 0; $i < 11; $i++) {
        subscriptionHistoryCharge($tenant, [
            'description' => '=1+1',
            'status' => 'pending',
            'paid_at' => null,
        ]);
    }

    $paid = subscriptionHistoryCharge($tenant, [
        'description' => 'PAID-EXCLUDED',
    ]);

    subscriptionHistoryPayment($paid);

    $other = Tenant::query()->create([
        'nome' => 'Outro extrato',
        'slug' => 'outro-extrato',
        'ativo' => true,
    ]);

    subscriptionHistoryCharge($tenant, [
        'tenant_id' => $other->id,
        'description' => 'OTHER-TENANT',
        'status' => 'pending',
    ]);

    subscriptionHistoryCharge($tenant, [
        'source_type' => BillingCharge::SOURCE_AD_ORDER,
        'description' => 'ADS-EXCLUDED',
        'status' => 'pending',
    ]);

    $response = $this->get(
        '/api/saas/renovacao/historico/extrato?expected_tenant='
        .$tenant->id.'&status=pending'
    )->assertOk()
        ->assertHeader(
            'Content-Type',
            'text/csv; charset=UTF-8'
        );

    $csv = $response->getContent();

    expect($csv)->toStartWith("\xEF\xBB\xBF");

    expect(
        substr_count($csv, "'=1+1")
    )->toBe(11);

    foreach ([
        'OTHER-TENANT',
        'ADS-EXCLUDED',
        'PAID-EXCLUDED',
        'PRIVATE-EXTERNAL-ID',
    ] as $private) {
        expect($csv)->not->toContain($private);
    }

    $this->getJson(
        '/api/saas/renovacao/historico/extrato?expected_tenant='.$other->id
    )->assertForbidden();

    expect(BillingCharge::count())->toBe(14);
});

test('subscription receipt generates private PDF for confirmed monetary settlement', function () {
    $tenant = subscriptionHistoryTenant($this);

    $charge = subscriptionHistoryCharge($tenant);

    subscriptionHistoryPayment($charge);

    $this->getJson('/api/saas/renovacao/historico')
        ->assertOk()
        ->assertJsonPath(
            'data.history.items.0.receipt_available',
            true
        );

    $response = $this->get(
        '/api/saas/renovacao/historico/'
        .$charge->id
        .'/comprovativo?expected_tenant='
        .$tenant->id
    )->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    expect(
        $response->getContent()
    )->toStartWith('%PDF-');

    expect(
        $response->headers->get('Cache-Control')
    )->toContain('no-store');

    expect($charge->refresh()->status)->toBe('paid');
});

test('subscription receipt cannot be accessed for another tenant or advertising charge', function () {
    $tenant = subscriptionHistoryTenant($this);

    $other = Tenant::query()->create([
        'nome' => 'Outro comprovativo',
        'slug' => 'outro-comprovativo',
        'ativo' => true,
    ]);

    $foreign = subscriptionHistoryCharge($tenant, [
        'tenant_id' => $other->id,
    ]);

    subscriptionHistoryPayment($foreign);

    $ad = subscriptionHistoryCharge($tenant, [
        'source_type' => BillingCharge::SOURCE_AD_ORDER,
    ]);

    subscriptionHistoryPayment($ad);

    foreach ([$foreign, $ad] as $charge) {
        $this->getJson(
            '/api/saas/renovacao/historico/'
            .$charge->id
            .'/comprovativo?expected_tenant='
            .$tenant->id
        )->assertNotFound();
    }
});

test('subscription receipt refuses pending mock sandbox refunded and mismatched records', function () {
    $tenant = subscriptionHistoryTenant($this);

    $cases = [
        [
            ['status' => 'pending', 'paid_at' => null],
            ['status' => 'pending', 'paid_at' => null],
        ],
        [
            [],
            ['metadata' => ['mock' => true]],
        ],
        [
            [],
            ['metadata' => ['sandbox' => true]],
        ],
        [
            ['status' => 'refunded'],
            [],
        ],
        [
            [],
            ['amount' => '0.01'],
        ],
    ];

    foreach ($cases as [$chargeData, $paymentData]) {

        $charge = subscriptionHistoryCharge(
            $tenant,
            $chargeData
        );

        subscriptionHistoryPayment(
            $charge,
            $paymentData
        );

        $this->getJson(
            '/api/saas/renovacao/historico/'
            .$charge->id
            .'/comprovativo?expected_tenant='
            .$tenant->id
        )->assertStatus(409);
    }
});

test('subscription receipt distinguishes a free coupon from monetary settlement', function () {
    $tenant = subscriptionHistoryTenant($this);

    $charge = subscriptionHistoryCharge($tenant, [
        'discount' => '29.90',
        'total' => '0.00',
        'metadata' => [
            'settlement_kind' => 'free_coupon',
        ],
    ]);

    subscriptionHistoryPayment($charge, [
        'provider' => 'internal_coupon',
        'method' => 'coupon',
        'metadata' => [
            'settlement_kind' => 'free_coupon',
        ],
    ]);

    $this->getJson('/api/saas/renovacao/historico')
        ->assertOk()
        ->assertJsonPath(
            'data.history.items.0.receipt_available',
            true
        );

    $response = $this->get(
        '/api/saas/renovacao/historico/'
        .$charge->id
        .'/comprovativo?expected_tenant='
        .$tenant->id
    )->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $text = (new \Smalot\PdfParser\Parser())
        ->parseContent($response->getContent())
        ->getText();

    expect($text)->toContain(
        'Não houve pagamento monetário'
    );
});


test('subscription history classifies advance charges without changing financial records', function () {
    $tenant = subscriptionHistoryTenant($this);

    $charge = subscriptionHistoryCharge($tenant, [
        'status' => 'pending',
        'paid_at' => null,
        'metadata' => [
            'advance_payment' => true,
        ],
    ]);

    $url = '/api/saas/renovacao/historico';

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath(
            'data.history.items.0.advance_payment',
            true
        )
        ->assertJsonPath(
            'data.history.items.0.payment_situation',
            'issuance_review'
        );

    $payment = subscriptionHistoryPayment($charge, [
        'status' => 'pending',
        'paid_at' => null,
        'entity' => '11990',
        'reference' => '123456789',
        'expires_at' => now()->addDay(),
        'metadata' => [
            'mock' => false,
            'sandbox' => false,
        ],
    ]);

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath(
            'data.history.items.0.payment_situation',
            'reference_valid'
        );

    $payment->update([
        'expires_at' => now()->subDay(),
    ]);

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath(
            'data.history.items.0.payment_situation',
            'expired'
        );

    expect(
        $charge->refresh()->status
    )->toBe('pending');

    expect(
        $payment->refresh()->status
    )->toBe('pending');

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(1);
});


function historyCreditRecord(Tenant $tenant, bool $mixed = false): array
{
    $at = now()->startOfSecond();
    $credit = $mixed ? 4998 : 2990;
    $total = $mixed ? 6998 : 2990;
    $amount = $mixed ? '69.98' : '29.90';
    $kind = $mixed ? 'partial_credit' : 'full_credit';

    $source = subscriptionHistoryCharge($tenant, [
        'status' => 'expired',
        'paid_at' => null,
        'subtotal' => '100.00',
        'total' => '100.00',
    ]);

    $origin = subscriptionHistoryPayment($source, [
        'status' => 'expired',
        'paid_at' => null,
    ]);

    $grant = (string) Str::uuid();

    \Illuminate\Support\Facades\DB::table('saas_credit_grants')->insert([
        'id' => $grant,
        'tenant_id' => $tenant->id,
        'billing_charge_id' => $source->id,
        'billing_payment_id' => $origin->id,
        'provider_request_key' => hash('sha256', $grant),
        'amount_cents' => 10000,
        'currency' => 'EUR',
        'granted_by_user_id' => auth()->id(),
        'notes' => 'PRIVATE-GRANT-NOTES',
        'evidence' => '{}',
        'created_at' => $at,
    ]);

    $metadata = [
        'renewal' => true,
        'settlement_kind' => $kind,
        'credit_settlement' => [
            'version' => 1,
            'amount_cents' => $credit,
            'request_id' => (string) Str::uuid(),
        ],
    ];

    if ($mixed) {
        $metadata['credit_settlement'] += [
            'kind' => $kind,
            'external_cents' => 2000,
            'total_cents' => $total,
        ];

        $metadata['credit_issuance'] = [
            'state' => 'settled',
        ];
    }

    $charge = subscriptionHistoryCharge($tenant, [
        'subtotal' => $amount,
        'total' => $amount,
        'metadata' => $metadata,
        'paid_at' => $at,
        'period_start' => $at,
        'period_end' => $at->copy()->addMonth(),
    ]);

    $payment = subscriptionHistoryPayment($charge, [
        'provider' => $mixed ? 'ifthenpay' : 'internal_credit',
        'method' => $mixed ? 'multibanco' : 'credit',
        'amount' => $mixed ? '20.00' : $amount,
        'paid_at' => $at,
        'external_id' => $mixed ? 'PRIVATE-MIXED-REQUEST' : null,
        'provider_reference' => $mixed ? $charge->number : null,
        'reference' => $mixed ? '123456789' : null,
        'entity' => null,

        'metadata' => $mixed ? [
            'payment_kind' => 'partial_credit_external',
            'mock' => false,
            'sandbox' => false,
            'order_id' => $charge->number,
            'request_id' => 'PRIVATE-MIXED-REQUEST',

            'ifthenpay_reconciliation' => [
                'source' => 'ifthenpay_reconciliation',
                'order_id' => $charge->number,
                'request_id' => 'PRIVATE-MIXED-REQUEST',
                'reference' => '123456789',
                'entity' => null,
                'provider_entity' => 'MB',
                'amount' => '20.00',
                'payment_datetime' => $at->format('d-m-Y H:i:s'),
            ],

            'mixed_recovery' => [
                'source' => 'backoffice_mixed_missing_reference',
                'provider_entity' => 'MB',
                'verified_by_user_id' => auth()->id(),
            ],
        ] : [
            'settlement_kind' => 'full_credit',
            'credit_amount_cents' => $credit,
            'mock' => false,
            'sandbox' => false,
        ],
    ]);

    $allocation = (string) Str::uuid();

    \Illuminate\Support\Facades\DB::table('saas_credit_allocations')->insert([
        'id' => $allocation,
        'tenant_id' => $tenant->id,
        'credit_grant_id' => $grant,
        'billing_charge_id' => $charge->id,
        'amount_cents' => $credit,
        'state' => 'consumed',
        'reserved_at' => $at,
        'consumed_at' => $at,
    ]);

    return [$charge, $payment, $allocation];
}

function historyCreditReceiptUrl(
    Tenant $tenant,
    BillingCharge $charge
): string {
    return '/api/saas/renovacao/historico/'
        .$charge->id
        .'/comprovativo?expected_tenant='
        .$tenant->id;
}

test('credit history and PDF separate full credit from monetary payment while flags are disabled', function () {
    $tenant = subscriptionHistoryTenant($this);

    config()->set('billing.credits.enabled', false);
    config()->set('billing.credits.spending_enabled', false);

    [$charge, $payment, $allocation] = historyCreditRecord($tenant);

    $data = $this->getJson('/api/saas/renovacao/historico')
        ->assertOk()
        ->assertJsonPath('data.totals.0.settled', '29.90')
        ->assertJsonPath('data.totals.0.credit_used', '29.90')
        ->assertJsonPath('data.totals.0.external_paid', '0.00')
        ->assertDontSee('PRIVATE-GRANT-NOTES')
        ->json('data.history.items');

    $item = collect($data)->firstWhere('id', $charge->id);

    expect($item['receipt_available'])->toBeTrue();

    expect($item['settlement'])->toBe([
        'kind' => 'full_credit',
        'credit_cents' => 2990,
        'external_cents' => 0,
    ]);

    $response = $this->get(historyCreditReceiptUrl($tenant, $charge))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $text = (new \Smalot\PdfParser\Parser())
        ->parseContent($response->getContent())
        ->getText();

    expect($text)->toContain(
        'Crédito comercial integral',
        'Não houve pagamento monetário',
        '0.00 EUR'
    );

    expect($payment->refresh()->status)->toBe('paid');

    expect(
        \Illuminate\Support\Facades\DB::table('saas_credit_allocations')
            ->where('id', $allocation)
            ->value('state')
    )->toBe('consumed');

    Http::assertNothingSent();
});

test('mixed receipt and CSV expose only the residual cash and retain nominal total', function () {
    $tenant = subscriptionHistoryTenant($this);

    [$charge] = historyCreditRecord($tenant, true);

    subscriptionHistoryPayment(
        subscriptionHistoryCharge($tenant)
    );

    $data = $this->getJson('/api/saas/renovacao/historico?status=paid')
        ->assertOk()
        ->assertJsonPath('data.totals.0.settled', '99.88')
        ->assertJsonPath('data.totals.0.credit_used', '49.98')
        ->assertJsonPath('data.totals.0.external_paid', '49.90')
        ->assertJsonPath('data.totals.0.unverified_count', 0)
        ->assertDontSee('PRIVATE-MIXED-REQUEST')
        ->json('data.history.items');

    $item = collect($data)->firstWhere('id', $charge->id);

    expect($item['settlement'])->toBe([
        'kind' => 'partial_credit',
        'credit_cents' => 4998,
        'external_cents' => 2000,
    ]);

    expect($item['payments'][0]['entity'])->toBeNull();

    $csv = $this->get(
        '/api/saas/renovacao/historico/extrato?expected_tenant='
        .$tenant->id
        .'&status=paid'
    )->assertOk()->getContent();

    $lines = preg_split('/\r?\n/', trim(substr($csv, 3)));

    $header = str_getcsv(
        array_shift($lines),
        ';',
        '"',
        ''
    );

    $rows = array_map(
        fn ($line) => array_combine(
            $header,
            str_getcsv($line, ';', '"', '')
        ),
        $lines
    );

    $row = collect($rows)->firstWhere(
        'Cobrança',
        $charge->number
    );

    expect($row['Total'])->toBe('69.98');
    expect($row['Crédito utilizado'])->toBe('49.98');
    expect($row['Pagamento monetário nesta cobrança'])->toBe('20.00');

    expect($csv)->not->toContain(
        'PRIVATE-GRANT-NOTES',
        'PRIVATE-MIXED-REQUEST'
    );

    $response = $this->get(
        historyCreditReceiptUrl($tenant, $charge)
    )->assertOk();

    $text = (new \Smalot\PdfParser\Parser())
        ->parseContent($response->getContent())
        ->getText();

    expect($text)->toContain(
        'Liquidação mista',
        '49.98 EUR',
        '20.00 EUR',
        '69.98 EUR',
        'Documento não fiscal'
    );

    Http::assertNothingSent();
});

test('credit receipt fails closed for unconsumed missing or foreign ledger entries and inconsistent residual', function () {
    $tenant = subscriptionHistoryTenant($this);

    [$charge, $payment, $allocation] = historyCreditRecord($tenant, true);

    $db = \Illuminate\Support\Facades\DB::table('saas_credit_allocations')
        ->where('id', $allocation);

    $db->update([
        'state' => 'reserved',
        'consumed_at' => null,
    ]);

    $url = historyCreditReceiptUrl($tenant, $charge);

    $this->getJson($url)->assertStatus(409);

    $db->update([
        'state' => 'consumed',
        'consumed_at' => $charge->paid_at,
    ]);

    $payment->update(['amount' => '20.01']);

    $this->getJson($url)->assertStatus(409);

    $payment->update(['amount' => '20.00']);

    $other = Tenant::query()->create([
        'nome' => 'Outro crédito',
        'slug' => 'history-other-credit',
        'ativo' => true,
    ]);

    $db->update(['tenant_id' => $other->id]);

    $this->getJson($url)->assertStatus(409);

    $db->delete();

    $this->getJson($url)->assertStatus(409);

    $data = $this->getJson('/api/saas/renovacao/historico')
        ->assertOk()
        ->assertJsonPath('data.totals.0.credit_used', '0.00')
        ->assertJsonPath('data.totals.0.external_paid', '0.00')
        ->assertJsonPath('data.totals.0.unverified_count', 1)
        ->json('data.history.items');

    $item = collect($data)->firstWhere('id', $charge->id);

    expect($item['settlement'])->toBeNull();
    expect($item['receipt_available'])->toBeFalse();

    Http::assertNothingSent();
});

test('sandbox and malformed credit markers never become verified monetary totals', function () {
    $tenant = subscriptionHistoryTenant($this);

    $sandbox = subscriptionHistoryCharge($tenant);

    subscriptionHistoryPayment($sandbox, [
        'metadata' => ['sandbox' => true],
    ]);

    $malformed = subscriptionHistoryCharge($tenant, [
        'metadata' => [
            'credit_settlement' => [
                'version' => 1,
            ],
        ],
    ]);

    subscriptionHistoryPayment($malformed);

    $this->getJson('/api/saas/renovacao/historico')
        ->assertOk()
        ->assertJsonPath('data.totals.0.settled', '29.90')
        ->assertJsonPath('data.totals.0.credit_used', '0.00')
        ->assertJsonPath('data.totals.0.external_paid', '0.00')
        ->assertJsonPath('data.totals.0.unverified_count', 1);

    foreach ([$sandbox, $malformed] as $charge) {
        $this->getJson(
            historyCreditReceiptUrl($tenant, $charge)
        )->assertStatus(409);
    }

    Http::assertNothingSent();
});
