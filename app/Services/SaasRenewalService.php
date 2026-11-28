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

    public function quoteFreeRenewal(
        string $tenantId,
        string $code
    ): array {
        $code = strtoupper(trim($code));

        if (!config('billing.coupons.enabled', false) ||
            !preg_match('/\A[A-Z0-9_-]{2,64}\z/', $code)) {

            throw ValidationException::withMessages([
                'coupon_code' => 'Cupao invalido ou modulo desativado.',
            ]);
        }

        $subscription = SaasSubscription::query()
            ->where('tenant_id', $tenantId)
            ->firstOrFail();

        $now = now();
        $end = $subscription->current_period_ends_at;
        $trial = $subscription->trial_ends_at;

        $eligible = match ($subscription->status) {
            SaasSubscription::STATUS_ACTIVE =>
                $end !== null && $end->lte($now),

            SaasSubscription::STATUS_PAST_DUE =>
                $end !== null
                    ? $end->lte($now)
                    : ($trial !== null && $trial->lte($now)),

            SaasSubscription::STATUS_TRIALING =>
                $trial !== null && $trial->lte($now),

            default => false,
        };

        if (!$eligible ||
            $end?->gt($now) ||
            $subscription->cancels_at !== null ||
            $subscription->canceled_at !== null ||
            !in_array($subscription->billing_cycle, [
                SaasSubscription::BILLING_MONTHLY,
                SaasSubscription::BILLING_YEARLY,
            ], true)) {

            throw ValidationException::withMessages([
                'subscription' =>
                    'Esta subscricao nao permite renovacao gratuita.',
            ]);
        }

        if (BillingCharge::query()
            ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
            ->where('source_id', $subscription->id)
            ->where('status', BillingCharge::STATUS_PENDING)
            ->exists()) {

            throw ValidationException::withMessages([
                'coupon_code' => 'Existe uma cobranca pendente.',
            ]);
        }

        $price = $subscription->price_amount;

        if ($price === null || (float) $price <= 0) {
            $plan = $subscription->plan()->firstOrFail();

            $price = $subscription->billing_cycle ===
                SaasSubscription::BILLING_YEARLY
                ? $plan->price_yearly
                : $plan->price_monthly;
        }

        // A cotacao nao cria cobrancas nem reservas.
        // A confirmacao valida novamente todos os dados.
        return app(\App\Services\Billing\CouponCheckoutService::class)
            ->quoteFreeRenewal(
                $subscription,
                $code,
                (string) $price
            );
    }

    public function issue(string $tenantId): BillingPayment
    {
        return $this->issueWithLock($tenantId, null);
    }

    /** Internal operation; no public route is added by R3.3B.1. */
    public function issueFreeRenewal(string $tenantId, string $code): BillingPayment
    {
        $code = strtoupper(trim($code));

        if (!config('billing.coupons.enabled', false) ||
            !preg_match('/\A[A-Z0-9_-]{2,64}\z/', $code)) {
            throw ValidationException::withMessages([
                'coupon_code' => 'Cupao invalido ou modulo desativado.',
            ]);
        }

        return $this->issueWithLock($tenantId, $code);
    }

    private function issueWithLock(string $tenantId, ?string $freeCouponCode): BillingPayment
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $lockName = 'fp_renewal_' . substr(
            hash('sha256', $tenantId),
            0,
            48
        );

        $locked = false;

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $result = $connection->selectOne(
                'SELECT GET_LOCK(?, 10) AS acquired',
                [$lockName],
                false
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
            if ($freeCouponCode !== null) {
                return DB::transaction(
                    fn (): BillingPayment => $this->prepareFreeRenewal($tenantId, $freeCouponCode),
                    3
                );
            }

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
                    [$lockName],
                    false
                );
            }
        }
    }

    private function prepareFreeRenewal(string $tenantId, string $code): BillingPayment
    {
        $coupon = \App\Models\SaasCoupon::query()
            ->where('code', $code)->lockForUpdate()->first();

        if (!$coupon) {
            throw ValidationException::withMessages([
                'coupon_code' => 'Cupao inexistente.',
            ]);
        }

        $subscription = SaasSubscription::query()
            ->where('tenant_id', $tenantId)
            ->lockForUpdate()
            ->firstOrFail();

        // A repeat of the current successful renewal must not extend access again.
        if ($subscription->status === SaasSubscription::STATUS_ACTIVE &&
            $subscription->current_period_ends_at?->isFuture()) {

            $settled = BillingCharge::query()
                ->where('tenant_id', $tenantId)
                ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
                ->where('source_id', $subscription->id)
                ->where('status', BillingCharge::STATUS_PAID)
                ->where('metadata->settlement_kind', 'free_coupon')
                ->where('metadata->renewal', true)
                ->where('metadata->renewal_coupon_code', $code)
                ->lockForUpdate()
                ->first();

            if ($settled && $settled->paid_at !== null &&
                $subscription->current_period_starts_at?->equalTo($settled->paid_at)) {

                return $this->billing->settleFreeRenewal(
                    (string) $settled->id,
                    $code
                );
            }
        }

        if ($this->mode($subscription) !== 'renewal') {
            throw ValidationException::withMessages([
                'subscription' => 'Esta subscricao nao permite renovacao gratuita.',
            ]);
        }

        // Do not replace pending obligations or previously issued references.
        $pending = BillingCharge::query()
            ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
            ->where('source_id', $subscription->id)
            ->where('status', BillingCharge::STATUS_PENDING)
            ->lockForUpdate()
            ->first(['id']);

        if ($pending !== null) {
            throw ValidationException::withMessages([
                'coupon_code' => 'Existe uma cobranca pendente. Nao e permitido aplicar o cupao retroativamente.',
            ]);
        }

        $charge = $this->prepareCharge($tenantId);

        if ($charge->status !== BillingCharge::STATUS_PENDING ||
            data_get($charge->metadata, 'renewal') !== true) {

            throw ValidationException::withMessages([
                'coupon_code' => 'Cobranca de renovacao incompativel.',
            ]);
        }

        $charge->metadata = array_merge(
            $charge->metadata ?? [],
            ['renewal_coupon_code' => $code]
        );

        $charge->save();

        return $this->billing->settleFreeRenewal(
            (string) $charge->id,
            $code
        );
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
                ->lockForUpdate()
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