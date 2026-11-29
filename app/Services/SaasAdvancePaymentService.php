<?php

namespace App\Services;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use App\Services\Billing\BillingService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SaasAdvancePaymentService
{
    public function __construct(
        private SaasAdvanceQuoteService $quotes,
        private BillingService $billing,
    ) {}

    public function issue(
        string $tenantId,
        int $periods,
        string $quoteKey
    ): BillingPayment {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $quoteKey)) {
            self::reject('Cotação inválida.');
        }

        if (
            DB::transactionLevel() !== 0 &&
            !app()->environment('testing')
        ) {
            self::reject(
                'A emissão exige uma transação independente.'
            );
        }

        $token = Str::random(64);

        // Commit the charge before contacting the external provider.
        // Never automatically retry an uncertain provider request.

        [$charge, $existing] = DB::transaction(
            function () use ($tenantId, $periods, $quoteKey, $token): array {

                $s = SaasSubscription::query()
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $key = 'saas-advance:'.$s->id.':'.$quoteKey;

                $previous = BillingCharge::query()
                    ->where('idempotency_key', $key)
                    ->lockForUpdate()
                    ->first();

                if ($previous) {
                    if (
                        $previous->tenant_id !== $tenantId ||
                        $previous->source_id !== $s->id ||
                        !self::isAdvance($previous) ||
                        (int) data_get(
                            $previous->metadata,
                            'advance.periods'
                        ) !== $periods
                    ) {
                        self::reject(
                            'Identidade da cobrança incompatível.'
                        );
                    }

                    return [
                        $previous,
                        self::existingPayment($previous),
                    ];
                }

                if (
                    BillingCharge::query()
                        ->where('tenant_id', $tenantId)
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
                    self::reject(
                        'Existe outra cobrança pendente.'
                    );
                }

                $q = $this->quotes->quote(
                    $tenantId,
                    $periods
                );

                if (!hash_equals($q['quote_key'], $quoteKey)) {
                    self::reject(
                        'As condições comerciais mudaram. Atualize a cotação.'
                    );
                }

                if (
                    !config('billing.providers.ifthenpay.enabled') ||
                    !filled(config('billing.providers.ifthenpay.mb_key'))
                ) {
                    self::reject(
                        'O pagamento Multibanco não está disponível.'
                    );
                }

                $charge = BillingCharge::create([
                    'tenant_id' => $tenantId,

                    'source_type' =>
                        BillingCharge::SOURCE_SAAS_SUBSCRIPTION,

                    'source_id' => $s->id,

                    'number' => 'SAAS-'.strtoupper(
                        substr(
                            str_replace(
                                '-',
                                '',
                                (string) Str::uuid()
                            ),
                            0,
                            20
                        )
                    ),

                    'status' => BillingCharge::STATUS_PENDING,

                    'description' =>
                        'Pagamento antecipado — '.
                        $q['plan_name'].' — '.
                        $periods.' ciclo(s) '.
                        $q['billing_cycle'],

                    'period_start' => $q['period_start'],
                    'period_end' => $q['period_end'],

                    'subtotal' => $q['total'],
                    'discount' => '0.00',
                    'total' => $q['total'],
                    'currency' => $q['currency'],

                    'due_at' => now()->addDays(
                        (int) config(
                            'billing.payment_due_days',
                            7
                        )
                    ),

                    'idempotency_key' => $key,

                    'metadata' => [
                        'advance_payment' => true,

                        'advance_issuance' => [
                            'state' => 'prepared',

                            'token_hash' =>
                                hash('sha256', $token),

                            'mb_key_hash' =>
                                hash_hmac(
                                    'sha256',
                                    trim((string) config(
                                        'billing.providers.ifthenpay.mb_key'
                                    )),
                                    (string) config('app.key')
                                ),

                            'sandbox' =>
                                (bool) config(
                                    'billing.providers.ifthenpay.sandbox',
                                    true
                                ),
                        ],
                        'renewal' => true,
                        'initial_checkout' => false,
                        'plan_id' => $s->saas_plan_id,
                        'billing_cycle' => $s->billing_cycle,

                        'advance' => $q + [
                            'origin_status' => $s->status,
                        ],
                    ],
                ]);

                return [$charge, null];
            },
            1
        );

        return $existing ?? $this->billing->createAdvancePayment(
            $charge,
            $token
        );
    }

    public static function isAdvance(
        BillingCharge $charge
    ): bool {
        return
            $charge->source_type ===
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION &&
            data_get(
                $charge->metadata,
                'advance_payment'
            ) === true;
    }

    public static function existingPayment(
        BillingCharge $charge
    ): BillingPayment {
        $status = match ($charge->status) {
            BillingCharge::STATUS_PENDING =>
                BillingPayment::STATUS_PENDING,

            BillingCharge::STATUS_PAID =>
                BillingPayment::STATUS_PAID,

            default => null,
        };

        $payment = $status
            ? $charge->payments()
                ->useWritePdo()
                ->where('status', $status)
                ->first()
            : null;

        if (
            !$payment ||
            $payment->provider !== 'ifthenpay' ||
            $payment->method !== BillingPayment::METHOD_MULTIBANCO ||
            (string) $payment->amount !== (string) $charge->total ||
            $payment->currency !== $charge->currency ||
            (
                $status === BillingPayment::STATUS_PENDING &&
                $payment->expires_at?->lte(now())
            )
        ) {
            self::reject(
                'Referência indisponível, expirada ou em revisão. Contacte o suporte.'
            );
        }

        return $payment->setRelation('charge', $charge);
    }

    // Called inside the existing locked settlement transaction.

    public static function settle(
        SaasSubscription $s,
        BillingCharge $charge,
        BillingPayment $payment,
        CarbonInterface $paidAt
    ): void {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException(
                'Advance settlement requires a transaction.'
            );
        }

        $q = data_get(
            $charge->metadata,
            'advance',
            []
        );

        if (!is_array($q)) {
            self::reject('Dados da antecipação inválidos.');
        }

        $origin = $q['origin_status'] ?? null;

        $anchor = match ($origin) {
            SaasSubscription::STATUS_TRIALING =>
                $s->trial_ends_at,

            SaasSubscription::STATUS_ACTIVE =>
                $s->current_period_ends_at,

            default => null,
        };

        $periods = $q['periods'] ?? 0;

        $allowed = match ($s->billing_cycle) {
            SaasSubscription::BILLING_MONTHLY =>
                [1, 3, 6, 12],

            SaasSubscription::BILLING_YEARLY =>
                [1],

            default => [],
        };

        if (
            !self::isAdvance($charge) ||
            !$anchor ||
            !in_array($periods, $allowed, true) ||
            !in_array(
                $s->status,
                [$origin, SaasSubscription::STATUS_SUSPENDED],
                true
            ) ||
            $s->cancels_at !== null ||
            $s->canceled_at !== null ||
            $s->id !== $charge->source_id ||
            $s->tenant_id !== $charge->tenant_id ||
            ($q['tenant_id'] ?? null) !== $s->tenant_id ||
            data_get(
                $charge->metadata,
                'plan_id'
            ) !== $s->saas_plan_id ||
            ($q['billing_cycle'] ?? null) !== $s->billing_cycle ||
            ($q['unit_price'] ?? null) !== (string) $s->price_amount ||
            ($q['currency'] ?? null) !== 'EUR' ||
            $s->currency !== 'EUR' ||
            $charge->currency !== 'EUR' ||
            ($q['total'] ?? null) !== (string) $charge->total ||
            (string) $charge->subtotal !== (string) $charge->total ||
            (string) $charge->discount !== '0.00' ||
            $charge->status !== BillingCharge::STATUS_PAID ||
            $payment->status !== BillingPayment::STATUS_PAID ||
            $payment->billing_charge_id !== $charge->id ||
            $payment->provider !== 'ifthenpay' ||
            $payment->method !== BillingPayment::METHOD_MULTIBANCO ||
            !$charge->period_start?->equalTo($anchor) ||
            ($q['period_start'] ?? null) !== $anchor->toIso8601String() ||
            !$charge->period_end?->equalTo(
                self::end(
                    $anchor,
                    $s->billing_cycle,
                    $periods
                )
            ) ||
            ($q['period_end'] ?? null) !==
                $charge->period_end->toIso8601String()
        ) {
            self::reject(
                'Condições da antecipação incompatíveis. Requer regularização.'
            );
        }

        // Revalidate the monetary snapshot in integer cents.

        if (!preg_match(
            '/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/',
            (string) $s->price_amount,
            $parts
        )) {
            self::reject('Preço contratado inválido.');
        }

        $totalCents = (
            (int) $parts[1] * 100 +
            (int) $parts[2]
        ) * $periods;

        $expectedTotal = sprintf(
            '%d.%02d',
            intdiv($totalCents, 100),
            $totalCents % 100
        );

        if (
            $totalCents <= 0 ||
            $expectedTotal !== (string) $charge->total
        ) {
            self::reject('Montante antecipado incompatível.');
        }

        // Preserve previously granted time. When payment occurs
        // after the original anchor, grant the full purchased period.

        $start = $anchor->gt($paidAt)
            ? $anchor->copy()
            : $paidAt->copy();

        $end = self::end(
            $start,
            $s->billing_cycle,
            $periods
        );

        if (
            $origin === SaasSubscription::STATUS_TRIALING ||
            !$anchor->gt($paidAt)
        ) {
            $s->current_period_starts_at = $paidAt;
        }

        $s->current_period_ends_at = $end;
        $s->trial_ends_at = null;

        // A payment must not override an administrative suspension.

        if ($s->status !== SaasSubscription::STATUS_SUSPENDED) {
            $s->status = SaasSubscription::STATUS_ACTIVE;
        }

        $s->save();

        $metadata = $charge->metadata ?? [];

        $metadata['advance']['actual_period_start'] =
            $start->toIso8601String();

        $metadata['advance']['actual_period_end'] =
            $end->toIso8601String();

        $metadata['advance']['settled_at'] =
            $paidAt->toIso8601String();

        $charge->period_start = $start;
        $charge->period_end = $end;
        $charge->metadata = $metadata;
        $charge->save();
    }

    // Caller must lock the subscription before this check.

    public static function guardMutation(
        SaasSubscription $s,
        string $operation
    ): void {
        if (
            $operation !== 'suspend' &&
            $s->billingCharges()
                ->where('status', BillingCharge::STATUS_PENDING)
                ->where(
                    'metadata->credit_settlement->kind',
                    'partial_credit'
                )
                ->lockForUpdate()
                ->first(['id'])
        ) {
            self::reject(
                'Existe uma cobrança com crédito reservado. Resolva a situação antes de alterar a subscrição.'
            );
        }

        $charges = $s->billingCharges()
            ->where('metadata->advance_payment', true)
            ->where(function ($query): void {
                $query
                    ->where(
                        'status',
                        BillingCharge::STATUS_PENDING
                    )
                    ->orWhere(
                        fn ($q) => $q
                            ->where(
                                'status',
                                BillingCharge::STATUS_PAID
                            )
                            ->where(
                                'period_end',
                                '>',
                                now()
                            )
                    );
            })
            ->lockForUpdate()
            ->get();

        if ($operation === 'suspend') {
            return;
        }

        if (
            $charges->contains(
                'status',
                BillingCharge::STATUS_PENDING
            ) ||
            (
                $charges->isNotEmpty() &&
                !in_array(
                    $operation,
                    [
                        'reactivate',
                        'schedule_cancel',
                        'clear_cancel',
                    ],
                    true
                )
            )
        ) {
            self::reject(
                'Existe um pagamento antecipado pendente ou um período adquirido. Resolva a situação antes de alterar a subscrição.'
            );
        }
    }

    private static function end(
        CarbonInterface $start,
        string $cycle,
        int $periods
    ): CarbonInterface {
        return $cycle === SaasSubscription::BILLING_YEARLY
            ? $start->copy()->addYearNoOverflow()
            : $start->copy()->addMonthsNoOverflow($periods);
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages([
            'payment' => $message,
        ]);
    }
}