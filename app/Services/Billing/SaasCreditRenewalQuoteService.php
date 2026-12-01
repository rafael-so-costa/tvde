<?php

namespace App\Services\Billing;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use App\Services\SaasRenewalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SaasCreditRenewalQuoteService
{
    public function __construct(
        private SaasRenewalService $renewal,
        private SaasCreditAllocationService $wallet
    ) {}

    public function quote(
        string $tenantId,
        string $actorId,
        bool $partial = false
    ): array {
        $this->enabled();

        abort_unless(
            !$partial ||
            config('billing.credits.partial_enabled', false) === true,
            503
        );

        return DB::transaction(
            function () use ($tenantId, $actorId, $partial): array {

                $s = $this->lockSubscription($tenantId);

                $id = (string) Str::uuid();

                $expires = now()->timestamp + 600;

                $terms = $this->terms(
                    $s,
                    $actorId,
                    $id,
                    $expires,
                    $partial
                );

                return [
                    'tenant_id' => $tenantId,

                    'request_id' => $id,

                    'expires_at' => $expires,

                    'quote_key' =>
                        $this->signature($terms),

                    'plan_name' =>
                        $s->plan?->nome ?? 'FrotaPro',

                    'billing_cycle' =>
                        $s->billing_cycle,

                    'currency' => 'EUR',

                    'total_cents' =>
                        $terms['total_cents'],

                    'credit_cents' =>
                        min($terms['total_cents'], $terms['available_cents']),

                    'available_cents' =>
                        (string) $terms['available_cents'],

                    'remaining_cents' =>
                        max(0, $terms['total_cents'] - $terms['available_cents']),

                    'balance_after_cents' =>
                        (string) (
                            max(0, $terms['available_cents'] - $terms['total_cents'])
                        ),
                ];

            },
            1
        );
    }

    public function confirm(
        string $tenantId,
        string $actorId,
        string $requestId,
        int $expires,
        string $quoteKey
    ): BillingPayment {
        $this->enabled();

        return DB::transaction(
            function () use (
                $tenantId,
                $actorId,
                $requestId,
                $expires,
                $quoteKey
            ): BillingPayment {

                $s = $this->lockSubscription(
                    $tenantId
                );

                $previous = BillingCharge::query()
                    ->where('tenant_id', $tenantId)
                    ->where(
                        'source_type',
                        BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                    )
                    ->where('source_id', $s->id)
                    ->where(
                        'metadata->credit_settlement->request_id',
                        $requestId
                    )
                    ->lockForUpdate()
                    ->get();

                // A completed operation can be replayed
                // after quote expiry, but only with its
                // original identity and confirmation.

                if ($previous->isNotEmpty()) {

                    $proof = data_get(
                        $previous->first()->metadata,
                        'credit_confirmation',
                        []
                    );

                    if (
                        $previous->count() !== 1 ||
                        data_get($proof, 'actor_id') !== $actorId ||
                        data_get($proof, 'expires_at') !== $expires ||
                        !hash_equals(
                            (string) data_get(
                                $proof,
                                'quote_key_hash'
                            ),
                            hash('sha256', $quoteKey)
                        )
                    ) {
                        $this->reject(
                            'Identidade de confirmação incompatível.'
                        );
                    }

                    return $this->renewal
                        ->issueCreditRenewal(
                            $tenantId,
                            $requestId
                        );
                }

                $now = now()->timestamp;

                if (
                    $expires <= $now ||
                    $expires > $now + 600
                ) {
                    $this->reject(
                        'Cotação expirada. Solicite uma nova cotação.'
                    );
                }

                // Recalculate all financial terms
                // inside the same transaction.

                $terms = $this->terms(
                    $s,
                    $actorId,
                    $requestId,
                    $expires
                );

                if (!hash_equals(
                    $this->signature($terms),
                    $quoteKey
                )) {
                    $this->reject(
                        'Cotação desatualizada ou inválida.'
                    );
                }

                $payment = $this->renewal
                    ->issueCreditRenewal(
                        $tenantId,
                        $requestId
                    );

                $charge = $payment->charge;

                if (
                    !$charge ||
                    $charge->tenant_id !== $tenantId ||
                    data_get(
                        $charge->metadata,
                        'credit_settlement.amount_cents'
                    ) !== $terms['total_cents']
                ) {
                    throw new \LogicException(
                        'Liquidação incompatível com a cotação.'
                    );
                }

                // Persist the exact commercial confirmation
                // without storing application credentials.

                $metadata = $charge->metadata ?? [];

                $metadata['credit_confirmation'] = [
                    'actor_id' => $actorId,

                    'expires_at' => $expires,

                    'quote_key_hash' =>
                        hash('sha256', $quoteKey),

                    'confirmed_at' =>
                        now()->toIso8601String(),

                    'terms' => $terms,
                ];

                $charge->metadata = $metadata;

                $charge->save();

                return $payment->setRelation(
                    'charge',
                    $charge
                );

            },
            1
        );
    }

