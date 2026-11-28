<?php

declare(strict_types=1);

use App\Models\Role;
use App\Models\SaasCoupon;
use App\Models\SaasCouponRedemption;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RoleSeeder::class);
    $this->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ]);
});

function couponBackofficeLogin($test, bool $superAdmin = true): void
{
    $user = User::factory()->create([
        'email' => Str::lower((string) Str::uuid()).'@frotapro.test',
        'password' => Hash::make('SenhaTeste123!'),
        'ativo' => true,
    ]);
    if ($superAdmin) {
        $role = Role::query()->where('codigo', 'super_admin')->firstOrFail();
        UserRole::create(['user_id' => $user->id, 'role_id' => $role->id, 'tenant_id' => null]);
    }
    $test->postJson('/login', ['email' => $user->email, 'password' => 'SenhaTeste123!'])->assertOk();
}

function couponBackofficePayload(array $overrides = []): array
{
    return array_merge([
        'code' => 'PROMO10', 'name' => 'Campanha de teste',
        'description' => 'Desconto inicial',
        'discount_type' => SaasCoupon::TYPE_PERCENTAGE,
        'discount_value' => '10.00',
        'applies_to' => SaasCoupon::SCOPE_BOTH,
        'enabled' => false, 'first_payment_only' => true,
        'min_subtotal' => '10.00',
        'max_redemptions' => 100, 'max_per_customer' => 1,
        'starts_at' => null, 'expires_at' => null,
    ], $overrides);
}

function couponBackofficeCreate(): SaasCoupon
{
    return SaasCoupon::create(couponBackofficePayload([
        'code' => 'EXISTING'.strtoupper(substr((string) Str::uuid(), 0, 6)),
    ]));
}

test('cupoes recusam visitantes nao autenticados', function (): void {
    $this->getJson('/api/backoffice/cupoes')->assertUnauthorized();
});

test('cupoes recusam utilizador normal', function (): void {
    couponBackofficeLogin($this, false);
    $this->getJson('/api/backoffice/cupoes')->assertForbidden();
});

test('gestao permite listar apenas para super admin', function (): void {
    couponBackofficeCreate();
    couponBackofficeLogin($this);
    config(['billing.coupons.enabled' => false]);

    $this->getJson('/api/backoffice/cupoes')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('module_enabled', false);

    config(['billing.coupons.enabled' => true]);

    $this->getJson('/api/backoffice/cupoes')->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('module_enabled', true);
});

test('super admin cria cupao inicialmente desativado', function (): void {
    couponBackofficeLogin($this);
    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload([
        'enabled' => false, 'code' => 'novo10',
    ]))->assertCreated()->assertJsonPath('data.code', 'NOVO10')
        ->assertJsonPath('data.enabled', false);
    expect(SaasCoupon::query()->count())->toBe(1);
});

test('codigo repetido e normalizado e recusado', function (): void {
    couponBackofficeLogin($this);
    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload())->assertCreated();
    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload([
        'code' => 'promo10',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['code']);
});

