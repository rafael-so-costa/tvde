<?php

namespace App\Services;

use App\Models\BillingCharge;
use App\Models\SaasPlan;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaasInitialCheckoutService
{
    public function catalog(): array
    {
        // Planos sem preco mensal nao podem ser
        // disponibilizados para contratacao.
        return SaasPlan::query()
            ->where('ativo', true)
            ->whereNotNull('price_monthly')
            ->where('price_monthly', '>', 0)
            ->orderBy('ordem')
            ->orderBy('nome')
            ->get()
            ->map(function (SaasPlan $plan): array {
                return [
                    'id' => $plan->id,
                    'codigo' => $plan->codigo,
                    'nome' => $plan->nome,
                    'descricao' => $plan->descricao,
                    'limits' => $plan->limits,
                    'features' => $plan->features,
                    'prices' => [
                        'monthly' => $plan->price_monthly,
                        'yearly' => $plan->price_yearly,
                        'currency' => 'EUR',
                    ],
                ];
            })
            ->values()
            ->all();
    }

    public function assertPlanCapacity(
        Tenant $tenant,
        SaasPlan $plan,
        bool $currentRead = false
    ): void {
        // Evaluate the destination plan without mutating the tenant.
        $preview = clone $tenant;
        $preview->saas_plan_id = $plan->id;
        $preview->setRelation('saasPlan', $plan);

        $entitlements = app(SaasEntitlementService::class);

        foreach ([
            'empresas',
            'veiculos',
            'motoristas',
            'utilizadores',
        ] as $resource) {
            $limit = $entitlements->limit(
                $preview,
                $resource
            );

            if (
                $resource === 'empresas' &&
                !$entitlements->multiCompanyEnabled($preview)
            ) {
                $limit = min($limit ?? 1, 1);
            }

            $used = $entitlements->usage(
                $preview,
                $resource,
                $currentRead
            );

            if ($limit !== null && $used > $limit) {
                throw ValidationException::withMessages([
                    'plan_code' =>
                        "O plano selecionado não comporta os recursos existentes ({$resource}: {$used}/{$limit}).",
                ]);
            }
        }
    }

    public function prepare(
        string $tenantId,
        string $planCode,
        string $billingCycle,
        ?string $couponCode = null
    ): BillingCharge {
        $couponCode = $couponCode === null ? null : strtoupper(trim($couponCode));
        if (
            ! in_array(
                $billingCycle,
                [
                    SaasSubscription::BILLING_MONTHLY,
                    SaasSubscription::BILLING_YEARLY,
                ],
                true
            )
        ) {
            throw ValidationException::withMessages([
                'billing_cycle' => 'Periodicidade inválida.',
            ]);
        }

        return DB::transaction(function () use (
            $tenantId,
            $planCode,
            $billingCycle,
            $couponCode
        ): BillingCharge {
            // Coupon first: same lock order as the reservation service.
            if ($couponCode !== null) {
                $coupon = \App\Models\SaasCoupon::query()
                    ->where('code', $couponCode)->lockForUpdate()->first();

                if (!$coupon) {
                    throw ValidationException::withMessages([
                        'coupon_code' => 'Cupao inexistente.',
                    ]);
                }
            }

            $subscription = SaasSubscription::query()
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->firstOrFail();

            // Repeated successful free checkout: return the same settlement.
            if ($couponCode !== null &&
                $subscription->status === SaasSubscription::STATUS_ACTIVE &&
                $subscription->current_period_ends_at?->isFuture()) {

                $settled = BillingCharge::query()
                    ->where('tenant_id', $tenantId)
                    ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
                    ->where('source_id', $subscription->id)
                    ->where('status', BillingCharge::STATUS_PAID)
                    ->where('metadata->settlement_kind', 'free_coupon')
                    ->where('metadata->initial_checkout', true)
                    ->lockForUpdate()
                    ->first();

                if ($settled &&
                    $settled->paid_at !== null &&
                    $subscription->current_period_starts_at?->equalTo($settled->paid_at) &&
                    data_get($settled->metadata, 'initial_coupon_code') === $couponCode &&
                    data_get($settled->metadata, 'plan_code') === $planCode &&
                    data_get($settled->metadata, 'billing_cycle') === $billingCycle) {

                    app(\App\Services\Billing\BillingService::class)
                        ->settleFreeInitialCheckout(
                            (string) $settled->id,
                            $couponCode
                        );

                    return $settled->refresh();
                }
            }

            if (
                $subscription->status !==
                    SaasSubscription::STATUS_PENDING_PAYMENT ||
                ! (bool) data_get(
                    $subscription->metadata,
                    'checkout_required',
                    false
                )
            ) {
                throw ValidationException::withMessages([
                    'subscription' =>
                        'A subscrição não permite um checkout inicial.',
                ]);
            }

            // Bloquear duplicações e alterações após
            // a primeira cobrança preparada.
            $existing = BillingCharge::query()
                ->where(
                    'source_type',
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                )
                ->where('source_id', $subscription->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $metadata = $existing->metadata ?? [];

                if (
                    (string) $existing->tenant_id !==
                        $tenantId ||
                    $existing->status !==
                        BillingCharge::STATUS_PENDING ||
                    ! (bool) data_get(
                        $metadata,
                        'initial_checkout',
                        false
                    ) ||
                    data_get(
                        $metadata,
                        'plan_code'
                    ) !== $planCode ||
                    data_get(
                        $metadata,
                        'billing_cycle'
                    ) !== $billingCycle
                ) {
                    throw ValidationException::withMessages([
                        'checkout' =>
                            'Já existe uma cobrança incompatível. A sua alteração exige um procedimento controlado.',
                    ]);
                }

                if ($couponCode !== null &&
                    data_get($metadata, 'initial_coupon_code') !== $couponCode) {
                    throw ValidationException::withMessages([
                        'coupon_code' => 'A cobranca existente foi preparada com outras condicoes.',
                    ]);
                }

                return $existing;
            }

            $tenant = Tenant::query()
                ->lockForUpdate()
                ->findOrFail($tenantId);

            $plan = SaasPlan::query()
                ->where('codigo', $planCode)
                ->where('ativo', true)
                ->sharedLock()
                ->first();

            if (! $plan) {
                throw ValidationException::withMessages([
                    'plan_code' => 'Plano indisponível.',
                ]);
            }

            // Mesmo a contratacao anual exige que o plano
            // tenha um preco mensal base configurado.
            if (
                $plan->price_monthly === null ||
                (float) $plan->price_monthly <= 0
            ) {
                throw ValidationException::withMessages([
                    'plan_code' =>
                        'Este plano nao possui preco mensal configurado.',
                ]);
            }

            $price = $billingCycle ===
                SaasSubscription::BILLING_YEARLY
                    ? $plan->price_yearly
                    : $plan->price_monthly;

            if (
                $price === null ||
                ! preg_match(
                    '/\A\d{1,8}(?:\.\d{1,2})?\z/',
                    (string) $price
                ) ||
                (float) $price <= 0
            ) {
                throw ValidationException::withMessages([
                    'plan_code' =>
                        'O plano ainda não possui preço comercial configurado para esta periodicidade.',
                ]);
            }

            // New purchases must fit the effective destination capacity.
            // Existing prepared charges retain their original conditions.
            $this->assertPlanCapacity($tenant, $plan, true);

            $start = now();

            $end = $billingCycle ===
                SaasSubscription::BILLING_YEARLY
                    ? $start->copy()->addYear()
                    : $start->copy()->addMonth();

            // O plano e o valor sao sempre
            // definidos pelo servidor.
            $subscription->saas_plan_id = $plan->id;
            $subscription->billing_cycle = $billingCycle;
            $subscription->price_amount = $price;
            $subscription->currency = 'EUR';

            // O periodo efetivo continua por iniciar.
            $subscription->current_period_starts_at = null;
            $subscription->current_period_ends_at = null;
            $subscription->save();

            $tenant->saas_plan_id = $plan->id;
            $tenant->save();

            // Periodo previsto da cobranca.
            // Nao concede acesso comercial.
            $idempotency = implode(':', [
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
                $subscription->id,
                $start->format('YmdHis'),
                $end->format('YmdHis'),
            ]);

            $charge = BillingCharge::create([
                'tenant_id' => $tenantId,
                'source_type' =>
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
                'source_id' => $subscription->id,
                'number' => 'SAAS-' .
                    strtoupper(
                        str_replace('-', '', $subscription->id)
                    ),
                'status' => BillingCharge::STATUS_PENDING,
                'description' => sprintf(
                    'Plano %s — %s',
                    $plan->nome,
                    $billingCycle ===
                        SaasSubscription::BILLING_YEARLY
                            ? 'anual'
                            : 'mensal'
                ),
                'period_start' => $start,
                'period_end' => $end,
                'subtotal' => $price,
                'discount' => '0.00',
                'total' => $price,
                'currency' => 'EUR',
                'due_at' => now()->addDays(
                    (int) config(
                        'billing.payment_due_days',
                        7
                    )
                ),
                'idempotency_key' => $idempotency,
                'metadata' => [
                    'initial_checkout' => true,
                    'initial_coupon_code' => $couponCode,
                    'plan_id' => $plan->id,
                    'plan_code' => $plan->codigo,
                    'billing_cycle' => $billingCycle,
                ],
            ]);

            if ($couponCode === null) {
                return $charge;
            }

            if (!config('billing.coupons.enabled', false)) {
                throw ValidationException::withMessages([
                    'coupon_code' => 'Os cupoes estao desativados.',
                ]);
            }

            try {
                $reservation = app(\App\Services\Billing\CouponReservationService::class)
                    ->reserveForCharge($couponCode, (string) $charge->id);
            } catch (\InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    'coupon_code' => $exception->getMessage(),
                ]);
            }

            if ((string) $reservation->subtotal_amount ===
                (string) $reservation->discount_amount) {

                app(\App\Services\Billing\BillingService::class)
                    ->settleFreeInitialCheckout(
                        (string) $charge->id,
                        $couponCode
                    );

                return $charge->refresh();
            }

            app(\App\Services\Billing\CouponChargeBindingService::class)
                ->bind((string) $reservation->id, (string) $charge->id);

            $charge->refresh();

            if ((float) $charge->total < 0.01) {
                throw ValidationException::withMessages([
                    'coupon_code' => 'O pagamento Multibanco exige um total positivo.',
                ]);
            }

            return $charge;
        }, 3);
    }
}
