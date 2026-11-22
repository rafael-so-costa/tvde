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

    public function prepare(
        string $tenantId,
        string $planCode,
        string $billingCycle
    ): BillingCharge {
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
            $billingCycle
        ): BillingCharge {
            $subscription = SaasSubscription::query()
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->firstOrFail();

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

                return $existing;
            }

            $plan = SaasPlan::query()
                ->where('codigo', $planCode)
                ->where('ativo', true)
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

            $tenant = Tenant::query()
                ->findOrFail($tenantId);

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

            return BillingCharge::create([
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
                    'plan_id' => $plan->id,
                    'plan_code' => $plan->codigo,
                    'billing_cycle' => $billingCycle,
                ],
            ]);
        });
    }
}