<?php

namespace App\Services;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use App\Services\Billing\BillingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaasRenewalService
{
    public function __construct(
        private BillingService $billing,
        private SaasInitialCheckoutService $initialCheckout
    ) {}

    public function mode(SaasSubscription $subscription): string
    {
        if (in_array($subscription->status, [
            SaasSubscription::STATUS_CANCELED,
            SaasSubscription::STATUS_SUSPENDED,
        ], true)) {
            return 'manual';
        }

        if (
            $subscription->status ===
            SaasSubscription::STATUS_PENDING_PAYMENT
        ) {
            return 'initial';
        }

        if (
            $subscription->status ===
            SaasSubscription::STATUS_PAST_DUE
        ) {
            return 'renewal';
        }

        if (
            $subscription->status ===
            SaasSubscription::STATUS_TRIALING
        ) {
            return $subscription->trial_ends_at?->isFuture()
                ? 'active'
                : 'renewal';
        }

        if (
            $subscription->status ===
            SaasSubscription::STATUS_ACTIVE
        ) {
            return $subscription->current_period_ends_at?->isFuture()
                ? 'active'
                : 'renewal';
        }

        return 'manual';
    }

    public function status(
        string $tenantId,
        bool $canManage
    ): array {
        $subscription = SaasSubscription::query()
            ->with('plan')
            ->where('tenant_id', $tenantId)
            ->first();

        if (!$subscription) {
            return [
                'mode' => 'none',
                'needs_payment' => false,
                'can_manage' => $canManage,
                'subscription' => null,
                'charge' => null,
                'plans' => [],
            ];
        }

        $mode = $this->mode($subscription);

        $charge = null;

        if ($canManage && in_array(
            $mode,
            ['initial', 'renewal'],
            true
        )) {
            $charge = BillingCharge::query()
                ->where(
                    'source_type',
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                )
                ->where('source_id', $subscription->id)
                ->where('status', BillingCharge::STATUS_PENDING)
                ->latest()
                ->get()
                ->first(function (BillingCharge $item) use ($mode) {
                    return $mode === 'initial'
                        ? (bool) data_get(
                            $item->metadata,
                            'initial_checkout',
                            false
                        )
                        : (bool) data_get(
                            $item->metadata,
                            'renewal',
                            false
                        );
                });
        }

        $payment = $charge
            ? $charge->payments()
                ->latest()
                ->first()
            : null;

        $expired = $payment &&
            $payment->status === BillingPayment::STATUS_PENDING &&
            $payment->expires_at !== null &&
            $payment->expires_at->lte(now());

        $plan = $subscription->plan;

        return [
            'mode' => $mode,
            'needs_payment' => $mode !== 'active',
            'can_manage' => $canManage,
            'subscription' => [
                'status' => $subscription->status,
                'plan_code' => $plan?->codigo,
                'plan_name' => $plan?->nome,
                'billing_cycle' => $subscription->billing_cycle,
                'price_amount' => $subscription->price_amount,
                'currency' => $subscription->currency,
                'current_period_ends_at' =>
                    $subscription->current_period_ends_at,
                'trial_ends_at' => $subscription->trial_ends_at,
            ],
            'charge' => $charge && $canManage ? [
                'id' => $charge->id,
                'number' => $charge->number,
                'total' => $charge->total,
                'currency' => $charge->currency,
                'status' => $charge->status,
                'payment' => $payment ? [
                    'id' => $payment->id,
                    'status' => $expired
                        ? 'expired'
                        : $payment->status,
                    'entity' => $payment->entity,
                    'reference' => $payment->reference,
                    'amount' => $payment->amount,
                    'expires_at' => $payment->expires_at,
                    'mock' => (bool) data_get(
                        $payment->metadata,
                        'mock',
                        false
                    ),
                ] : null,
            ] : null,
            'plans' => $mode === 'initial' && $canManage
                ? $this->initialCheckout->catalog()
                : [],
        ];
    }

    public function issue(string $tenantId): BillingPayment
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $lockName = 'fp_renewal_' . substr(
            hash('sha256', $tenantId),
            0,
            48
        );

        $locked = false;

        if ($driver === 'mysql') {
            $result = $connection->selectOne(
                'SELECT GET_LOCK(?, 10) AS acquired',
                [$lockName]
            );

            if ((int) ($result->acquired ?? 0) !== 1) {
                throw ValidationException::withMessages([
                    'payment' => 'A emissão está ocupada. Tente novamente.',
                ]);
            }

            $locked = true;
        } elseif (
            $driver !== 'sqlite' ||
            !app()->environment('testing')
        ) {
            throw ValidationException::withMessages([
                'payment' => 'Base de dados não suportada para esta operação.',
            ]);
        }