    public function confirmPartial(
        string $tenantId,
        string $actorId,
        string $requestId,
        int $expires,
        string $quoteKey
    ): array {
        $this->enabled();

        abort_unless(
            config('billing.credits.partial_enabled', false) === true,
            503
        );

        if (DB::transactionLevel() !== 0 && !app()->environment('testing')) {
            throw new \LogicException(
                'A emissão exige uma transação independente.'
            );
        }

        $charge = DB::transaction(function () use (
            $tenantId, $actorId, $requestId, $expires, $quoteKey
        ): BillingCharge {

            $s = $this->lockSubscription($tenantId);

            $previous = $this->findPartial($s, $requestId);

            if ($previous) {
                $this->assertPartialProof(
                    $previous, $actorId, $expires, $quoteKey
                );

                return $previous;
            }

            $now = now()->timestamp;

            if ($expires <= $now || $expires > $now + 600) {
                $this->reject(
                    'Cotação expirada. Solicite uma nova cotação.'
                );
            }

            $terms = $this->terms(
                $s, $actorId, $requestId, $expires, true
            );

            if (!hash_equals($this->signature($terms), $quoteKey)) {
                $this->reject(
                    'Cotação desatualizada ou inválida.'
                );
            }

            $c = $this->renewal->preparePartialCreditRenewal(
                $tenantId,
                $requestId
            );

            if (
                $c->tenant_id !== $tenantId ||
                data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
                data_get($c->metadata, 'credit_settlement.total_cents') !==
                    $terms['total_cents'] ||
                data_get($c->metadata, 'credit_settlement.amount_cents') !==
                    $terms['available_cents'] ||
                data_get($c->metadata, 'credit_settlement.external_cents') !==
                    $terms['total_cents'] - $terms['available_cents']
            ) {
                throw new \LogicException(
                    'Preparação incompatível com a cotação.'
                );
            }

            $meta = $c->metadata;

            $meta['credit_confirmation'] = [
                'actor_id' => $actorId,
                'expires_at' => $expires,
                'quote_key_hash' => hash('sha256', $quoteKey),
                'confirmed_at' => now()->toIso8601String(),
                'terms' => $terms,
            ];

            $c->metadata = $meta;
            $c->save();

            return $c;

        }, 1);

        // A preparação e a confirmação são persistidas
        // antes de contactar o fornecedor externo.

        if (
            data_get(
                $charge->metadata,
                'credit_issuance.state'
            ) === 'prepared'
        ) {

            if (
                data_get(
                    $charge->metadata,
                    'credit_confirmation.terms.account_hash'
                ) !== $this->partialAccount()
            ) {
                $this->reject(
                    'Conta Multibanco alterada. Cancele a preparação.'
                );
            }

            try {

                app(BillingService::class)
                    ->createPartialCreditPayment($charge);

            } catch (
                ValidationException | \RuntimeException $exception
            ) {

                // Return a durable result if the issuance
                // claim has already been registered.
                //
                // Never retry automatically.

                $outcome = $this->partialResult(
                    $tenantId,
                    $charge->id
                );

                if ($outcome['state'] === 'prepared') {
                    throw $exception;
                }

                return $outcome;
            }
        }

        return $this->partialResult(
            $tenantId,
            $charge->id
        );
    }

    public function cancelPartial(
        string $tenantId,
        string $actorId,
        string $requestId,
        int $expires,
        string $quoteKey
    ): array {
        $c = DB::transaction(function () use (
            $tenantId, $actorId, $requestId, $expires, $quoteKey
        ): BillingCharge {

            $s = $this->lockSubscription($tenantId);

            $c = $this->findPartial($s, $requestId);

            if (!$c) {
                $this->reject('Preparação inexistente.');
            }

            $this->assertPartialProof(
                $c, $actorId, $expires, $quoteKey
            );

            return $this->renewal
                ->cancelPreparedPartialCreditRenewal(
                    $tenantId,
                    $requestId
                );

        }, 1);

        return $this->partialResult(
            $tenantId,
            $c->id
        );
    }

