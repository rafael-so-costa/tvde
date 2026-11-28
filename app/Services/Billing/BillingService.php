<?php

namespace App\Services\Billing;

use App\Models\AdOrder;
use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BillingService
{
    public function __construct(
        private BillingProviderRegistry $providers
    ) {}

    public function createForSubscription(
        SaasSubscription $subscription
    ): BillingPayment {
        $charge =
            $this->subscriptionCharge(
                $subscription
            );

        return $this->createPayment(
            $charge,
            config(
                'billing.default_provider',
                'ifthenpay'
            ),
            BillingPayment::METHOD_MULTIBANCO
        );
    }

    public function createForAdOrder(
        AdOrder $order
    ): BillingPayment {
        $charge =
            $this->adOrderCharge(
                $order
            );

        return $this->createPayment(
            $charge,
            config(
                'billing.default_provider',
                'ifthenpay'
            ),
            BillingPayment::METHOD_MULTIBANCO
        );
    }

    public function subscriptionCharge(
        SaasSubscription $subscription
    ): BillingCharge {
        $subscription->loadMissing([
            'tenant',
            'plan',
        ]);

        $amount =
            $subscription->price_amount;

        if (
            $amount === null ||
            (float) $amount <= 0
        ) {
            throw ValidationException::withMessages([
                'price_amount' =>
                    'Defina um preço superior a zero antes de gerar a cobrança.',
            ]);
        }

        // O checkout nao cria nem avanca ciclos.
        // As datas devem ter sido definidas previamente
        // pelo servico que gere as subscricoes.
        $periodStart =
            $subscription
                ->current_period_starts_at
                ?->copy();

        $periodEnd =
            $subscription
                ->current_period_ends_at
                ?->copy();

        if (
            $periodStart === null ||
            $periodEnd === null ||
            $periodStart->greaterThanOrEqualTo($periodEnd)
        ) {
            throw ValidationException::withMessages([
                'billing_cycle' =>
                    'O periodo de faturacao nao esta definido ou e invalido.',
            ]);
        }

        $idempotency =
            implode(
                ':',
                [
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
                    $subscription->id,
                    $periodStart->format('YmdHis'),
                    $periodEnd->format('YmdHis'),
                ]
            );

        return BillingCharge::query()
            ->firstOrCreate(
                [
                    'idempotency_key' =>
                        $idempotency,
                ],
                [
                    'tenant_id' =>
                        $subscription
                            ->tenant_id,

                    'source_type' =>
                        BillingCharge::SOURCE_SAAS_SUBSCRIPTION,

                    'source_id' =>
                        $subscription
                            ->id,

                    'number' =>
                        $this->number(
                            'SAAS'
                        ),

                    'status' =>
                        BillingCharge::STATUS_PENDING,

                    'description' =>
                        sprintf(
                            'Plano %s — %s',
                            $subscription
                                ->plan
                                ?->nome
                                ?? 'FrotaPRO',

                            $subscription
                                ->billing_cycle ===
                                SaasSubscription::BILLING_YEARLY
                                    ? 'anual'
                                    : 'mensal'
                        ),

                    'period_start' =>
                        $periodStart,

                    'period_end' =>
                        $periodEnd,

                    'subtotal' =>
                        $amount,

                    'discount' =>
                        0,

                    'total' =>
                        $amount,

                    'currency' =>
                        $subscription
                            ->currency
                        ?: 'EUR',

                    'due_at' =>
                        now()->addDays(
                            (int) config(
                                'billing.payment_due_days',
                                7
                            )
                        ),

                    'metadata' => [
                        'plan_id' =>
                            $subscription
                                ->saas_plan_id,

                        'billing_cycle' =>
                            $subscription
                                ->billing_cycle,
                    ],
                ]
            );
    }

    public function adOrderCharge(
        AdOrder $order
    ): BillingCharge {
        if (
            (float) $order->total <= 0
        ) {
            throw ValidationException::withMessages([
                'total' =>
                    'O pedido publicitário não possui valor para cobrança.',
            ]);
        }

        return BillingCharge::query()
            ->firstOrCreate(
                [
                    'idempotency_key' =>
                        BillingCharge::SOURCE_AD_ORDER .
                        ':' .
                        $order->id,
                ],
                [
                    'tenant_id' =>
                        $order->tenant_id,

                    'source_type' =>
                        BillingCharge::SOURCE_AD_ORDER,

                    'source_id' =>
                        $order->id,

                    'number' =>
                        $this->number(
                            'ADS'
                        ),

                    'status' =>
                        $order->status ===
                        AdOrder::STATUS_PAID
                            ? BillingCharge::STATUS_PAID
                            : BillingCharge::STATUS_PENDING,

                    'description' =>
                        'FrotaPRO Ads — ' .
                        $order->number,

                    'subtotal' =>
                        $order->subtotal,

                    'discount' =>
                        $order->discount,

                    'total' =>
                        $order->total,

                    'currency' =>
                        $order->currency
                        ?: 'EUR',

                    'due_at' =>
                        $order->due_at
                        ?? now()->addDays(
                            (int) config(
                                'billing.payment_due_days',
                                7
                            )
                        ),

                    'paid_at' =>
                        $order->paid_at,

                    'metadata' => [
                        'ad_order_number' =>
                            $order->number,

                        'campaign_id' =>
                            $order->campaign_id,

                        'advertiser_id' =>
                            $order->advertiser_id,
                    ],
                ]
            );
    }

    public function createPayment(
        BillingCharge $charge,
        string $provider,
        string $method
    ): BillingPayment {
        if (!$charge->exists || !$charge->getKey()) {
            throw ValidationException::withMessages([
                'charge' => 'A cobranca deve existir na base de dados.',
            ]);
        }

        // Serialize all issuers through the charge row. No automatic retry
        // of an operation which may already have reached the provider.
        return DB::transaction(function () use ($charge, $provider, $method): BillingPayment {
            $current = BillingCharge::query()->lockForUpdate()
                ->findOrFail($charge->getKey());

            if ($current->source_type !== $charge->source_type ||
                $current->source_id !== $charge->source_id ||
                $current->tenant_id !== $charge->tenant_id) {
                throw ValidationException::withMessages([
                    'charge' => 'Identidade da cobranca alterada.',
                ]);
            }

            return $this->issueLockedPayment($current, $provider, $method);
        }, 1);
    }

    private function issueLockedPayment(
        BillingCharge $charge,
        string $provider,
        string $method
    ): BillingPayment {
        if (
            $charge->status ===
            BillingCharge::STATUS_PAID
        ) {
            throw ValidationException::withMessages([
                'charge' =>
                    'Esta cobrança já se encontra paga.',
            ]);
        }

        // Nunca emitir pagamentos para cobrancas
        // canceladas, expiradas, reembolsadas ou
        // com um estado desconhecido.
        if (
            $charge->status !==
            BillingCharge::STATUS_PENDING
        ) {
            throw ValidationException::withMessages([
                'charge' =>
                    'Esta cobranca nao permite novos pagamentos.',
            ]);
        }

        if ($charge->paid_at !== null || (float) $charge->total <= 0 ||
            data_get($charge->metadata, 'settlement_kind') === 'free_coupon') {
            throw ValidationException::withMessages([
                'charge' => 'A emissao exige uma cobranca monetaria positiva nao liquidada.',
            ]);
        }

        $paid = $charge->payments()->where('status', BillingPayment::STATUS_PAID)
            ->lockForUpdate()->first(['id']);

        $pending = $charge->payments()->where('status', BillingPayment::STATUS_PENDING)
            ->orderBy('id')->lockForUpdate()->limit(2)->get();

        if ($paid !== null || $pending->count() > 1) {
            throw ValidationException::withMessages([
                'charge' => 'Existem pagamentos inconsistentes para esta cobranca. Requer revisao.',
            ]);
        }

        $existing = $pending->first();

        if ($existing !== null && (
            $existing->provider !== $provider || $existing->method !== $method ||
            (string) $existing->amount !== (string) $charge->total ||
            $existing->currency !== $charge->currency || $existing->paid_at !== null
        )) {
            throw ValidationException::withMessages([
                'charge' => 'Pagamento pendente incompativel com a cobranca ou metodo solicitado.',
            ]);
        }

        $replaceMock =
            $existing &&
            (bool) data_get(
                $existing->metadata,
                'mock',
                false
            ) &&
            $provider === 'ifthenpay' &&
            filled(
                config(
                    'billing.providers.ifthenpay.mb_key'
                )
            );

        if (
            $existing &&
            ! $replaceMock
        ) {
            return $existing->setRelation('charge', $charge);
        }

        $adapter =
            $this->providers
                ->get(
                    $provider
                );

        $result =
            $adapter
                ->createPayment(
                    $charge,
                    $method
                );

        if (
            $existing &&
            $replaceMock
        ) {
            $metadata =
                $existing->metadata
                ?? [];

            $metadata['replaced_by_real_payment'] =
                true;

            $metadata['replaced_at'] =
                now()->toIso8601String();

            $existing->status =
                BillingPayment::STATUS_CANCELED;

            $existing->metadata =
                $metadata;

            $existing->save();
        }

        $payment =
            BillingPayment::create([
                'billing_charge_id' =>
                    $charge->id,

                'provider' =>
                    $provider,

                'method' =>
                    $method,

                'status' =>
                    $result->status,

                'amount' =>
                    $charge->total,

                'currency' =>
                    $charge->currency,

                'external_id' =>
                    $result->externalId,

                'provider_reference' =>
                    $result
                        ->providerReference,

                'entity' =>
                    $result->entity,

                'reference' =>
                    $result->reference,

                'expires_at' =>
                    $result->expiresAt,

                'metadata' =>
                    $result->metadata,
            ]);

        return $payment->setRelation('charge', $charge);
    }

    /** Internal only. No payment provider is invoked. */
    public function settleFreeInitialCheckout(string $chargeId, string $code): BillingPayment
    {
        return $this->settleFreeSubscriptionCheckout($chargeId, $code, false);
    }

    public function settleFreeRenewal(string $chargeId, string $code): BillingPayment
    {
        return $this->settleFreeSubscriptionCheckout($chargeId, $code, true);
    }

    private function settleFreeSubscriptionCheckout(
        string $chargeId, string $code, bool $renewal
    ): BillingPayment {
        $code = strtoupper(trim($code));
        $reject = static function (string $message): never {
            throw ValidationException::withMessages(['coupon_code' => $message]);
        };

        if (! config('billing.coupons.enabled', false)) {
            $reject('Os cupoes estao desativados.');
        }

        return DB::transaction(function () use ($chargeId, $code, $reject, $renewal): BillingPayment {
            $coupon = \App\Models\SaasCoupon::query()->where('code', $code)
                ->lockForUpdate()->first();
            if (! $coupon) {
                $reject('Cupao inexistente.');
            }

            $initial = BillingCharge::query()->findOrFail($chargeId);
            if ($initial->source_type !== BillingCharge::SOURCE_SAAS_SUBSCRIPTION) {
                $reject('A liquidacao gratuita exige uma subscricao SaaS.');
            }

            $subscription = SaasSubscription::query()->lockForUpdate()
                ->findOrFail($initial->source_id);
            $charge = BillingCharge::query()->lockForUpdate()->findOrFail($chargeId);

            if ($charge->source_type !== BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
                $charge->source_id !== $subscription->id ||
                ! $subscription->tenant_id ||
                $charge->tenant_id !== $subscription->tenant_id ||
                data_get($charge->metadata, 'initial_checkout') !== !$renewal ||
                (bool) data_get($charge->metadata, 'renewal', false) !== $renewal ||
                data_get($charge->metadata, $renewal ? 'renewal_coupon_code' : 'initial_coupon_code') !== $code) {
                $reject('Cobranca incompativel com o cupao e o tipo de contratacao.');
            }

            $payments = $charge->payments()->lockForUpdate()->get();

            $bound = \App\Models\SaasCouponRedemption::query()
                ->where('billing_charge_id', $charge->id)
                ->lockForUpdate()
                ->first();

            if ($charge->status === BillingCharge::STATUS_PAID) {
                $payment = $payments->first();

                if ($payments->count() === 1 && $payment && $bound &&
                    $bound->saas_coupon_id === $coupon->id &&
                    $bound->status === \App\Models\SaasCouponRedemption::STATUS_REDEEMED &&
                    data_get($bound->metadata, 'settlement_payment_id') === $payment->id &&
                    data_get($bound->metadata, 'settlement_kind') === 'free_coupon' &&
                    $payment->provider === 'internal_coupon' &&
                    $payment->method === 'coupon' &&
                    $payment->status === BillingPayment::STATUS_PAID &&
                    $payment->paid_at !== null &&
                    $charge->paid_at !== null &&
                    (string) $payment->amount === '0.00' &&
                    (string) $charge->total === '0.00') {
                    return $payment->load('charge');
                }

                $reject('Cobranca ja liquidada por outro procedimento.');
            }

            $now = now();
            $periodEnd = $subscription->current_period_ends_at;
            $trialEnd = $subscription->trial_ends_at;

            if ($renewal) {
                $eligibleState = match ($subscription->status) {
                    SaasSubscription::STATUS_ACTIVE => $periodEnd !== null && $periodEnd->lte($now),
                    SaasSubscription::STATUS_PAST_DUE => $periodEnd !== null
                        ? $periodEnd->lte($now)
                        : ($trialEnd !== null && $trialEnd->lte($now)),
                    SaasSubscription::STATUS_TRIALING => $trialEnd !== null && $trialEnd->lte($now),
                    default => false,
                };

                if (!$eligibleState || $periodEnd?->gt($now) ||
                    data_get($charge->metadata, 'previous_period_end') !== $periodEnd?->toIso8601String() ||
                    (string) data_get($charge->metadata, 'plan_id') !== (string) $subscription->saas_plan_id ||
                    data_get($charge->metadata, 'billing_cycle') !== $subscription->billing_cycle) {
                    $reject('Periodo ou plano incompativel com renovacao gratuita.');
                }

                $other = BillingCharge::query()
                    ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
                    ->where('source_id', $subscription->id)
                    ->where('id', '<>', $charge->id)
                    ->where('status', BillingCharge::STATUS_PENDING)
                    ->lockForUpdate()->first(['id']);

                if ($other !== null) {
                    $reject('Existe outra cobranca pendente para esta subscricao.');
                }
            } else {
                $eligibleState = $subscription->status === SaasSubscription::STATUS_PENDING_PAYMENT &&
                    $subscription->current_period_starts_at === null &&
                    $periodEnd === null &&
                    data_get($subscription->metadata, 'checkout_required') === true;
            }

            if ($charge->status !== BillingCharge::STATUS_PENDING ||
                $charge->paid_at !== null ||
                $payments->isNotEmpty() ||
                $bound ||
                !$eligibleState ||
                ! in_array($subscription->billing_cycle, [
                    SaasSubscription::BILLING_MONTHLY,
                    SaasSubscription::BILLING_YEARLY,
                ], true) ||
                $subscription->cancels_at !== null ||
                $subscription->canceled_at !== null ||
                $coupon->max_redemptions !== 1 ||
                $coupon->max_per_customer !== 1) {
                $reject('Subscricao ou cupao nao elegivel para liquidacao gratuita.');
            }

            app(CouponBillingCycleIdentityService::class)
                ->subscription($charge, $subscription);

            $at = \Carbon\CarbonImmutable::now('UTC');

            try {
                $record = app(CouponReservationService::class)
                    ->reserveForCharge($code, $chargeId, $at);
            } catch (\InvalidArgumentException $exception) {
                $reject($exception->getMessage());
            }

            $record = \App\Models\SaasCouponRedemption::query()
                ->lockForUpdate()
                ->findOrFail($record->id);

            $active = \App\Models\SaasCouponRedemption::query()
                ->where('saas_coupon_id', $coupon->id)
                ->where(function ($query) use ($at): void {
                    $query->where(
                        'status',
                        \App\Models\SaasCouponRedemption::STATUS_REDEEMED
                    )->orWhere(function ($hold) use ($at): void {
                        $hold->where(
                            'status',
                            \App\Models\SaasCouponRedemption::STATUS_RESERVED
                        )->where(function ($q) use ($at): void {
                            $q->whereNotNull('billing_charge_id')
                                ->orWhere('reserved_until', '>', $at);
                        });
                    });
                })
                ->lockForUpdate()
                ->get();

            if ($active->count() !== 1 ||
                $active->first()->id !== $record->id ||
                $record->status !== \App\Models\SaasCouponRedemption::STATUS_RESERVED ||
                $record->billing_charge_id !== null ||
                $record->reserved_until === null ||
                $record->reserved_until->lte($at) ||
                $record->saas_coupon_id !== $coupon->id ||
                $record->source_type !== $charge->source_type ||
                $record->source_id !== $charge->source_id ||
                $record->customer_type !== 'tenant' ||
                $record->customer_id !== $charge->tenant_id ||
                $record->currency !== 'EUR' ||
                data_get($record->metadata, 'purchase_key') !== 'charge:' . $charge->id) {
                $reject('Reserva gratuita incompativel.');
            }

            $previous = BillingCharge::query()
                ->where('tenant_id', $subscription->tenant_id)
                ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
                ->where('status', BillingCharge::STATUS_PAID)
                ->lockForUpdate()
                ->get()
                ->count();

            try {
                $quote = app(CouponEligibilityService::class)->quote(
                    $coupon,
                    \App\Models\SaasCoupon::SCOPE_SAAS,
                    (string) $charge->subtotal,
                    'EUR',
                    0,
                    0,
                    $previous,
                    $at
                );
            } catch (\InvalidArgumentException $exception) {
                $reject($exception->getMessage());
            }

            if ((!$renewal && $previous !== 0) ||
                $quote['total'] !== '0.00' ||
                $quote['subtotal'] !== (string) $record->subtotal_amount ||
                $quote['discount'] !== (string) $record->discount_amount) {
                $reject('A liquidacao gratuita exige desconto integral validado.');
            }

            $payment = BillingPayment::create([
                'billing_charge_id' => $charge->id,
                'provider' => 'internal_coupon',
                'method' => 'coupon',
                'status' => BillingPayment::STATUS_PAID,
                'amount' => '0.00',
                'currency' => 'EUR',
                'paid_at' => $now,
                'metadata' => [
                    'settlement_kind' => 'free_coupon',
                    'coupon_redemption_id' => $record->id,
                ],
            ]);

            $charge->discount = $quote['discount'];
            $charge->total = '0.00';
            $charge->status = BillingCharge::STATUS_PAID;
            $charge->paid_at = $now;

            $charge->metadata = array_merge(
                $charge->metadata ?? [],
                ['settlement_kind' => 'free_coupon']
            );

            $charge->save();

            $record->billing_charge_id = $charge->id;
            $record->status = \App\Models\SaasCouponRedemption::STATUS_REDEEMED;
            $record->redeemed_at = $now;

            $record->metadata = array_merge($record->metadata ?? [], [
                'bound_at' => $now->toIso8601String(),
                'coupon_code_snapshot' => $coupon->code,
                'discount_type_snapshot' => $coupon->discount_type,
                'discount_value_snapshot' => (string) $coupon->discount_value,
                'settlement_kind' => 'free_coupon',
                'settlement_payment_id' => $payment->id,
                'settlement_confirmed_at' => $now->toIso8601String(),
            ]);

            $record->save();

            $this->applyPaidCharge($charge, $payment, $now);

            $subscription->refresh();

            if ($subscription->status !== SaasSubscription::STATUS_ACTIVE ||
                $subscription->current_period_starts_at === null ||
                $subscription->current_period_ends_at === null ||
                ! $subscription->current_period_ends_at
                    ->gt($subscription->current_period_starts_at)) {
                $reject('Falha na ativacao da subscricao.');
            }

            return $payment->refresh()->load('charge');
        }, 3);
    }

    /** Internal: call only within the transaction that changes these records. */
    public static function lockPaymentContext(string $paymentId, bool $lockSource = false): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Payment context requires a transaction.');
        }

        // Discovery only. Never use these snapshots to authorize a mutation.
        $hint = BillingPayment::query()->useWritePdo()->findOrFail($paymentId);
        $initial = BillingCharge::query()->useWritePdo()->findOrFail($hint->billing_charge_id);

        if ($lockSource) {
            if ($initial->source_type === BillingCharge::SOURCE_SAAS_SUBSCRIPTION) {
                SaasSubscription::query()->lockForUpdate()->find($initial->source_id);
            } elseif ($initial->source_type === BillingCharge::SOURCE_AD_ORDER) {
                AdOrder::query()->lockForUpdate()->find($initial->source_id);
            }
        }

        $charge = BillingCharge::query()->lockForUpdate()->findOrFail($initial->id);
        $payment = BillingPayment::query()->lockForUpdate()->findOrFail($paymentId);

        if ($payment->billing_charge_id !== $charge->id ||
            $charge->source_type !== $initial->source_type ||
            $charge->source_id !== $initial->source_id ||
            $charge->tenant_id !== $initial->tenant_id) {
            throw ValidationException::withMessages([
                'payment' => 'Identidade da cobranca alterada durante a operacao.',
            ]);
        }

        $payment->setRelation('charge', $charge);

        return [$payment, $charge];
    }

    public function confirmPaid(
        BillingPayment $payment,
        array $metadata = []
    ): BillingPayment {
        return $this->confirmPayment($payment, $metadata, false);
    }

    private function confirmPayment(
        BillingPayment $payment,
        array $metadata,
        bool $simulation
    ): BillingPayment {
        return DB::transaction(
            function () use (
                $payment,
                $metadata,
                $simulation
            ): BillingPayment {
                [$lockedPayment, $charge] = self::lockPaymentContext($payment->id, true);

                $this->assertConventionalSettlement($lockedPayment, $charge);

                // Validate the evidence again after acquiring the locks.
                // These checks are independent of the coupon feature flag.
                foreach (['billing_charge_id', 'provider', 'method',
                    'external_id', 'provider_reference', 'entity', 'reference'] as $field) {
                    if (($payment->getAttributes()[$field] ?? null) !==
                        ($lockedPayment->getAttributes()[$field] ?? null)) {
                        throw ValidationException::withMessages([
                            'payment' => 'Identidade do pagamento alterada.',
                        ]);
                    }
                }

                if ((string) $payment->amount !== (string) $lockedPayment->amount ||
                    $payment->currency !== $lockedPayment->currency ||
                    (string) $lockedPayment->amount !== (string) $charge->total ||
                    $lockedPayment->currency !== $charge->currency) {
                    throw ValidationException::withMessages([
                        'payment' => 'Montante ou moeda do pagamento incompativel.',
                    ]);
                }

                if ($charge->payments()->where('status', BillingPayment::STATUS_PAID)
                    ->where('id', '<>', $lockedPayment->id)
                    ->lockForUpdate()->first(['id']) !== null) {
                    throw ValidationException::withMessages([
                        'payment' => 'A cobranca ja possui outro pagamento liquidado.',
                    ]);
                }

                if ($simulation && (
                    !config('billing.providers.ifthenpay.sandbox', true) ||
                    !(bool) data_get($lockedPayment->metadata, 'mock', false)
                )) {
                    throw ValidationException::withMessages([
                        'payment' => 'A simulação apenas está disponível para pagamentos MOCK em sandbox.',
                    ]);
                }

                if (
                    $lockedPayment->status ===
                    BillingPayment::STATUS_PAID
                ) {
                    if (config('billing.coupons.enabled', false)) {
                        app(CouponRedemptionSettlementService::class)
                            ->settle($lockedPayment->id);
                    }

                    return $lockedPayment;
                }

                if (
                    $lockedPayment->status !==
                    BillingPayment::STATUS_PENDING
                ) {
                    throw ValidationException::withMessages([
                        'payment' =>
                            'O pagamento não está pendente.',
                    ]);
                }

                if (
                    ! in_array(
                        $charge->status,
                        [
                            BillingCharge::STATUS_PENDING,
                            BillingCharge::STATUS_PAID,
                        ],
                        true
                    )
                ) {
                    throw ValidationException::withMessages([
                        'charge' =>
                            'A cobrança não pode ser confirmada.',
                    ]);
                }

                $now =
                    now();

                $paymentMetadata =
                    $lockedPayment->metadata
                    ?? [];

                if (!$simulation || config('billing.coupons.enabled', false)) {
                    $paymentMetadata['ifthenpay_callback'] = $metadata;
                }

                $lockedPayment->status =
                    BillingPayment::STATUS_PAID;

                $lockedPayment->paid_at =
                    $now;

                $lockedPayment->metadata =
                    $paymentMetadata;

                $lockedPayment->save();

                $chargeWasPending =
                    $charge->status !== BillingCharge::STATUS_PAID;

                if ($chargeWasPending) {
                    $charge->status =
                        BillingCharge::STATUS_PAID;

                    $charge->paid_at =
                        $now;

                    $charge->save();
                }

                // Executado na mesma transacao financeira.
                // Uma falha reverte o pagamento e a cobranca.
                if (config('billing.coupons.enabled', false)) {
                    app(CouponRedemptionSettlementService::class)
                        ->settle($lockedPayment->id);
                }

                // Ativar o servico apenas depois de
                // validar a liquidacao do cupao.
                if ($chargeWasPending) {
                    $this->applyPaidCharge(
                        $charge,
                        $lockedPayment,
                        $now
                    );
                }

                return $lockedPayment
                    ->refresh()
                    ->load(
                        'charge'
                    );
            }
        );
    }

    public function simulatePaid(
        BillingPayment $payment
    ): BillingPayment {
        return $this->confirmPayment($payment, [], true);
    }

    private function assertConventionalSettlement(
        BillingPayment $payment,
        ?BillingCharge $charge
    ): void {
        if (
            $charge === null ||
            $payment->provider === 'internal_coupon' ||
            $payment->method === 'coupon' ||
            data_get($payment->metadata, 'settlement_kind') === 'free_coupon' ||
            data_get($charge->metadata, 'settlement_kind') === 'free_coupon' ||
            (float) $payment->amount <= 0 ||
            (float) $charge->total <= 0
        ) {
            throw ValidationException::withMessages([
                'payment' =>
                    'A confirmacao convencional exige uma cobranca monetaria positiva.',
            ]);
        }
    }

    private function applyPaidCharge(
        BillingCharge $charge,
        BillingPayment $payment,
        CarbonInterface $paidAt
    ): void {
        if (
            $charge->source_type ===
            BillingCharge::SOURCE_SAAS_SUBSCRIPTION
        ) {
            $subscription = SaasSubscription::query()
                    ->lockForUpdate()
                    ->find($charge->source_id);

            $isRenewal = (bool) data_get(
                $charge->metadata,
                'renewal',
                false
            );

            if (
                $isRenewal &&
                (
                    !$subscription ||
                    (string) $subscription->tenant_id !==
                        (string) $charge->tenant_id ||
                    in_array($subscription->status, [
                        SaasSubscription::STATUS_SUSPENDED,
                        SaasSubscription::STATUS_CANCELED,
                    ], true) ||
                    (
                        $subscription->status ===
                            SaasSubscription::STATUS_ACTIVE &&
                        $subscription->current_period_ends_at?->isFuture()
                    )
                )
            ) {
                throw ValidationException::withMessages([
                    'subscription' =>
                        'Esta renovação não pode ser ativada.',
                ]);
            }

            if (
                $subscription &&
                (string) $subscription->tenant_id ===
                    (string) $charge->tenant_id
            ) {
                if ($isRenewal) {
                    $subscription->current_period_starts_at = $paidAt;
                    $subscription->current_period_ends_at =
                        $this->periodEnd(
                            $paidAt,
                            $subscription->billing_cycle
                        );
                    $subscription->trial_ends_at = null;
                } elseif (
                    $subscription->status ===
                        SaasSubscription::STATUS_PENDING_PAYMENT
                ) {
                    if (
                        $subscription->current_period_starts_at !== null ||
                        $subscription->current_period_ends_at !== null
                    ) {
                        throw ValidationException::withMessages([
                            'billing_cycle' =>
                                'Período inicial inconsistente.',
                        ]);
                    }

                    $subscription->starts_at = $paidAt;
                    $subscription->current_period_starts_at = $paidAt;
                    $subscription->current_period_ends_at =
                        $this->periodEnd(
                            $paidAt,
                            $subscription->billing_cycle
                        );
                }

                $subscription->status =
                    SaasSubscription::STATUS_ACTIVE;

                $subscription->save();
            }

            return;
        }

        if (
            $charge->source_type ===
            BillingCharge::SOURCE_AD_ORDER
        ) {
            $order =
                AdOrder::query()
                    ->lockForUpdate()
                    ->find(
                        $charge->source_id
                    );

            if (! $order) {
                return;
            }

            $order->status =
                AdOrder::STATUS_PAID;

            $order->paid_at =
                $paidAt;

            $order->save();

            $order->payments()
                ->updateOrCreate(
                    [
                        'provider' =>
                            $payment->provider,

                        'provider_reference' =>
                            $payment
                                ->provider_reference,
                    ],
                    [
                        'status' =>
                            'paid',

                        'amount' =>
                            $payment->amount,

                        'currency' =>
                            $payment->currency,

                        'paid_at' =>
                            $paidAt,

                        'metadata' => [
                            'billing_payment_id' =>
                                $payment->id,

                            'mock' =>
                                (bool) data_get(
                                    $payment->metadata,
                                    'mock',
                                    false
                                ),
                        ],
                    ]
                );

            if ($order->campaign_id) {
                $order
                    ->campaign()
                    ->update([
                        'payment_status' =>
                            'paid',
                    ]);
            }
        }
    }

    private function periodEnd(
        CarbonInterface $start,
        string $billingCycle
    ): CarbonInterface {
        return $billingCycle ===
            SaasSubscription::BILLING_YEARLY
                ? $start
                    ->copy()
                    ->addYear()
                : $start
                    ->copy()
                    ->addMonth();
    }

    private function number(
        string $prefix
    ): string {
        return sprintf(
            '%s-%s-%s',
            $prefix,
            now()->format('Ym'),
            Str::upper(
                substr(
                    (string) Str::ulid(),
                    -8
                )
            )
        );
    }
}