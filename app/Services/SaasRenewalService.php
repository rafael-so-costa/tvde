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
                'partial_credit' => data_get(
                    $charge->metadata,
                    'credit_settlement.kind'
                ) === 'partial_credit',
                'id' => $charge->id,
                'number' => $charge->number,
                'total' => $charge->total,
                'currency' => $charge->currency,
                'status' => $charge->status,
                'payment' => $payment && data_get(
                    $charge->metadata,
                    'credit_settlement.kind'
                ) !== 'partial_credit' ? [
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

            if (SaasAdvancePaymentService::isAdvance($charge)) {
                return SaasAdvancePaymentService::existingPayment(
                    $charge->refresh()
                );
            }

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

    public function issueCreditRenewal(
        string $tenantId,
        string $requestId
    ): BillingPayment {
        abort_unless(
            config('billing.credits.enabled', false) === true &&
            config('billing.credits.spending_enabled', false) === true,
            503
        );

        $reject = static function (
            string $message
        ): never {
            throw ValidationException::withMessages([
                'credit' => $message,
            ]);
        };

        if (!Str::isUuid($requestId)) {
            $reject(
                'Identificador de operação inválido.'
            );
        }

        $requestId = strtolower($requestId);

        return DB::transaction(
            function () use (
                $tenantId,
                $requestId,
                $reject
            ): BillingPayment {

                $s = SaasSubscription::query()
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $charges = BillingCharge::query()
                    ->where('tenant_id', $tenantId)
                    ->where(
                        'source_type',
                        BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                    );

                // Replay the original operation, not a new cycle.

                $previous = (clone $charges)
                    ->where('source_id', $s->id)
                    ->where(
                        'metadata->credit_settlement->request_id',
                        $requestId
                    )
                    ->lockForUpdate()
                    ->get();

                if ($previous->isNotEmpty()) {

                    if ($previous->count() !== 1) {
                        $reject(
                            'Identidade de liquidação ambígua.'
                        );
                    }

                    return app(
                        \App\Services\Billing\SaasCreditAllocationService::class
                    )->consumeFull(
                        $previous->first(),
                        true
                    );
                }

                if (
                    $this->mode($s) !== 'renewal' ||
                    $s->cancels_at ||
                    $s->canceled_at ||
                    $s->currency !== 'EUR' ||
                    !in_array(
                        $s->billing_cycle,
                        ['monthly', 'yearly'],
                        true
                    ) ||
                    (bool) data_get(
                        $s->metadata,
                        'checkout_required',
                        false
                    ) ||
                    (
                        $s->status === SaasSubscription::STATUS_PAST_DUE &&
                        (
                            $s->current_period_ends_at?->isFuture() ||
                            $s->trial_ends_at?->isFuture()
                        )
                    )
                ) {
                    $reject(
                        'Subscrição não elegível para renovação por crédito.'
                    );
                }

                if (
                    (clone $charges)
                        ->where('status', BillingCharge::STATUS_PENDING)
                        ->lockForUpdate()
                        ->first(['id'])
                ) {
                    $reject(
                        'Existe outra cobrança pendente.'
                    );
                }

                // Reuse the existing renewal preparation.

                $charge = $this->prepareCharge($tenantId);

                if (
                    !$charge->wasRecentlyCreated ||
                    $charge->tenant_id !== $tenantId ||
                    $charge->source_id !== $s->id ||
                    $charge->status !== BillingCharge::STATUS_PENDING ||
                    data_get($charge->metadata, 'renewal') !== true ||
                    !preg_match(
                        '/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/',
                        (string) $charge->total,
                        $m
                    )
                ) {
                    $reject(
                        'Cobrança de renovação incompatível.'
                    );
                }

                $amount =
                    (int) $m[1] * 100 +
                    (int) $m[2];

                $charge->metadata = array_merge(
                    $charge->metadata ?? [],
                    [
                        'credit_settlement' => [
                            'version' => 1,
                            'amount_cents' => $amount,
                            'request_id' => $requestId,
                        ],
                    ]
                );

                $charge->save();

                return $this->billing
                    ->settleFullCreditRenewal($charge);

            },
            1
        );
    }

    public function preparePartialCreditRenewal(
        string $tenantId,
        string $requestId
    ): BillingCharge {
        abort_unless(
            config('billing.credits.enabled', false) === true &&
            config('billing.credits.spending_enabled', false) === true &&
            config('billing.credits.partial_enabled', false) === true,
            503
        );

        if (!Str::isUuid($requestId)) {
            throw ValidationException::withMessages([
                'credit' => 'Identificador de operação inválido.',
            ]);
        }

        $requestId = strtolower($requestId);

        return DB::transaction(function () use ($tenantId, $requestId): BillingCharge {
            $s = SaasSubscription::query()
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()->firstOrFail();

            $key = 'saas-credit-partial:'.$s->id.':'.$requestId;
            $wallet = app(\App\Services\Billing\SaasCreditAllocationService::class);

            $previous = BillingCharge::query()
                ->where('idempotency_key', $key)
                ->lockForUpdate()->first();

            if ($previous) {
                if ($previous->tenant_id !== $tenantId ||
                    $previous->source_id !== $s->id ||
                    $previous->status !== BillingCharge::STATUS_PENDING ||
                    data_get($previous->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
                    data_get($previous->metadata, 'credit_settlement.request_id') !== $requestId ||
                    data_get($previous->metadata, 'credit_issuance.state') !== 'prepared') {
                    throw ValidationException::withMessages([
                        'credit' => 'A tentativa anterior não pode ser reutilizada.',
                    ]);
                }

                $wallet->reserve($previous);

                return $previous;
            }

            $at = now();

            $eligible = match ($s->status) {
                SaasSubscription::STATUS_ACTIVE =>
                    $s->current_period_ends_at?->lte($at) === true,
                SaasSubscription::STATUS_TRIALING =>
                    $s->trial_ends_at?->lte($at) === true,
                SaasSubscription::STATUS_PAST_DUE =>
                    $s->current_period_ends_at !== null
                        ? $s->current_period_ends_at->lte($at)
                        : $s->trial_ends_at?->lte($at) === true,
                default => false,
            };

            if (!$eligible || $this->mode($s) !== 'renewal' ||
                $s->cancels_at || $s->canceled_at ||
                $s->trial_ends_at?->isFuture() ||
                ($s->status !== SaasSubscription::STATUS_TRIALING &&
                    $s->current_period_ends_at?->isFuture()) ||
                (bool) data_get($s->metadata, 'checkout_required', false) ||
                $s->currency !== 'EUR' ||
                !in_array($s->billing_cycle, ['monthly', 'yearly'], true) ||
                !preg_match('/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/', (string) $s->price_amount, $m)) {
                throw ValidationException::withMessages([
                    'credit' => 'Subscrição não elegível para pagamento parcial.',
                ]);
            }

            if (BillingCharge::query()->where('tenant_id', $tenantId)
                ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
                ->where('status', BillingCharge::STATUS_PENDING)
                ->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages([
                    'credit' => 'Existe outra cobrança pendente.',
                ]);
            }

            $total = (int) $m[1] * 100 + (int) $m[2];

            $credit = $wallet->balance(
                $tenantId
            )['available_cents'];

            if ($credit <= 0 || $credit >= $total) {
                throw ValidationException::withMessages([
                    'credit' => 'O pagamento parcial exige saldo positivo inferior ao preço.',
                ]);
            }

            $charge = BillingCharge::create([
                'tenant_id' => $tenantId,
                'source_type' => BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
                'source_id' => $s->id,
                'number' => 'SAAS-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 20)),
                'status' => BillingCharge::STATUS_PENDING,
                'description' => 'Renovação com crédito parcial — '.($s->plan?->nome ?? 'FrotaPro'),
                'period_start' => $at,
                'period_end' => $s->billing_cycle === 'yearly'
                    ? $at->copy()->addYear()
                    : $at->copy()->addMonth(),
                'subtotal' => $s->price_amount,
                'discount' => '0.00',
                'total' => $s->price_amount,
                'currency' => 'EUR',
                'due_at' => $at->copy()->addDays(
                    (int) config('billing.payment_due_days', 7)
                ),
                'idempotency_key' => $key,

                'metadata' => [
                    'renewal' => true,
                    'initial_checkout' => false,
                    'plan_id' => $s->saas_plan_id,
                    'billing_cycle' => $s->billing_cycle,

                    'previous_period_end' =>
                        $s->current_period_ends_at?->toIso8601String(),

                    'credit_settlement' => [
                        'version' => 1,
                        'kind' => 'partial_credit',
                        'request_id' => $requestId,
                        'amount_cents' => $credit,
                        'external_cents' => $total - $credit,
                        'total_cents' => $total,
                        'origin_status' => $s->status,

                        'trial_end' =>
                            $s->trial_ends_at?->toIso8601String(),

                        'previous_period_start' =>
                            $s->current_period_starts_at?->toIso8601String(),
                    ],

                    'credit_issuance' => [
                        'state' => 'prepared',
                        'prepared_at' => $at->toIso8601String(),
                    ],
                ],
            ]);

            $wallet->reserve($charge);

            return $charge;
        }, 1);
    }

    public function cancelPreparedPartialCreditRenewal(
        string $tenantId,
        string $requestId
    ): BillingCharge {
        abort_unless(
            config('billing.credits.enabled', false) === true,
            503
        );

        if (!Str::isUuid($requestId)) {
            throw ValidationException::withMessages([
                'credit' => 'Identificador de operação inválido.',
            ]);
        }

        return DB::transaction(function () use ($tenantId, $requestId): BillingCharge {
            $s = SaasSubscription::query()
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()->firstOrFail();

            $key =
                'saas-credit-partial:'.$s->id.':'.strtolower($requestId);

            $c = BillingCharge::query()
                ->where('tenant_id', $tenantId)
                ->where('source_id', $s->id)
                ->where('idempotency_key', $key)
                ->lockForUpdate()->firstOrFail();

            $state = data_get(
                $c->metadata,
                'credit_issuance.state'
            );

            $wallet = app(
                \App\Services\Billing\SaasCreditAllocationService::class
            );

            if (
                data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
                data_get($c->metadata, 'credit_settlement.request_id') !== strtolower($requestId) ||
                data_get($c->metadata, 'credit_issuance.started_at') !== null ||
                $c->payments()->lockForUpdate()->first()
            ) {
                throw ValidationException::withMessages([
                    'credit' =>
                        'Emissão iniciada ou cobrança incompatível. Reserva preservada.',
                ]);
            }

            if (
                $state === 'closed' &&
                $c->status === BillingCharge::STATUS_CANCELED
            ) {
                $wallet->releaseUnissued($c);

                return $c;
            }

            if (
                $state !== 'prepared' ||
                $c->status !== BillingCharge::STATUS_PENDING
            ) {
                throw ValidationException::withMessages([
                    'credit' =>
                        'Emissão iniciada ou cobrança incompatível. Reserva preservada.',
                ]);
            }

            $c->status = BillingCharge::STATUS_CANCELED;

            $c->save();

            $wallet->releaseUnissued($c);

            $metadata = $c->metadata;

            $metadata['credit_issuance']['state'] =
                'closed';

            $metadata['credit_issuance']['closed_at'] =
                now()->toIso8601String();

            $c->metadata = $metadata;

            $c->save();

            return $c;
        }, 1);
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

        if ($charges->contains(
            fn (BillingCharge $item) =>
                $item->status === BillingCharge::STATUS_PENDING &&
                data_get(
                    $item->metadata,
                    'credit_settlement.kind'
                ) === 'partial_credit'
        )) {
            throw ValidationException::withMessages([
                'credit' =>
                    'Existe um pagamento misto pendente. Resolva a cobrança original.',
            ]);
        }

        $previous = $charges->first(
            fn (BillingCharge $charge) =>
                $charge->status === BillingCharge::STATUS_PENDING &&
                SaasAdvancePaymentService::isAdvance($charge)
        ) ?? $charges->first(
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
                SaasAdvancePaymentService::isAdvance($previous) &&
                !$payment
            ) {
                throw ValidationException::withMessages([
                    'payment' =>
                        'Emissão antecipada em revisão. Contacte o suporte.',
                ]);
            }

            if (
                SaasAdvancePaymentService::isAdvance($previous)
            ) {
                // Leave the original charge intact.
                // existingPayment validates the reference and
                // blocks expired or uncertain advance attempts.

                return $previous;
            }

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