        try {
            $charge = DB::transaction(function () use (
                $tenantId
            ): BillingCharge {
                return $this->prepareCharge($tenantId);
            });

            return $this->billing->createPayment(
                $charge,
                'ifthenpay',
                BillingPayment::METHOD_MULTIBANCO
            );
        } finally {
            if ($locked) {
                $connection->selectOne(
                    'SELECT RELEASE_LOCK(?) AS released',
                    [$lockName]
                );
            }
        }
    }

    private function prepareCharge(
        string $tenantId
    ): BillingCharge {
        $subscription = SaasSubscription::query()
            ->where('tenant_id', $tenantId)
            ->lockForUpdate()
            ->firstOrFail();

        $mode = $this->mode($subscription);

        if (!in_array($mode, ['initial', 'renewal'], true)) {
            throw ValidationException::withMessages([
                'subscription' =>
                    'Esta subscrição não permite emitir uma referência.',
            ]);
        }

        if (
            $mode === 'initial' &&
            !(bool) data_get(
                $subscription->metadata,
                'checkout_required',
                false
            )
        ) {
            throw ValidationException::withMessages([
                'subscription' => 'Checkout inicial não autorizado.',
            ]);
        }

        $charges = BillingCharge::query()
            ->where(
                'source_type',
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION
            )
            ->where('source_id', $subscription->id)
            ->lockForUpdate()
            ->latest()
            ->get();

        $previous = $charges->first(
            function (BillingCharge $charge) use ($mode) {
                return (bool) data_get(
                    $charge->metadata,
                    $mode === 'initial'
                        ? 'initial_checkout'
                        : 'renewal',
                    false
                );
            }
        );

        if ($mode === 'initial' && !$previous) {
            throw ValidationException::withMessages([
                'checkout' =>
                    'Selecione primeiro o plano e prepare a cobrança.',
            ]);
        }

        if ($previous && $previous->status === BillingCharge::STATUS_PENDING) {
            $payment = $previous->payments()
                ->where('status', BillingPayment::STATUS_PENDING)
                ->latest()
                ->first();

            if (
                $payment &&
                $payment->expires_at !== null &&
                $payment->expires_at->lte(now())
            ) {
                $payment->status = BillingPayment::STATUS_EXPIRED;
                $payment->save();

                $previous->status = BillingCharge::STATUS_EXPIRED;
                $previous->save();
            } else {
                return $previous;
            }
        }

        // Uma cobrança inicial já liquidada não pode
        // originar outra ativação inicial.
        //
        // Numa renovação, a cobrança paga pertence
        // a um período anterior. Se o período atual
        // expirou, é permitido preparar o seguinte.
        if (
            $previous &&
            $previous->status === BillingCharge::STATUS_PAID &&
            $mode === 'initial'
        ) {
            throw ValidationException::withMessages([
                'payment' =>
                    'Existe uma cobrança liquidada. Atualize o estado da subscrição.',
            ]);
        }

        if (
            $mode === 'initial' &&
            $subscription->current_period_starts_at !== null
        ) {
            throw ValidationException::withMessages([
                'subscription' => 'Período inicial inconsistente.',
            ]);
        }

        $price = $subscription->price_amount;

        if (
            $mode === 'renewal' &&
            ($price === null || (float) $price <= 0)
        ) {
            $plan = $subscription->plan()->firstOrFail();

            $price = $subscription->billing_cycle ===
                SaasSubscription::BILLING_YEARLY
                    ? $plan->price_yearly
                    : $plan->price_monthly;

            if ($price !== null && (float) $price > 0) {
                $subscription->price_amount = $price;
                $subscription->save();
            }
        }

        if ($price === null || (float) $price <= 0) {
            throw ValidationException::withMessages([
                'price_amount' =>
                    'O preço desta subscrição ainda não está configurado.',
            ]);
        }

        $start = now();

        $end = $subscription->billing_cycle ===
            SaasSubscription::BILLING_YEARLY
                ? $start->copy()->addYear()
                : $start->copy()->addMonth();

        $idempotency = implode(':', [
            BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
            $subscription->id,
            $start->format('YmdHis'),
            $end->format('YmdHis'),
        ]);

        return BillingCharge::firstOrCreate(
            ['idempotency_key' => $idempotency],
            [
                'tenant_id' => $tenantId,
                'source_type' =>
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
                'source_id' => $subscription->id,
                'number' => 'SAAS-' . strtoupper(
                    substr(
                        str_replace('-', '', (string) Str::uuid()),
                        0,
                        20
                    )
                ),
                'status' => BillingCharge::STATUS_PENDING,
                'description' => sprintf(
                    '%s — %s — %s',
                    $mode === 'renewal'
                        ? 'Renovação'
                        : 'Adesão',
                    $subscription->plan?->nome ?? 'FrotaPro',
                    $subscription->billing_cycle ===
                        SaasSubscription::BILLING_YEARLY
                            ? 'anual'
                            : 'mensal'
                ),
                'period_start' => $start,
                'period_end' => $end,
                'subtotal' => $price,
                'discount' => '0.00',
                'total' => $price,
                'currency' => $subscription->currency ?: 'EUR',
                'due_at' => now()->addDays(
                    (int) config('billing.payment_due_days', 7)
                ),
                'metadata' => [
                    'initial_checkout' => $mode === 'initial',
                    'renewal' => $mode === 'renewal',
                    'plan_id' => $subscription->saas_plan_id,
                    'billing_cycle' => $subscription->billing_cycle,
                    'previous_period_end' =>
                        $subscription->current_period_ends_at
                            ?->toIso8601String(),
                ],
            ]
        );
    }
}