    private function findPartial(
        SaasSubscription $s,
        string $id
    ): ?BillingCharge {
        return BillingCharge::query()
            ->where('tenant_id', $s->tenant_id)
            ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
            ->where('source_id', $s->id)
            ->where(
                'idempotency_key',
                'saas-credit-partial:'.$s->id.':'.$id
            )
            ->lockForUpdate()
            ->first();
    }

    private function assertPartialProof(
        BillingCharge $c,
        string $actor,
        int $expires,
        string $key
    ): void {
        $proof = data_get($c->metadata, 'credit_confirmation');

        $terms = data_get($proof, 'terms');

        if (
            data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
            !is_array($terms) ||
            ($terms['kind'] ?? null) !== 'partial_credit' ||
            ($terms['tenant_id'] ?? null) !== $c->tenant_id ||
            ($terms['subscription_id'] ?? null) !== $c->source_id ||
            ($terms['request_id'] ?? null) !==
                data_get($c->metadata, 'credit_settlement.request_id') ||
            ($terms['actor_id'] ?? null) !== $actor ||
            ($terms['expires_at'] ?? null) !== $expires ||
            data_get($proof, 'actor_id') !== $actor ||
            data_get($proof, 'expires_at') !== $expires ||
            !hash_equals(
                (string) data_get($proof, 'quote_key_hash'),
                hash('sha256', $key)
            ) ||
            !hash_equals($this->signature($terms), $key) ||
            ($terms['total_cents'] ?? null) !==
                data_get($c->metadata, 'credit_settlement.total_cents') ||
            ($terms['available_cents'] ?? null) !==
                data_get($c->metadata, 'credit_settlement.amount_cents')
        ) {
            $this->reject(
                'Identidade de confirmação incompatível.'
            );
        }
    }

    private function partialAccount(): string
    {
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
            $this->reject(
                'Integração Multibanco mista indisponível.'
            );
        }

