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
        string $actorId
    ): array {
        $this->enabled();

        return DB::transaction(
            function () use ($tenantId, $actorId): array {

                $s = $this->lockSubscription($tenantId);

                $id = (string) Str::uuid();

                $expires = now()->timestamp + 600;

                $terms = $this->terms(
                    $s,
                    $actorId,
                    $id,
                    $expires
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
                        $terms['total_cents'],

                    'available_cents' =>
                        (string) $terms['available_cents'],

                    'remaining_cents' => 0,

                    'balance_after_cents' =>
                        (string) (
                            $terms['available_cents'] -
                            $terms['total_cents']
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
        int $expires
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
            $balance['available_cents'] < $cents
        ) {
            $this->reject(
                'Crédito comercial insuficiente.'
            );
        }

        return [
            'version' => 1,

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