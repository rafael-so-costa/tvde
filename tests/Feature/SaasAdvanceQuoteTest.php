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

function advanceQuoteFixture($test): SaasSubscription
{
    $test->post('/registar', [
        'name' => 'Gestor Antecipacao',
        'email' => 'antecipacao@frotapro.test',
        'phone' => '+351 910 000 000',
        'password' => 'SenhaTeste123',
        'password_confirmation' => 'SenhaTeste123',
        'company_name' => 'Frota Antecipacao Lda',
        'company_nif' => '500123454',
        'company_email' => 'geral@antecipacao.test',
        'company_phone' => '+351 210 000 000',
        'terms' => true,
    ])->assertRedirect('/onboarding');

    $subscription = Tenant::query()
        ->where('nif', '500123454')
        ->firstOrFail()
        ->saasSubscription()
        ->firstOrFail();

    $subscription->update([
        'status' => SaasSubscription::STATUS_TRIALING,
        'billing_cycle' => 'yearly',
        'price_amount' => '49.98',
        'currency' => 'EUR',
        'metadata' => [],
        'trial_ends_at' => now()->addMonthsNoOverflow(2),
        'current_period_starts_at' => now()->subMonthNoOverflow(),
        'current_period_ends_at' => now()->addYearNoOverflow(),
    ]);

    return $subscription->refresh();
}

test('advance quote requires authentication', function () {
    $this->postJson(
        '/api/saas/renovacao/antecipacao/cotacao',
        ['periods' => 1]
    )->assertUnauthorized();
});

test('advance quote requires administrator', function () {
    advanceQuoteFixture($this);

    UserRole::query()
        ->where('user_id', auth()->id())
        ->delete();

    $this->postJson(
        '/api/saas/renovacao/antecipacao/cotacao',
        ['periods' => 1]
    )->assertForbidden();
});

test('advance quote uses agreed annual price and preserves trial without writes', function () {
    $s = advanceQuoteFixture($this);

    $before = $s->getAttributes();

    $r = $this->postJson(
        '/api/saas/renovacao/antecipacao/cotacao',
        ['periods' => 1]
    )->assertOk()
        ->assertJsonPath('data.total', '49.98')
        ->assertJsonPath(
            'data.period_start',
            $s->trial_ends_at->toIso8601String()
        )
        ->assertJsonPath(
            'data.period_end',
            $s->trial_ends_at->copy()
                ->addYearNoOverflow()
                ->toIso8601String()
        );

    $this->postJson(
        '/api/saas/renovacao/antecipacao/cotacao',
        ['periods' => 1]
    )->assertOk()
        ->assertJsonPath(
            'data.quote_key',
            $r->json('data.quote_key')
        );

    expect(
        $s->refresh()->getAttributes()
    )->toEqual($before);

    expect(BillingCharge::count())->toBe(0);
    expect(BillingPayment::count())->toBe(0);
});

test('advance quote calculates monthly multiples from active end', function () {
    $s = advanceQuoteFixture($this);

    $s->update([
        'status' => 'active',
        'billing_cycle' => 'monthly',
        'price_amount' => '29.90',
    ]);

    $this->postJson(
        '/api/saas/renovacao/antecipacao/cotacao',
        ['periods' => 6]
    )->assertOk()
        ->assertJsonPath('data.total', '179.40')
        ->assertJsonPath(
            'data.period_start',
            $s->current_period_ends_at->toIso8601String()
        )
        ->assertJsonPath(
            'data.period_end',
            $s->current_period_ends_at->copy()
                ->addMonthsNoOverflow(6)
                ->toIso8601String()
        );
});

test('advance quote rejects client terms and invalid cycle count', function () {
    advanceQuoteFixture($this);

    $url = '/api/saas/renovacao/antecipacao/cotacao';

    $this->postJson($url, [
        'periods' => 3,
    ])->assertUnprocessable();

    $this->postJson($url, [
        'periods' => 1,
        'amount' => '0.01',
    ])->assertUnprocessable();

    $this->postJson($url, [
        'periods' => 1,
        'tenant_id' => 'other',
    ])->assertUnprocessable();
});

test('advance quote refuses pending charges and scheduled cancellation', function () {
    $s = advanceQuoteFixture($this);

    $url = '/api/saas/renovacao/antecipacao/cotacao';

    $s->update([
        'cancels_at' => $s->trial_ends_at,
    ]);

    $this->postJson(
        $url,
        ['periods' => 1]
    )->assertUnprocessable();

    $s->update([
        'cancels_at' => null,
    ]);

    $id = (string) Str::uuid();

    BillingCharge::query()->create([
        'tenant_id' => $s->tenant_id,
        'source_type' => BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
        'source_id' => $s->id,
        'number' => 'SAAS-'.$id,
        'idempotency_key' => 'advance-'.$id,
        'status' => 'pending',
        'subtotal' => '49.98',
        'discount' => '0.00',
        'total' => '49.98',
        'currency' => 'EUR',
    ]);

    $this->postJson(
        $url,
        ['periods' => 1]
    )->assertUnprocessable();

    expect(BillingCharge::count())->toBe(1);
    expect(BillingPayment::count())->toBe(0);
});