        return hash_hmac('sha256', $key, $appKey);
    }

    private function partialResult(
        string $tenantId,
        string $chargeId
    ): array {
        return DB::transaction(function () use (
            $tenantId,
            $chargeId
        ): array {

            $s = $this->lockSubscription($tenantId);

            $c = BillingCharge::query()
                ->where('tenant_id', $tenantId)
                ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
                ->where('source_id', $s->id)
                ->lockForUpdate()
                ->findOrFail($chargeId);

            $state = data_get(
                $c->metadata,
                'credit_issuance.state'
            );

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
                sprintf('%d.%02d', intdiv($n, 100), $n % 100);

            $payments = $c->payments()
                ->lockForUpdate()
                ->get();

            $p = $payments->first();

            if (
                data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
                $c->currency !== 'EUR' ||
                !is_int($credit) ||
                !is_int($external) ||
                !is_int($total) ||
                $credit <= 0 ||
                $external <= 0 ||
                $credit >= $total ||
                $external !== $total - $credit ||
                $decimal($total) !== (string) $c->total ||
                $payments->count() > 1 ||
                (
                    $p && (
                        $p->provider !== 'ifthenpay' ||
                        $p->method !== BillingPayment::METHOD_MULTIBANCO ||
                        $p->currency !== 'EUR' ||
                        (string) $p->amount !== $decimal($external) ||
                        $p->provider_reference !== $c->number ||
                        data_get($p->metadata, 'payment_kind') !== 'partial_credit_external' ||
                        data_get($p->metadata, 'mock') !== false ||
                        data_get($p->metadata, 'sandbox') !== false
                    )
                )
            ) {
                $this->reject(
                    'Estado de pagamento misto incompatível.'
                );
            }

            $status = match (true) {

                $state === 'prepared' &&
                    $c->status === 'pending' &&
                    !$c->paid_at &&
                    !$p =>
                        'prepared',

                $state === 'started' &&
                    $c->status === 'pending' &&
                    !$c->paid_at &&
                    !$p =>
                        'issuance_uncertain',

                $state === 'issued' &&
                    $c->status === 'pending' &&
                    !$c->paid_at &&
                    $p?->status === 'pending' &&
                    !$p->paid_at &&
                    $p->expires_at !== null =>
                        $p->expires_at->isFuture()
                            ? 'reference_ready'
                            : 'reference_expired',

                $state === 'settled' &&
                    $c->status === 'paid' &&
                    $c->paid_at &&
                    $p?->status === 'paid' &&
                    $p->paid_at?->equalTo($c->paid_at) &&
                    data_get($c->metadata, 'settlement_kind') === 'partial_credit' =>
                        'paid',

                $state === 'closed' &&
                    in_array($c->status, ['canceled', 'expired'], true) &&
                    !$c->paid_at &&
                    (
                        !$p ||
                        (
                            $p->status === 'expired' &&
                            !$p->paid_at
                        )
                    ) =>
                        'closed',

                default =>
                    $this->reject(
                        'Estado de pagamento misto incompatível.'
                    ),
            };

            if ($c->status === BillingCharge::STATUS_PENDING) {

                $this->wallet->assertPartialReservation(
                    $c,
                    true
                );
            }

            if ($status === 'reference_ready') {

                try {
                    $account = $this->partialAccount();
                } catch (ValidationException) {
                    $account = null;
                }

                if (
                    !$account ||
                    $account !== data_get($c->metadata, 'credit_issuance.mb_key_hash') ||
                    (string) $s->price_amount !== (string) $c->total ||
                    $s->saas_plan_id !== data_get($c->metadata, 'plan_id') ||
                    $s->billing_cycle !== data_get($c->metadata, 'billing_cycle') ||

                    !in_array(
                        $s->status,
                        [
                            data_get(
                                $c->metadata,
                                'credit_settlement.origin_status'
                            ),
                            SaasSubscription::STATUS_PAST_DUE,
                        ],
                        true
                    ) ||

                    data_get(
                        $c->metadata,
                        'credit_settlement.trial_end'
                    ) !== $s->trial_ends_at?->toIso8601String() ||

                    data_get(
                        $c->metadata,
                        'credit_settlement.previous_period_start'
                    ) !== $s->current_period_starts_at?->toIso8601String() ||

                    data_get(
                        $c->metadata,
                        'previous_period_end'
                    ) !== $s->current_period_ends_at?->toIso8601String() ||

                    $s->currency !== 'EUR' ||
                    in_array($s->status, ['suspended', 'canceled'], true) ||
                    $s->cancels_at ||
                    $s->canceled_at ||
                    (bool) data_get($s->metadata, 'checkout_required', false)
                ) {
                    $status = 'reference_review';
                }
            }

            if (
                $status === 'reference_ready' &&
                (
                    !preg_match('/\A[0-9]{5}\z/', (string) $p->entity) ||
                    !preg_match('/\A[0-9]{9}\z/', (string) $p->reference)
                )
            ) {
                $this->reject(
                    'Referência Multibanco incompatível.'
                );
            }

            return [
                'tenant_id' => $tenantId,

                'charge_number' => $c->number,

                'payment_id' => $p?->id,

                'request_id' =>
                    data_get($c->metadata, 'credit_settlement.request_id'),

                'state' => $state,

                'status' => $status,

                'settlement_kind' => 'partial_credit',

                'currency' => 'EUR',

                'total_cents' => $total,

                'credit_cents' => $credit,

                'external_cents' => $external,

                'remaining_cents' =>
                    $c->status === 'pending' ? $external : 0,

                'entity' =>
                    $status === 'reference_ready'
                        ? $p->entity
                        : null,

                'reference' =>
                    $status === 'reference_ready'
                        ? $p->reference
                        : null,

                'reference_expires_at' =>
                    $p?->expires_at?->toIso8601String(),
            ];

        }, 1);
    }

    /**
     * Read the current mixed obligation independently
     * of its original quote or browser session.
     *
     * No provider requests or financial writes.
     */
    public function partialStatus(string $tenantId): array
    {
        return DB::transaction(function () use ($tenantId): array {

            $s = $this->lockSubscription($tenantId);

            $charges = BillingCharge::query()
                ->where('tenant_id', $tenantId)
                ->where(
                    'source_type',
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                )
                ->where('source_id', $s->id)
                ->where('status', BillingCharge::STATUS_PENDING)
                ->where(
                    'metadata->credit_settlement->kind',
                    'partial_credit'
                )
                ->limit(2)
                ->lockForUpdate()
                ->get();

            if ($charges->count() > 1) {
                $this->reject(
                    'Existem operações mistas concorrentes. Contacte o suporte.'
                );
            }

            $c = $charges->first();

            return [
                'tenant_id' => $tenantId,

                'currency' => 'EUR',

                'new_payments_enabled' =>
                    config('billing.credits.enabled', false) === true &&
                    config('billing.credits.spending_enabled', false) === true &&
                    config('billing.credits.partial_enabled', false) === true,

                'operation' => $c
                    ? $this->partialResult($tenantId, $c->id)
                    : null,
            ];

        }, 1);
    }

    private function lockSubscription(
        string $tenantId
    ): SaasSubscription {
        return SaasSubscription::query()
            ->where('tenant_id', $tenantId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function terms(
        SaasSubscription $s,
        string $actorId,
        string $id,
        int $expires,
        bool $partial = false
    ): array {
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
            $this->renewal->mode($s) !== 'renewal' ||
            $s->cancels_at ||
            $s->canceled_at ||
            $s->trial_ends_at?->isFuture() ||
            (
                $s->status !== SaasSubscription::STATUS_TRIALING &&
                $s->current_period_ends_at?->isFuture()
            ) ||
            (bool) data_get(
                $s->metadata,
                'checkout_required',
                false
            ) ||
            $s->currency !== 'EUR' ||
            !in_array(
                $s->billing_cycle,
                ['monthly', 'yearly'],
                true
            ) ||
            !preg_match(
                '/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/',
                (string) $s->price_amount,
                $m
            )
        ) {
            $this->reject(
                'Subscrição não elegível para renovação por crédito.'
            );
        }

        $cents =
            (int) $m[1] * 100 +
            (int) $m[2];

        if ($cents <= 0) {
            $this->reject(
                'Preço contratado inválido.'
            );
        }

        if (
            BillingCharge::query()
                ->where('tenant_id', $s->tenant_id)
                ->where(
                    'source_type',
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                )
                ->where(
                    'status',
                    BillingCharge::STATUS_PENDING
                )
                ->lockForUpdate()
                ->first(['id'])
        ) {
            $this->reject(
                'Existe outra cobrança pendente.'
            );
        }

        $balance = $this->wallet->balance(
            $s->tenant_id
        );

        if (
            $partial &&
            (
                $balance['available_cents'] <= 0 ||
                $balance['available_cents'] >= $cents
            )
        ) {
            $this->reject(
                'O pagamento parcial exige saldo positivo inferior ao preço.'
            );
        }

        if (!$partial && $balance['available_cents'] < $cents) {
            $this->reject(
                'Crédito comercial insuficiente.'
            );
        }

        return [
            'version' => 1,
            ...($partial ? [
                'kind' => 'partial_credit',
                'account_hash' => $this->partialAccount(),
            ] : []),

            'tenant_id' =>
                $s->tenant_id,

            'actor_id' =>
                $actorId,

            'subscription_id' =>
                $s->id,

            'request_id' =>
                $id,

            'expires_at' =>
                $expires,

            'plan_id' =>
                $s->saas_plan_id,

            'status' =>
                $s->status,

            'billing_cycle' =>
                $s->billing_cycle,

            'currency' =>
                'EUR',

            'total_cents' =>
                $cents,

            'available_cents' =>
                $balance['available_cents'],

            'period_start' =>
                $s->current_period_starts_at?->toIso8601String(),

            'period_end' =>
                $s->current_period_ends_at?->toIso8601String(),

            'trial_end' =>
                $s->trial_ends_at?->toIso8601String(),
        ];
    }

    private function signature(
        array $terms
    ): string {
        $key = (string) config('app.key');

        if ($key === '') {
            throw new \LogicException(
                'Chave da aplicação indisponível.'
            );
        }

        if (($terms['kind'] ?? null) === 'partial_credit') {
            ksort($terms);
        }

        return hash_hmac(
            'sha256',
            'frotapro:credit-renewal:v1:' .
                json_encode(
                    $terms,
                    JSON_THROW_ON_ERROR
                ),
            $key
        );
    }

    private function enabled(): void
    {
        abort_unless(
            config(
                'billing.credits.enabled',
                false
            ) === true &&
            config(
                'billing.credits.spending_enabled',
                false
            ) === true,
            503
        );
    }

    private function reject(
        string $message
    ): never {
        throw ValidationException::withMessages([
            'credit' => $message,
        ]);
    }
}