test('cupao rejeita percentagem acima de cem', function (): void {
    couponBackofficeLogin($this);
    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload([
        'discount_value' => '100.01',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['discount_value']);
});

test('cupao rejeita codigo e ambito invalidos', function (): void {
    couponBackofficeLogin($this);
    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload([
        'code' => 'BAD CODE', 'applies_to' => 'tenant_any',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['code', 'applies_to']);
});

test('cupao rejeita validade invertida', function (): void {
    couponBackofficeLogin($this);
    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload([
        'starts_at' => '2026-12-01T00:00:00Z',
        'expires_at' => '2026-11-01T00:00:00Z',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['expires_at']);
});

test('super admin altera nome sem apagar cupao', function (): void {
    $coupon = couponBackofficeCreate();
    couponBackofficeLogin($this);
    $this->patchJson("/api/backoffice/cupoes/{$coupon->id}", [
        'name' => 'Campanha atualizada',
    ])->assertOk()->assertJsonPath('data.name', 'Campanha atualizada');
});

test('historico nao pode ser consultado por utilizador normal', function (): void {
    $coupon = couponBackofficeCreate();
    couponBackofficeLogin($this, false);
    $this->getJson("/api/backoffice/cupoes/{$coupon->id}/historico")->assertForbidden();
});

test('termos financeiros ficam imutaveis depois da primeira utilizacao', function (): void {
    $coupon = couponBackofficeCreate();
    SaasCouponRedemption::create([
        'saas_coupon_id' => $coupon->id,
        'customer_type' => 'tenant', 'customer_id' => (string) Str::uuid(),
        'source_type' => SaasCoupon::SCOPE_SAAS, 'source_id' => (string) Str::uuid(),
        'status' => SaasCouponRedemption::STATUS_REDEEMED,
        'subtotal_amount' => '50.00', 'discount_amount' => '5.00',
        'currency' => 'EUR', 'idempotency_key' => hash('sha256', (string) Str::uuid()),
        'reserved_until' => now()->addMinutes(10), 'redeemed_at' => now(),
    ]);
    couponBackofficeLogin($this);
    $this->patchJson("/api/backoffice/cupoes/{$coupon->id}", [
        'discount_value' => '20.00',
    ])->assertUnprocessable()->assertJsonValidationErrors(['discount_value']);
    $this->getJson("/api/backoffice/cupoes/{$coupon->id}/historico")->assertOk()
        ->assertJsonPath('meta.total', 1);
});

test('cupao sem historico pode atualizar limite', function (): void {
    $coupon = couponBackofficeCreate();
    couponBackofficeLogin($this);
    $this->patchJson("/api/backoffice/cupoes/{$coupon->id}", [
        'max_redemptions' => 2,
    ])->assertOk()->assertJsonPath('data.max_redemptions', 2);
});

test('cupao apresenta apenas campos administrativos permitidos', function (): void {
    $coupon = couponBackofficeCreate();
    couponBackofficeLogin($this);
    $this->getJson("/api/backoffice/cupoes/{$coupon->id}")
        ->assertOk()->assertJsonPath('data.code', $coupon->code)
        ->assertJsonMissingPath('data.metadata');
});

test('nao existe endpoint para remover cupao e historico', function (): void {
    $coupon = couponBackofficeCreate();
    couponBackofficeLogin($this);
    $this->deleteJson("/api/backoffice/cupoes/{$coupon->id}")
        ->assertStatus(405);
    expect(SaasCoupon::query()->whereKey($coupon->id)->exists())->toBeTrue();
});

test('r31b aceita cupao integral de utilizacao unica', function (): void {
    couponBackofficeLogin($this);

    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload([
        'code' => 'FREE100',
        'discount_type' => SaasCoupon::TYPE_PERCENTAGE,
        'discount_value' => '100.00',
        'applies_to' => SaasCoupon::SCOPE_SAAS,
        'max_redemptions' => 1,
        'max_per_customer' => 1,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.discount_value', '100.00')
        ->assertJsonPath('data.max_redemptions', 1)
        ->assertJsonPath('data.max_per_customer', 1);

    expect(SaasCoupon::query()->count())->toBe(1);
});

test('r31b rejeita limites inseguros de cupao integral', function (
    ?int $global,
    ?int $customer,
    string $field
): void {
    couponBackofficeLogin($this);

    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload([
        'code' => 'FREE100',
        'discount_type' => SaasCoupon::TYPE_PERCENTAGE,
        'discount_value' => '100.00',
        'applies_to' => SaasCoupon::SCOPE_SAAS,
        'max_redemptions' => $global,
        'max_per_customer' => $customer,
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect(SaasCoupon::query()->count())->toBe(0);

})->with([
    'global ilimitado' => [null, 1, 'max_redemptions'],
    'global multiplo' => [2, 1, 'max_redemptions'],
    'cliente ilimitado' => [1, null, 'max_per_customer'],
    'cliente multiplo' => [1, 2, 'max_per_customer'],
]);

test('r31b impede aumentar limites de cupao integral existente', function (): void {
    couponBackofficeLogin($this);

    $coupon = SaasCoupon::create(couponBackofficePayload([
        'code' => 'FREE100',
        'discount_value' => '100.00',
        'applies_to' => SaasCoupon::SCOPE_SAAS,
        'max_redemptions' => 1,
        'max_per_customer' => 1,
    ]));

    $this->patchJson("/api/backoffice/cupoes/{$coupon->id}", [
        'max_redemptions' => 2,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['max_redemptions']);

    $this->patchJson("/api/backoffice/cupoes/{$coupon->id}", [
        'max_per_customer' => null,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['max_per_customer']);

    $coupon->refresh();

    expect($coupon->max_redemptions)->toBe(1);
    expect($coupon->max_per_customer)->toBe(1);
});

test('r31b conversao para desconto integral exige limites seguros', function (): void {
    couponBackofficeLogin($this);

    $coupon = couponBackofficeCreate();

    $this->patchJson("/api/backoffice/cupoes/{$coupon->id}", [
        'discount_value' => '100.00',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['max_redemptions']);

    expect((string) $coupon->fresh()->discount_value)->toBe('10.00');

    $this->patchJson("/api/backoffice/cupoes/{$coupon->id}", [
        'discount_value' => '100.00',
        'max_redemptions' => 1,
        'max_per_customer' => 1,
    ])
        ->assertOk()
        ->assertJsonPath('data.discount_value', '100.00')
        ->assertJsonPath('data.max_redemptions', 1)
        ->assertJsonPath('data.max_per_customer', 1);
});

test('r31b permite corrigir cupao integral legado sem historico', function (): void {
    couponBackofficeLogin($this);

    $coupon = SaasCoupon::create(couponBackofficePayload([
        'code' => 'LEGACY100',
        'discount_value' => '100.00',
        'max_redemptions' => null,
        'max_per_customer' => null,
    ]));

    $this->patchJson("/api/backoffice/cupoes/{$coupon->id}", [
        'max_redemptions' => 1,
        'max_per_customer' => 1,
    ])
        ->assertOk()
        ->assertJsonPath('data.max_redemptions', 1)
        ->assertJsonPath('data.max_per_customer', 1);
});

test('r31b preserva campanhas percentuais inferiores a cem', function (): void {
    couponBackofficeLogin($this);

    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload([
        'code' => 'PROMO99',
        'discount_value' => '99.00',
        'max_redemptions' => 100,
        'max_per_customer' => 5,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.discount_value', '99.00')
        ->assertJsonPath('data.max_redemptions', 100)
        ->assertJsonPath('data.max_per_customer', 5);
});

test('r31b preserva configuracao administrativa de desconto fixo', function (): void {
    couponBackofficeLogin($this);

    $this->postJson('/api/backoffice/cupoes', couponBackofficePayload([
        'code' => 'FIXO10',
        'discount_type' => SaasCoupon::TYPE_FIXED,
        'discount_value' => '10.00',
        'max_redemptions' => 100,
        'max_per_customer' => 2,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.discount_type', SaasCoupon::TYPE_FIXED)
        ->assertJsonPath('data.max_redemptions', 100);
});

function r32bAdminConsumedCoupon(
    string $discount,
    ?string $kind = null
): SaasCoupon {
    $coupon = SaasCoupon::create(couponBackofficePayload([
        'code' => 'R32BFIXED',
        'discount_type' => SaasCoupon::TYPE_FIXED,
        'discount_value' => $discount,
        'applies_to' => SaasCoupon::SCOPE_SAAS,
        'max_redemptions' => 1,
        'max_per_customer' => 1,
        'enabled' => true,
    ]));

    SaasCouponRedemption::create([
        'saas_coupon_id' => $coupon->id,
        'customer_type' => 'tenant',
        'customer_id' => (string) Str::uuid(),
        'source_type' => SaasCoupon::SCOPE_SAAS,
        'source_id' => (string) Str::uuid(),
        'status' => SaasCouponRedemption::STATUS_REDEEMED,
        'subtotal_amount' => '50.00',
        'discount_amount' => $discount,
        'currency' => 'EUR',
        'idempotency_key' => hash('sha256', (string) Str::uuid()),
        'reserved_until' => now()->addMinutes(10),
        'redeemed_at' => now(),
        'metadata' => [
            'settlement_kind' => $kind,
            'internal_test_value' => 'must-not-be-exposed',
        ],
    ]);

    return $coupon;
}

test('r32b cupao fixo integral consumido mantem limites permanentes', function (
    ?string $kind
): void {
    couponBackofficeLogin($this);

    $coupon = r32bAdminConsumedCoupon('50.00', $kind);

    $url = "/api/backoffice/cupoes/{$coupon->id}";

    foreach (['max_redemptions', 'max_per_customer'] as $field) {
        foreach ([2, null] as $value) {

            $this->patchJson($url, [
                $field => $value,
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field]);
        }
    }

    $coupon->refresh();

    expect($coupon->max_redemptions)->toBe(1);
    expect($coupon->max_per_customer)->toBe(1);

    $this->patchJson($url, [
        'name' => 'Campanha encerrada',
        'description' => 'Cupao utilizado',
        'enabled' => false,
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Campanha encerrada')
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.max_redemptions', 1)
        ->assertJsonPath('data.max_per_customer', 1);

    $this->getJson($url . '/historico')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.settlement_kind', $kind)
        ->assertJsonPath('data.0.subtotal_amount', '50.00')
        ->assertJsonPath('data.0.discount_amount', '50.00')
        ->assertJsonMissingPath('data.0.metadata')
        ->assertJsonMissingPath('data.0.internal_test_value');

})->with([
    'liquidacao interna identificada' => ['free_coupon'],
    'historico legado sem marcador' => [null],
]);

test('r32b cupao parcial consumido preserva politica de limites anterior', function (): void {

    couponBackofficeLogin($this);

    $coupon = r32bAdminConsumedCoupon('10.00');

    $this->patchJson("/api/backoffice/cupoes/{$coupon->id}", [
        'max_redemptions' => 10,
        'max_per_customer' => 2,
    ])
        ->assertOk()
        ->assertJsonPath('data.max_redemptions', 10)
        ->assertJsonPath('data.max_per_customer', 2);
});
