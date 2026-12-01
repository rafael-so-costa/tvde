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
        $charge = DB::transaction(function () use ($subscription): BillingCharge {
            $current = SaasSubscription::query()
                ->lockForUpdate()
                ->findOrFail($subscription->id);

            \App\Services\SaasAdvancePaymentService::guardMutation(
                $current,
                'issue'
            );

            return $this->subscriptionCharge($current);
        });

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
        if ($subscription->billingCharges()
            ->where('status', BillingCharge::STATUS_PENDING)
            ->where(
                'metadata->credit_settlement->kind',
                'partial_credit'
            )
            ->useWritePdo()
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'credit' =>
                    'Existe uma cobrança de pagamento misto pendente.',
            ]);
        }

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

            if (\App\Services\SaasAdvancePaymentService::isAdvance($current)) {
                throw ValidationException::withMessages([
                    'payment' =>
                        'Utilize o fluxo de emissão antecipada.',
                ]);
            }

            return $this->issueLockedPayment($current, $provider, $method);
        }, 1);
    }

    public function createAdvancePayment(
        BillingCharge $charge,
        string $token
    ): BillingPayment {
        $reject = static function (): never {
            throw ValidationException::withMessages([
                'payment' =>
                    'Emissão antecipada indisponível ou já iniciada.',
            ]);
        };

        $validate = static function (
            BillingCharge $current
        ) use ($reject): void {
            $key = trim((string) config(
                'billing.providers.ifthenpay.mb_key',
                ''
            ));

            if (
                !\App\Services\SaasAdvancePaymentService::isAdvance($current) ||
                $current->status !== BillingCharge::STATUS_PENDING ||
                $current->paid_at ||
                $current->payments()->lockForUpdate()->first() ||
                $key === '' ||
                !config('billing.providers.ifthenpay.enabled') ||
                data_get(
                    $current->metadata,
                    'advance_issuance.mb_key_hash'
                ) !== hash_hmac(
                    'sha256',
                    $key,
                    (string) config('app.key')
                ) ||
                data_get(
                    $current->metadata,
                    'advance_issuance.sandbox'
                ) !== (bool) config(
                    'billing.providers.ifthenpay.sandbox',
                    true
                )
            ) {
                $reject();
            }
        };

        // Persist the one-time claim BEFORE any external request.

        DB::transaction(function () use (
            $charge,
            $token,
            $reject,
            $validate
        ): void {

            $current = BillingCharge::query()
                ->lockForUpdate()
                ->findOrFail($charge->id);

            $validate($current);

            $meta = $current->metadata;

            if (
                data_get(
                    $meta,
                    'advance_issuance.state'
                ) !== 'prepared' ||
                data_get(
                    $meta,
                    'advance_issuance.token_hash'
                ) !== hash('sha256', $token)
            ) {
                $reject();
            }

            $meta['advance_issuance']['state'] =
                'started';

            $meta['advance_issuance']['started_at'] =
                now()->toIso8601String();

            unset(
                $meta['advance_issuance']['token_hash']
            );

            $current->metadata = $meta;
            $current->save();

        }, 1);

        // An exception rolls back the payment,
        // not the already committed issuance claim.

        return DB::transaction(function () use (
            $charge,
            $reject,
            $validate
        ): BillingPayment {

            $current = BillingCharge::query()
                ->lockForUpdate()
                ->findOrFail($charge->id);

            $validate($current);

            if (
                data_get(
                    $current->metadata,
                    'advance_issuance.state'
                ) !== 'started'
            ) {
                $reject();
            }

            $payment = $this->issueLockedPayment(
                $current,
                'ifthenpay',
                BillingPayment::METHOD_MULTIBANCO
            );

            $meta = $current->metadata;

            $meta['advance_issuance']['state'] =
                'issued';

            $meta['advance_issuance']['issued_at'] =
                now()->toIso8601String();

            $current->metadata = $meta;
            $current->save();

            return $payment->setRelation(
                'charge',
                $current
            );

        }, 1);
    }

    /** Internal: no route is exposed until settlement is integrated. */
    public function createPartialCreditPayment(BillingCharge $charge): BillingPayment
    {
        if (DB::transactionLevel() !== 0 && !app()->environment('testing')) {
            $this->rejectPartialIssue('A emissão exige uma transação independente.');
        }

        $wallet = app(SaasCreditAllocationService::class);

        $adapter = $this->providers->get('ifthenpay');

        if (!$adapter instanceof IfthenpayProvider) {
            $this->rejectPartialIssue('Adaptador de pagamento misto incompatível.');
        }

        [$claimed, $existing] = DB::transaction(
            function () use ($charge, $wallet): array {

                [$c, $amount, $hash] =
                    $this->lockPartialIssueContext($charge);

                $state = data_get(
                    $c->metadata,
                    'credit_issuance.state'
                );

                $payments = $c->payments()
                    ->lockForUpdate()
                    ->get();

                $wallet->assertPartialReservation($c);

                // Replay only a fully valid existing reference.

                if ($state === 'issued' && $payments->count() === 1) {

                    $p = $payments->first();

                    if (
                        $p->provider === 'ifthenpay' &&
                        $p->method === BillingPayment::METHOD_MULTIBANCO &&
                        $p->status === BillingPayment::STATUS_PENDING &&
                        !$p->paid_at &&
                        $p->currency === 'EUR' &&
                        (string) $p->amount === $amount &&
                        $p->provider_reference === $c->number &&
                        preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', (string) $p->external_id) &&
                        preg_match('/\A[0-9]{5}\z/', (string) $p->entity) &&
                        preg_match('/\A[0-9]{9}\z/', (string) $p->reference) &&
                        $p->expires_at?->isFuture() === true &&
                        data_get($p->metadata, 'payment_kind') === 'partial_credit_external' &&
                        data_get($p->metadata, 'mock') === false &&
                        data_get($p->metadata, 'sandbox') === false &&
                        data_get($c->metadata, 'credit_issuance.mb_key_hash') === $hash &&
                        data_get($c->metadata, 'credit_issuance.sandbox') === false &&
                        filled(data_get($c->metadata, 'credit_issuance.started_at')) &&
                        filled(data_get($c->metadata, 'credit_issuance.issued_at'))
                    ) {
                        return [
                            $c,
                            $p->setRelation('charge', $c),
                        ];
                    }

                    $this->rejectPartialIssue(
                        'Referência existente incompatível ou expirada. Reserva preservada.'
                    );
                }

                if (
                    $state !== 'prepared' ||
                    $payments->isNotEmpty() ||
                    !filled(data_get($c->metadata, 'credit_issuance.prepared_at')) ||
                    data_get($c->metadata, 'credit_issuance.started_at') !== null
                ) {
                    $this->rejectPartialIssue(
                        'Emissão já iniciada ou incompatível. Reserva preservada.'
                    );
                }

                $meta = $c->metadata;

                $meta['credit_issuance']['state'] =
                    'started';

                $meta['credit_issuance']['started_at'] =
                    now()->toIso8601String();

                $meta['credit_issuance']['mb_key_hash'] =
                    $hash;

                $meta['credit_issuance']['sandbox'] =
                    false;

                $c->metadata = $meta;

                $c->save();

                return [
                    $c->refresh(),
                    null,
                ];

            },
            1
        );

        if ($existing) {
            return $existing;
        }

        // The claim above is committed before the provider request.
        // Never repeat a started request, even if the response is lost.

        return DB::transaction(
            function () use (
                $claimed,
                $wallet,
                $adapter
            ): BillingPayment {

                [$c, $amount, $hash] =
                    $this->lockPartialIssueContext($claimed);

                if (
                    $c->getAttributes() !== $claimed->getAttributes() ||
                    data_get($c->metadata, 'credit_issuance.state') !== 'started' ||
                    data_get($c->metadata, 'credit_issuance.mb_key_hash') !== $hash ||
                    $c->payments()->lockForUpdate()->first()
                ) {
                    $this->rejectPartialIssue(
                        'Emissão alterada. Reserva preservada.'
                    );
                }

                $wallet->assertPartialReservation($c);

                try {

                    $result = $adapter->createPartialPayment($c);

                } catch (\Throwable) {

                    // Do not expose provider response bodies
                    // or integration credentials.

                    throw new \RuntimeException(
                        'Emissão Multibanco incerta. Reserva preservada.'
                    );
                }

                if (
                    $result->status !== BillingPayment::STATUS_PENDING ||
                    $result->providerReference !== $c->number ||
                    !preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', (string) $result->externalId) ||
                    !preg_match('/\A[0-9]{5}\z/', (string) $result->entity) ||
                    !preg_match('/\A[0-9]{9}\z/', (string) $result->reference) ||
                    $result->expiresAt?->isFuture() !== true ||
                    data_get($result->metadata, 'mock') !== false ||
                    data_get($result->metadata, 'sandbox') !== false ||
                    BillingPayment::query()
                        ->where('provider', 'ifthenpay')
                        ->where(
                            fn ($q) => $q
                                ->where('external_id', $result->externalId)
                                ->orWhere('provider_reference', $c->number)
                                ->orWhere(
                                    fn ($q) => $q
                                        ->where('entity', $result->entity)
                                        ->where('reference', $result->reference)
                                )
                        )
                        ->lockForUpdate()
                        ->first()
                ) {
                    throw new \RuntimeException(
                        'Identidade externa incompatível. Reserva preservada.'
                    );
                }

                // Persist only the external amount.
                // The original charge retains its complete total.

                $p = BillingPayment::create([
                    'billing_charge_id' => $c->id,
                    'provider' => 'ifthenpay',
                    'method' => BillingPayment::METHOD_MULTIBANCO,
                    'status' => BillingPayment::STATUS_PENDING,
                    'amount' => $amount,
                    'currency' => 'EUR',
                    'external_id' => $result->externalId,
                    'provider_reference' => $result->providerReference,
                    'entity' => $result->entity,
                    'reference' => $result->reference,
                    'expires_at' => $result->expiresAt,

                    'metadata' => [
                        'payment_kind' => 'partial_credit_external',
                        'order_id' => $result->providerReference,
                        'request_id' => $result->externalId,
                        'mock' => false,
                        'sandbox' => false,
                    ],
                ]);

                $meta = $c->metadata;

                $meta['credit_issuance']['state'] =
                    'issued';

                $meta['credit_issuance']['issued_at'] =
                    now()->toIso8601String();

                $c->metadata = $meta;

                $c->save();

                return $p->setRelation('charge', $c);

            },
            1
        );
    }

    private function lockPartialIssueContext(BillingCharge $charge): array
    {
        abort_unless(
            config('billing.credits.enabled', false) === true &&
            config('billing.credits.spending_enabled', false) === true &&
            config('billing.credits.partial_enabled', false) === true,
            503
        );

        $key = trim((string) config(
            'billing.providers.ifthenpay.mb_key',
            ''
        ));

        $appKey = (string) config('app.key');

        if (
            $key === '' ||
            $appKey === '' ||
            !config('billing.providers.ifthenpay.enabled') ||
            config('billing.providers.ifthenpay.sandbox', true) !== false
        ) {
            $this->rejectPartialIssue(
                'Integração Multibanco mista indisponível.'
            );
        }

        // Lock order:
        // subscription -> charge -> payments -> wallet.

        $s = SaasSubscription::query()
            ->lockForUpdate()
            ->findOrFail($charge->source_id);

        $c = BillingCharge::query()
            ->lockForUpdate()
            ->findOrFail($charge->id);

        $credit = data_get(
            $c->metadata,
            'credit_settlement.amount_cents'
        );

        $external = data_get(
            $c->metadata,
            'credit_settlement.external_cents'
        );

        $total = data_get(
            $c->metadata,
            'credit_settlement.total_cents'
        );

        $at = now();

        $eligible = match ($s->status) {

            SaasSubscription::STATUS_TRIALING =>
                $s->trial_ends_at?->lte($at) === true,

            SaasSubscription::STATUS_ACTIVE =>
                $s->current_period_ends_at?->lte($at) === true,

            SaasSubscription::STATUS_PAST_DUE =>
                $s->current_period_ends_at !== null
                    ? $s->current_period_ends_at->lte($at)
                    : $s->trial_ends_at?->lte($at) === true,

            default => false,
        };

        if (
            !$eligible ||
            $s->cancels_at ||
            $s->canceled_at ||
            $s->trial_ends_at?->isFuture() ||
            (
                $s->status !== SaasSubscription::STATUS_TRIALING &&
                $s->current_period_ends_at?->isFuture()
            ) ||
            (bool) data_get($s->metadata, 'checkout_required', false) ||
            !$c->tenant_id ||
            $c->tenant_id !== $s->tenant_id ||
            $c->tenant_id !== $charge->tenant_id ||
            $c->source_id !== $s->id ||
            $c->source_type !== BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
            $c->status !== BillingCharge::STATUS_PENDING ||
            $c->paid_at ||
            $c->currency !== 'EUR' ||
            $s->currency !== 'EUR' ||
            !preg_match('/\ASAAS-[A-F0-9]{20}\z/', $c->number) ||
            data_get($c->metadata, 'renewal') !== true ||
            data_get($c->metadata, 'initial_checkout') !== false ||
            data_get($c->metadata, 'advance_payment') ||
            data_get($c->metadata, 'advance_issuance') !== null ||
            data_get($c->metadata, 'settlement_kind') !== null ||
            data_get($c->metadata, 'credit_settlement.version') !== 1 ||
            data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
            !Str::isUuid((string) data_get($c->metadata, 'credit_settlement.request_id')) ||
            data_get($c->metadata, 'plan_id') !== $s->saas_plan_id ||
            data_get($c->metadata, 'billing_cycle') !== $s->billing_cycle ||
            !in_array($s->billing_cycle, ['monthly', 'yearly'], true) ||
            data_get($c->metadata, 'credit_settlement.origin_status') !== $s->status ||
            data_get($c->metadata, 'credit_settlement.trial_end') !==
                $s->trial_ends_at?->toIso8601String() ||
            data_get($c->metadata, 'credit_settlement.previous_period_start') !==
                $s->current_period_starts_at?->toIso8601String() ||
            data_get($c->metadata, 'previous_period_end') !==
                $s->current_period_ends_at?->toIso8601String() ||
            (string) $c->total !== (string) $s->price_amount ||
            (string) $c->subtotal !== (string) $c->total ||
            (string) $c->discount !== '0.00' ||
            !$c->period_start ||
            !$c->period_end ||
            $c->period_start->gt($at) ||
            !$c->period_end->equalTo(
                $this->periodEnd($c->period_start, $s->billing_cycle)
            ) ||
            !$c->due_at ||
            $c->due_at->lte($at) ||
            !preg_match('/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/', (string) $c->total, $m) ||
            !is_int($total) ||
            (int) $m[1] * 100 + (int) $m[2] !== $total ||
            !is_int($credit) ||
            !is_int($external) ||
            $credit <= 0 ||
            $external <= 0 ||
            $credit >= $total ||
            $external !== $total - $credit
        ) {
            $this->rejectPartialIssue(
                'Condições comerciais de emissão mista incompatíveis.'
            );
        }

        if (
            BillingCharge::query()
                ->where('tenant_id', $c->tenant_id)
                ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
                ->where('id', '<>', $c->id)
                ->where('status', BillingCharge::STATUS_PENDING)
                ->lockForUpdate()
                ->first() ||

            \App\Models\SaasCouponRedemption::query()
                ->where('billing_charge_id', $c->id)
                ->lockForUpdate()
                ->first()
        ) {
            $this->rejectPartialIssue(
                'Cobrança concorrente ou cupão incompatível.'
            );
        }

        return [
            $c,

            sprintf(
                '%d.%02d',
                intdiv($external, 100),
                $external % 100
            ),

            hash_hmac('sha256', $key, $appKey),
        ];
    }

    private function rejectPartialIssue(string $message): never
    {
        throw ValidationException::withMessages([
            'payment' => $message,
        ]);
    }

    private function issueLockedPayment(
        BillingCharge $charge,
        string $provider,
        string $method
    ): BillingPayment {
        if (
            data_get($charge->metadata, 'credit_settlement') !== null ||
            $provider === 'internal_credit' ||
            $method === 'credit'
        ) {
            throw ValidationException::withMessages([
                'payment' =>
                    'A cobrança exige o fluxo próprio de liquidação por créditos.',
            ]);
        }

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
    public function settleFullCreditRenewal(
        BillingCharge $charge
    ): BillingPayment {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException(
                'Liquidação exige uma transação financeira.'
            );
        }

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

        return DB::transaction(
            function () use (
                $charge,
                $reject
            ): BillingPayment {

                $s = SaasSubscription::query()
                    ->lockForUpdate()
                    ->findOrFail($charge->source_id);

                $c = BillingCharge::query()
                    ->lockForUpdate()
                    ->findOrFail($charge->id);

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

                if (
                    !$eligible ||
                    $s->cancels_at ||
                    $s->canceled_at ||
                    $s->trial_ends_at?->isFuture() ||
                    (
                        $s->status !== SaasSubscription::STATUS_TRIALING &&
                        $s->current_period_ends_at?->isFuture()
                    ) ||
                    (bool) data_get($s->metadata, 'checkout_required', false) ||
                    !$c->tenant_id ||
                    $c->tenant_id !== $s->tenant_id ||
                    $c->source_id !== $s->id ||
                    $c->source_type !== BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
                    $c->status !== BillingCharge::STATUS_PENDING ||
                    $c->paid_at ||
                    $c->currency !== 'EUR' ||
                    $s->currency !== 'EUR' ||
                    data_get($c->metadata, 'renewal') !== true ||
                    data_get($c->metadata, 'initial_checkout') !== false ||
                    data_get($c->metadata, 'advance_payment') ||
                    data_get($c->metadata, 'settlement_kind') !== null ||
                    data_get($c->metadata, 'plan_id') !== $s->saas_plan_id ||
                    data_get($c->metadata, 'billing_cycle') !== $s->billing_cycle ||
                    !in_array($s->billing_cycle, ['monthly', 'yearly'], true) ||
                    data_get($c->metadata, 'previous_period_end') !==
                        $s->current_period_ends_at?->toIso8601String() ||
                    (string) $c->total !== (string) $s->price_amount ||
                    !preg_match(
                        '/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/',
                        (string) $c->total,
                        $m
                    ) ||
                    !Str::isUuid(
                        (string) data_get(
                            $c->metadata,
                            'credit_settlement.request_id'
                        )
                    ) ||
                    !$c->period_start ||
                    !$c->period_end ||
                    $c->period_start->gt($at) ||
                    $c->period_start->lt($at->copy()->subMinute()) ||
                    !$c->period_end->equalTo(
                        $this->periodEnd(
                            $c->period_start,
                            $s->billing_cycle
                        )
                    )
                ) {
                    $reject(
                        'Condições comerciais incompatíveis com liquidação integral.'
                    );
                }

                $amount =
                    (int) $m[1] * 100 +
                    (int) $m[2];

                if (
                    $amount <= 0 ||
                    data_get(
                        $c->metadata,
                        'credit_settlement.amount_cents'
                    ) !== $amount
                ) {
                    $reject(
                        'A liquidação exige cobertura integral da cobrança.'
                    );
                }

                if (
                    BillingCharge::query()
                        ->where('tenant_id', $s->tenant_id)
                        ->where(
                            'source_type',
                            BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                        )
                        ->where('status', BillingCharge::STATUS_PENDING)
                        ->where('id', '<>', $c->id)
                        ->lockForUpdate()
                        ->first(['id'])
                ) {
                    $reject(
                        'Existe outra cobrança pendente.'
                    );
                }

                $wallet = app(
                    SaasCreditAllocationService::class
                );

                // Reservation verifies the complete amount,
                // currency, tenant and absence of other payments.

                $wallet->reserve($c);

                // Keep payment, charge and subscription
                // aligned with the prepared cycle.

                $paidAt = $c->period_start->copy();

                $p = BillingPayment::create([
                    'billing_charge_id' => $c->id,
                    'provider' => 'internal_credit',
                    'method' => 'credit',
                    'status' => BillingPayment::STATUS_PAID,
                    'amount' => $c->total,
                    'currency' => 'EUR',
                    'paid_at' => $paidAt,

                    'metadata' => [
                        'settlement_kind' => 'full_credit',
                        'credit_amount_cents' => $amount,
                        'mock' => false,
                        'sandbox' => false,
                    ],
                ]);

                $c->status =
                    BillingCharge::STATUS_PAID;

                $c->paid_at = $paidAt;

                $c->metadata = array_merge(
                    $c->metadata ?? [],
                    ['settlement_kind' => 'full_credit']
                );

                $c->save();

                // Everything remains in one transaction.

                $wallet->consumeFull($c);

                $this->applyPaidCharge(
                    $c,
                    $p,
                    $paidAt
                );

                $s->refresh();

                if (
                    $s->status !== SaasSubscription::STATUS_ACTIVE ||
                    !$s->current_period_starts_at?->equalTo($paidAt) ||
                    !$s->current_period_ends_at?->equalTo($c->period_end)
                ) {
                    $reject(
                        'Falha na ativação da subscrição.'
                    );
                }

                return $p->refresh()->load('charge');

            },
            1
        );
    }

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

            if (
                data_get(
                    $charge->metadata,
                    'credit_settlement'
                ) !== null
            ) {
                $reject(
                    'A cobrança está associada a uma liquidação por créditos.'
                );
            }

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

                if (
                    data_get(
                        $charge->metadata,
                        'credit_settlement.kind'
                    ) === 'partial_credit'
                ) {

                    if (
                        (string) $payment->amount !== (string) $lockedPayment->amount ||
                        $payment->currency !== $lockedPayment->currency
                    ) {
                        $this->rejectPartialIssue(
                            'Montante ou moeda do pagamento alterado.'
                        );
                    }

                    return $this->confirmPartialCredit(
                        $lockedPayment,
                        $charge,
                        $metadata,
                        $simulation
                    );
                }

                $this->assertConventionalSettlement($lockedPayment, $charge);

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

    /** A trusted callback is required; never create credit or a second payment. */
    private function confirmPartialCredit(
        BillingPayment $p,
        BillingCharge $c,
        array $evidence,
        bool $simulation
    ): BillingPayment {
        $reject = static function (string $message): never {
            throw ValidationException::withMessages([
                'payment' => $message,
            ]);
        };

        $credit = data_get(
            $c->metadata,
            'credit_settlement.amount_cents'
        );

        $external = data_get(
            $c->metadata,
            'credit_settlement.external_cents'
        );

        $total = data_get(
            $c->metadata,
            'credit_settlement.total_cents'
        );

        $decimal = static fn (int $n): string =>
            sprintf(
                '%d.%02d',
                intdiv($n, 100),
                $n % 100
            );

        $raw = $evidence['amount'] ?? null;

        $entityMatches =
            ($evidence['entity'] ?? null) === $p->entity;

        if ($p->entity === null) {

            $entityMatches =
                data_get(
                    $p->metadata,
                    'mixed_recovery.source'
                ) === 'backoffice_mixed_missing_reference' &&

                data_get(
                    $p->metadata,
                    'mixed_recovery.provider_entity'
                ) === 'MB' &&

                filled(data_get(
                    $p->metadata,
                    'mixed_recovery.verified_by_user_id'
                )) &&

                (
                    (
                        ($evidence['source'] ?? null) ===
                            'ifthenpay_reconciliation' &&

                        array_key_exists('entity', $evidence) &&

                        $evidence['entity'] === null &&

                        ($evidence['provider_entity'] ?? null) === 'MB'
                    ) ||

                    (
                        ($evidence['source'] ?? null) ===
                            'ifthenpay_callback' &&

                        $p->status === BillingPayment::STATUS_PAID &&

                        $c->status === BillingCharge::STATUS_PAID &&

                        data_get(
                            $c->metadata,
                            'settlement_kind'
                        ) === 'partial_credit' &&

                        preg_match(
                            '/\A[0-9]{5}\z/',
                            (string) ($evidence['entity'] ?? '')
                        )
                    )
                );
        }

        if (
            $simulation ||
            !in_array(
                $evidence['source'] ?? null,
                [
                    'ifthenpay_callback',
                    'ifthenpay_reconciliation',
                ],
                true
            ) ||
            !is_string($raw) ||
            !preg_match(
                '/\A(0|[1-9][0-9]{0,9})(?:[.,]([0-9]{1,2}))?\z/',
                $raw,
                $m
            ) ||
            !is_string($evidence['payment_datetime'] ?? null) ||
            trim($evidence['payment_datetime']) === '' ||
            strlen($evidence['payment_datetime']) > 100 ||
            ($evidence['order_id'] ?? null) !== $p->provider_reference ||
            ($evidence['request_id'] ?? null) !== $p->external_id ||
            !$entityMatches ||
            ($evidence['reference'] ?? null) !== $p->reference ||
            $p->billing_charge_id !== $c->id ||
            $p->provider !== 'ifthenpay' ||
            $p->method !== BillingPayment::METHOD_MULTIBANCO ||
            $p->currency !== 'EUR' ||
            $c->currency !== 'EUR' ||
            !$c->tenant_id ||
            $c->source_type !== BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
            data_get($c->metadata, 'renewal') !== true ||
            data_get($c->metadata, 'initial_checkout') !== false ||
            data_get($c->metadata, 'advance_payment') ||
            data_get($c->metadata, 'advance_issuance') !== null ||
            data_get($c->metadata, 'credit_settlement.version') !== 1 ||
            data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
            !Str::isUuid(
                (string) data_get(
                    $c->metadata,
                    'credit_settlement.request_id'
                )
            ) ||
            !is_int($credit) ||
            !is_int($external) ||
            !is_int($total) ||
            $credit <= 0 ||
            $external <= 0 ||
            $credit >= $total ||
            $external !== $total - $credit ||
            $total > 999999999999 ||
            $decimal($total) !== (string) $c->total ||
            (string) $c->subtotal !== (string) $c->total ||
            (string) $c->discount !== '0.00' ||
            $decimal($external) !== (string) $p->amount ||
            $m[1].'.'.str_pad($m[2] ?? '', 2, '0') !== (string) $p->amount ||
            $p->provider_reference !== $c->number ||
            !preg_match('/\ASAAS-[A-F0-9]{20}\z/', $c->number) ||
            !preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', (string) $p->external_id) ||
            (
                $p->entity !== null &&
                !preg_match('/\A[0-9]{5}\z/', (string) $p->entity)
            ) ||
            !preg_match('/\A[0-9]{9}\z/', (string) $p->reference) ||
            data_get($p->metadata, 'payment_kind') !== 'partial_credit_external' ||
            data_get($p->metadata, 'order_id') !== $p->provider_reference ||
            data_get($p->metadata, 'request_id') !== $p->external_id ||
            data_get($p->metadata, 'mock') !== false ||
            data_get($p->metadata, 'sandbox') !== false ||
            data_get($c->metadata, 'credit_issuance.sandbox') !== false ||
            !preg_match(
                '/\A[a-f0-9]{64}\z/',
                (string) data_get(
                    $c->metadata,
                    'credit_issuance.mb_key_hash'
                )
            ) ||
            !filled(data_get($c->metadata, 'credit_issuance.started_at')) ||
            !filled(data_get($c->metadata, 'credit_issuance.issued_at')) ||
            data_get($p->metadata, 'late_payment_review.state')
        ) {
            $reject(
                'Evidência ou composição de pagamento misto incompatível.'
            );
        }

        $s = SaasSubscription::query()
            ->lockForUpdate()
            ->findOrFail($c->source_id);

        $payments = $c->payments()
            ->lockForUpdate()
            ->get();

        if (
            $s->tenant_id !== $c->tenant_id ||
            $payments->count() !== 1 ||
            $payments->first()->id !== $p->id ||
            \App\Models\SaasCouponRedemption::query()
                ->where('billing_charge_id', $c->id)
                ->lockForUpdate()
                ->first()
        ) {
            $reject(
                'Identidade de liquidação mista incompatível.'
            );
        }

        if (
            $evidence['source'] ===
                'ifthenpay_reconciliation'
        ) {
            IfthenpayReconciliationService::assertMixedEvidence(
                $p,
                $c,
                $evidence
            );
        }

        $wallet = app(
            SaasCreditAllocationService::class
        );

        // Idempotent replay does not renew access again.

        if (
            $p->status === BillingPayment::STATUS_PAID &&
            $c->status === BillingCharge::STATUS_PAID
        ) {
            $wallet->consumePartial($c, true);

            return $p->setRelation(
                'charge',
                $c
            );
        }

        $at = now()->startOfSecond();

        $origin = data_get(
            $c->metadata,
            'credit_settlement.origin_status'
        );

        $eligible = match ($origin) {

            SaasSubscription::STATUS_TRIALING =>
                $s->trial_ends_at?->lte($at) === true,

            SaasSubscription::STATUS_ACTIVE,
            SaasSubscription::STATUS_PAST_DUE =>
                $s->current_period_ends_at !== null
                    ? $s->current_period_ends_at->lte($at)
                    : $s->trial_ends_at?->lte($at) === true,

            default => false,
        };

        if (
            $p->status !== BillingPayment::STATUS_PENDING ||
            $p->paid_at ||
            $c->status !== BillingCharge::STATUS_PENDING ||
            $c->paid_at ||
            data_get($c->metadata, 'credit_issuance.state') !== 'issued' ||
            data_get($c->metadata, 'settlement_kind') !== null ||
            !$eligible ||
            !in_array(
                $s->status,
                [$origin, SaasSubscription::STATUS_PAST_DUE],
                true
            ) ||
            $s->cancels_at ||
            $s->canceled_at ||
            $s->trial_ends_at?->isFuture() ||
            (bool) data_get($s->metadata, 'checkout_required', false) ||
            $s->currency !== 'EUR' ||
            (string) $s->price_amount !== (string) $c->total ||
            data_get($c->metadata, 'plan_id') !== $s->saas_plan_id ||
            data_get($c->metadata, 'billing_cycle') !== $s->billing_cycle ||
            !in_array($s->billing_cycle, ['monthly', 'yearly'], true) ||
            data_get($c->metadata, 'credit_settlement.trial_end') !==
                $s->trial_ends_at?->toIso8601String() ||
            data_get($c->metadata, 'credit_settlement.previous_period_start') !==
                $s->current_period_starts_at?->toIso8601String() ||
            data_get($c->metadata, 'previous_period_end') !==
                $s->current_period_ends_at?->toIso8601String() ||
            !$c->period_start ||
            !$c->period_end ||
            $c->period_start->gt($at) ||
            !$c->period_end->equalTo(
                $this->periodEnd(
                    $c->period_start,
                    $s->billing_cycle
                )
            ) ||
            BillingCharge::query()
                ->where('tenant_id', $c->tenant_id)
                ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
                ->where('id', '<>', $c->id)
                ->where(function ($q) use ($c) {

                    $q->where(
                        'status',
                        BillingCharge::STATUS_PENDING
                    )->orWhere(function ($paid) use ($c) {

                        $paid->where(
                            'status',
                            BillingCharge::STATUS_PAID
                        )->where(
                            'paid_at',
                            '>=',
                            $c->created_at
                        );
                    });
                })
                ->lockForUpdate()
                ->first()
        ) {
            $reject(
                'Renovação mista incompatível. Reserva preservada.'
            );
        }

        // Honour issued obligations even if NEW spending
        // has been disabled in the meantime.
        //
        // All changes remain in the same transaction.

        $meta = $c->metadata;

        $meta['credit_settlement']['prepared_period_start'] =
            $c->period_start->toIso8601String();

        $meta['credit_settlement']['prepared_period_end'] =
            $c->period_end->toIso8601String();

        $meta['credit_settlement']['settled_at'] =
            $at->toIso8601String();

        $meta['credit_issuance']['state'] =
            'settled';

        $meta['settlement_kind'] =
            'partial_credit';

        $c->metadata = $meta;

        $c->period_start = $at;

        $c->period_end = $this->periodEnd(
            $at,
            $s->billing_cycle
        );

        $c->status = BillingCharge::STATUS_PAID;
        $c->paid_at = $at;

        $c->save();

        $p->metadata = array_merge(
            $p->metadata ?? [],
            [$evidence['source'] => $evidence]
        );

        $p->status = BillingPayment::STATUS_PAID;
        $p->paid_at = $at;

        $p->save();

        // Definitive credit consumption.

        $wallet->consumePartial($c);

        // Reuse the existing activation engine.

        $this->applyPaidCharge(
            $c,
            $p,
            $at
        );

        $s->refresh();

        if (
            $s->status !== SaasSubscription::STATUS_ACTIVE ||
            !$s->current_period_starts_at?->equalTo($c->period_start) ||
            !$s->current_period_ends_at?->equalTo($c->period_end)
        ) {
            $reject(
                'Falha na ativação da renovação mista.'
            );
        }

        return $p->refresh()->setRelation(
            'charge',
            $c->refresh()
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
            $payment->provider === 'internal_credit' ||
            $payment->method === 'credit' ||
            data_get($charge->metadata, 'credit_settlement') !== null ||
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

            if (\App\Services\SaasAdvancePaymentService::isAdvance($charge)) {
                if (!$subscription) {
                    throw ValidationException::withMessages([
                        'subscription' => 'Subscrição inexistente.',
                    ]);
                }

                \App\Services\SaasAdvancePaymentService::settle(
                    $subscription,
                    $charge,
                    $payment,
                    $paidAt
                );

                return;
            }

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