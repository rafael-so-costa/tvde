<?php

namespace App\Services\Billing;

use App\Models\BillingPayment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class IfthenpayReconciliationService
{
    public function __construct(
        private BillingService $billing
    ) {}

    public function reconcilePending(
        ?int $limit = null
    ): array {
        $backofficeKey =
            trim(
                (string) config(
                    'billing.providers.ifthenpay.backoffice_key',
                    ''
                )
            );

        if ($backofficeKey === '') {
            throw ValidationException::withMessages([
                'provider' =>
                    'A Backoffice Key da Ifthenpay não está configurada.',
            ]);
        }

        $limit =
            max(
                1,
                min(
                    100,
                    $limit
                    ?? (int) config(
                        'billing.providers.ifthenpay.reconciliation_limit',
                        20
                    )
                )
            );

        $payments =
            BillingPayment::query()
                ->where(
                    'provider',
                    'ifthenpay'
                )
                ->where(
                    'method',
                    BillingPayment::METHOD_MULTIBANCO
                )
                ->where(
                    'status',
                    BillingPayment::STATUS_PENDING
                )
                ->whereNotNull(
                    'external_id'
                )
                ->whereNotNull(
                    'provider_reference'
                )
                ->whereNotNull(
                    'reference'
                )
                ->with('charge')
                ->oldest(
                    'created_at'
                )
                ->limit(
                    $limit
                )
                ->get();

        $result = [
            'checked' => 0,
            'confirmed' => 0,
            'pending' => 0,
            'errors' => 0,
        ];

        foreach ($payments as $payment) {
            $result['checked']++;

            $mixed = data_get(
                $payment->charge?->metadata,
                'credit_settlement.kind'
            ) === 'partial_credit';

            try {

                if ($mixed) {

                    $evidence = $this->mixedEvidence(
                        $payment,
                        $backofficeKey
                    );

                    if ($evidence === null) {
                        $result['pending']++;

                        continue;
                    }

                    $this->billing->confirmPaid(
                        $payment,
                        $evidence
                    );

                    $result['confirmed']++;

                    continue;
                }

                if (
                    ! $this->isPaid(
                        $payment,
                        $backofficeKey
                    )
                ) {
                    $result['pending']++;

                    continue;
                }

                $this->billing
                    ->confirmPaid(
                        $payment,
                        [
                            'source' =>
                                'reconciliation',

                            'received_at' =>
                                now()
                                    ->toIso8601String(),

                            'order_id' =>
                                $payment
                                    ->provider_reference,

                            'request_id' =>
                                $payment
                                    ->external_id,

                            'reference' =>
                                $payment
                                    ->reference,

                            'amount' =>
                                (string) $payment
                                    ->amount,
                        ]
                    );

                $result['confirmed']++;
            } catch (Throwable $exception) {
                $result['errors']++;

                Log::warning(
                    'Reconciliação Ifthenpay falhou.',
                    [
                        'billing_payment_id' =>
                            $payment->id,

                        'order_id' =>
                            $payment
                                ->provider_reference,

                        'message' =>
                            $mixed
                                ? $exception::class
                                : $exception->getMessage(),
                    ]
                );
            }
        }

        return $result;
    }

    /**
     * Verify a locally registered residual payment.
     * Empty results are not evidence of cancellation.
     */
    private function mixedEvidence(
        BillingPayment $payment,
        string $boKey
    ): ?array {
        $charge = $payment->charge;

        $hash = self::mixedAccountHash();

        if (
            !$charge ||

            $charge->status !==
                \App\Models\BillingCharge::STATUS_PENDING ||

            $charge->source_type !==
                \App\Models\BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||

            $charge->paid_at ||

            $payment->paid_at ||

            $payment->status !==
                BillingPayment::STATUS_PENDING ||

            $payment->currency !== 'EUR' ||

            $charge->currency !== 'EUR' ||

            data_get(
                $charge->metadata,
                'credit_issuance.state'
            ) !== 'issued' ||

            data_get(
                $charge->metadata,
                'credit_issuance.sandbox'
            ) !== false ||

            data_get(
                $charge->metadata,
                'credit_issuance.mb_key_hash'
            ) !== $hash ||

            data_get(
                $payment->metadata,
                'payment_kind'
            ) !== 'partial_credit_external' ||

            data_get(
                $payment->metadata,
                'mock'
            ) !== false ||

            data_get(
                $payment->metadata,
                'sandbox'
            ) !== false ||

            $payment->provider_reference !==
                $charge->number ||

            !preg_match(
                '/\ASAAS-[A-F0-9]{20}\z/',
                $charge->number
            ) ||

            !preg_match(
                '/\A[A-Za-z0-9_-]{1,255}\z/',
                (string) $payment->external_id
            ) ||

            !preg_match(
                '/\A[0-9]{9}\z/',
                (string) $payment->reference
            ) ||

            !preg_match(
                '/\A[0-9]{5}\z/',
                (string) $payment->entity
            )
        ) {
            throw new RuntimeException(
                'Pagamento misto incompatível para reconciliação.'
            );
        }

        $row = $this->readMixedRow($charge, $boKey);

        if ($row === null) {
            return null;
        }

        return $this->mixedEvidenceFromRow(
            $payment,
            $charge,
            $row,
            $hash
        );
    }

    private function mixedEvidenceFromRow(
        BillingPayment $payment,
        \App\Models\BillingCharge $charge,
        array $row,
        string $hash
    ): array {
        $key = trim(
            (string) config(
                'billing.providers.ifthenpay.mb_key',
                ''
            )
        );

        $raw = $row['amount'] ?? null;

        if (
            !is_string(
                $row['subEntity'] ?? null
            ) ||

            !hash_equals(
                $key,
                $row['subEntity']
            ) ||

            ($row['orderId'] ?? null) !==
                $charge->number ||

            ($row['requestId'] ?? null) !==
                $payment->external_id ||

            ($row['reference'] ?? null) !==
                $payment->reference ||

            (
                !is_string($raw) &&
                !is_int($raw) &&
                !is_float($raw)
            ) ||

            !preg_match(
                '/\A(0|[1-9][0-9]{0,9})(?:[.,]([0-9]{1,2}))?\z/',
                (string) $raw,
                $m
            ) ||

            $m[1].'.'.str_pad(
                $m[2] ?? '',
                2,
                '0'
            ) !== (string) $payment->amount ||

            (
                array_key_exists('currency', $row) &&
                $row['currency'] !== 'EUR'
            )
        ) {
            throw new RuntimeException(
                'Identidade ou montante externo incompatível.'
            );
        }

        // payments/read returns payment records.
        // Whenever a status field exists,
        // reject any non-final payment state.

        foreach (
            ['status', 'paymentStatus'] as $field
        ) {

            if (
                array_key_exists($field, $row) &&

                (
                    !is_string($row[$field]) ||

                    !in_array(
                        strtolower(
                            trim($row[$field])
                        ),
                        [
                            'paid',
                            'completed',
                            'confirmed',
                            'settled',
                            'success',
                        ],
                        true
                    )
                )
            ) {
                throw new RuntimeException(
                    'Pagamento externo não concluído.'
                );
            }
        }

        // Persist minimal evidence.
        // Never persist boKey or mbKey.

        $evidence = [
            'source' =>
                'ifthenpay_reconciliation',

            'received_at' =>
                now()->toIso8601String(),

            'order_id' =>
                $row['orderId'],

            'request_id' =>
                $row['requestId'],

            'reference' =>
                $row['reference'],

            'entity' =>
                $payment->entity,

            'provider_entity' =>
                $row['entity'] ?? null,

            'amount' =>
                (string) $raw,

            'payment_datetime' =>
                $row['paymentDate'] ?? null,

            'account_hash' =>
                $hash,
        ];

        self::assertMixedEvidence(
            $payment,
            $charge,
            $evidence
        );

        return $evidence;
    }

    private function readMixedRow(
        \App\Models\BillingCharge $charge,
        string $boKey
    ): ?array {
        // Query the original order, not a broad
        // list of potentially unrelated payments.

        $response = Http::acceptJson()
            ->asJson()
            ->timeout(
                max(
                    1,
                    (int) config(
                        'billing.providers.ifthenpay.reconciliation_timeout',
                        15
                    )
                )
            )
            ->post(
                (string) config(
                    'billing.providers.ifthenpay.reconciliation_url',
                    'https://api.ifthenpay.com/v2/payments/read'
                ),
                [
                    'boKey' => $boKey,
                    'orderId' => $charge->number,
                ]
            );

        $data = $response->json();

        if (
            !$response->successful() ||

            !is_array($data) ||

            !in_array(
                $data['status'] ?? null,
                [200, '200'],
                true
            ) ||

            !is_array(
                $data['payments'] ?? null
            ) ||

            !array_is_list(
                $data['payments']
            )
        ) {
            throw new RuntimeException(
                'Resposta externa de reconciliação inválida.'
            );
        }

        if ($data['payments'] === []) {
            return null;
        }

        if (
            count($data['payments']) !== 1 ||

            !is_array(
                $row = $data['payments'][0]
            )
        ) {
            throw new RuntimeException(
                'Evidência externa ambígua.'
            );
        }

        return $row;
    }

    /**
     * Recover an externally confirmed mixed payment.
     * Never issue a new reference.
     */
    public function recoverMissingMixed(
        string $id,
        \App\Models\User $actor
    ): BillingPayment {
        abort_unless($actor->isSuperAdmin(), 403);

        $reject = static function (string $message): never {
            throw ValidationException::withMessages([
                'payment' => $message,
            ]);
        };

        $snapshot = \App\Models\BillingCharge::query()
            ->useWritePdo()
            ->findOrFail($id);

        $hash = self::mixedAccountHash();

        $boKey = trim((string) config(
            'billing.providers.ifthenpay.backoffice_key',
            ''
        ));

        if (
            $boKey === '' ||
            !config('billing.providers.ifthenpay.enabled')
        ) {
            $reject('Integração Ifthenpay indisponível.');
        }

        $this->assertMissingMixed($snapshot, $hash);

        if ($snapshot->payments()->useWritePdo()->exists()) {
            $reject('Já existe pagamento local.');
        }

        // The provider lookup is read-only.
        // No financial transaction is held during HTTP.

        $row = $this->readMixedRow(
            $snapshot,
            $boKey
        );

        if ($row === null) {
            $reject(
                'Nenhum pagamento externo confirmado. Reserva preservada.'
            );
        }

        return \Illuminate\Support\Facades\DB::transaction(
            function () use (
                $snapshot,
                $hash,
                $row,
                $actor,
                $reject
            ): BillingPayment {

                // Lock order:
                // subscription -> charge -> payments -> wallet.

                $s = \App\Models\SaasSubscription::query()
                    ->lockForUpdate()
                    ->findOrFail($snapshot->source_id);

                $c = \App\Models\BillingCharge::query()
                    ->lockForUpdate()
                    ->findOrFail($snapshot->id);

                if (
                    $s->tenant_id !== $c->tenant_id ||
                    $c->getAttributes() !== $snapshot->getAttributes() ||
                    $c->payments()->lockForUpdate()->first()
                ) {
                    $reject(
                        'Cobrança alterada durante a recuperação.'
                    );
                }

                $this->assertMissingMixed($c, $hash);

                $entity = $row['entity'] ?? null;

                if (
                    !is_string($entity) ||
                    (
                        $entity !== 'MB' &&
                        !preg_match('/\A[0-9]{5}\z/', $entity)
                    ) ||
                    !is_string($row['requestId'] ?? null) ||
                    !preg_match(
                        '/\A[A-Za-z0-9_-]{1,255}\z/',
                        $row['requestId']
                    ) ||
                    !is_string($row['reference'] ?? null) ||
                    !preg_match('/\A[0-9]{9}\z/', $row['reference'])
                ) {
                    $reject('Identificadores externos inválidos.');
                }

                $external = data_get(
                    $c->metadata,
                    'credit_settlement.external_cents'
                );

                // Prepare a model in memory, without writing.
                // If the provider reports only MB, preserve NULL.

                $p = new BillingPayment([
                    'billing_charge_id' => $c->id,
                    'provider' => 'ifthenpay',
                    'method' => BillingPayment::METHOD_MULTIBANCO,
                    'status' => BillingPayment::STATUS_PENDING,
                    'amount' => sprintf(
                        '%d.%02d',
                        intdiv($external, 100),
                        $external % 100
                    ),
                    'currency' => 'EUR',
                    'external_id' => $row['requestId'],
                    'provider_reference' => $c->number,
                    'entity' => $entity === 'MB' ? null : $entity,
                    'reference' => $row['reference'],
                    'expires_at' => null,

                    'metadata' => [
                        'payment_kind' => 'partial_credit_external',
                        'order_id' => $c->number,
                        'request_id' => $row['requestId'],
                        'mock' => false,
                        'sandbox' => false,

                        'mixed_recovery' => [
                            'source' =>
                                'backoffice_mixed_missing_reference',

                            'provider_entity' => $entity,

                            'verified_by_user_id' =>
                                (string) $actor->id,

                            'verified_at' =>
                                now()->toIso8601String(),
                        ],
                    ],
                ]);

                // Reuse the exact verifier previously approved.

                $evidence = $this->mixedEvidenceFromRow(
                    $p,
                    $c,
                    $row,
                    $hash
                );

                // Conservative duplicate detection.
                // Never reuse an ambiguous reference.

                if (
                    BillingPayment::query()
                        ->where('provider', 'ifthenpay')
                        ->where(
                            fn ($q) => $q
                                ->where('external_id', $p->external_id)
                                ->orWhere('provider_reference', $c->number)
                                ->orWhere('reference', $p->reference)
                        )
                        ->lockForUpdate()
                        ->first()
                ) {
                    $reject('Identidade externa já registada.');
                }

                $meta = $c->metadata;

                $meta['credit_issuance']['state'] =
                    'issued';

                // Local reconstruction timestamp,
                // not the original external issuance date.

                $meta['credit_issuance']['issued_at'] =
                    now()->toIso8601String();

                $meta['credit_issuance']['recovered_at'] =
                    now()->toIso8601String();

                $c->metadata = $meta;

                $c->save();

                $p->save();

                // Existing settlement engine validates the
                // reservation and activates the subscription.
                //
                // Any failure rolls back reconstruction too.

                return $this->billing->confirmPaid(
                    $p,
                    $evidence
                );

            },
            1
        );
    }

    private function assertMissingMixed(
        \App\Models\BillingCharge $c,
        string $hash
    ): void {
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

        if (
            !$c->tenant_id ||
            $c->source_type !==
                \App\Models\BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
            $c->status !==
                \App\Models\BillingCharge::STATUS_PENDING ||
            $c->paid_at ||
            $c->currency !== 'EUR' ||
            !preg_match('/\ASAAS-[A-F0-9]{20}\z/', $c->number) ||
            data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
            data_get($c->metadata, 'credit_settlement.version') !== 1 ||
            data_get($c->metadata, 'credit_issuance.state') !== 'started' ||
            data_get($c->metadata, 'credit_issuance.sandbox') !== false ||
            data_get($c->metadata, 'credit_issuance.mb_key_hash') !== $hash ||
            self::mixedAccountHash() !== $hash ||
            !filled(data_get($c->metadata, 'credit_issuance.started_at')) ||
            data_get($c->metadata, 'credit_issuance.issued_at') !== null ||
            data_get($c->metadata, 'settlement_kind') !== null ||
            !is_int($credit) ||
            !is_int($external) ||
            !is_int($total) ||
            $credit <= 0 ||
            $external <= 0 ||
            $credit >= $total ||
            $external !== $total - $credit ||
            $total > 999999999999 ||
            sprintf(
                '%d.%02d',
                intdiv($total, 100),
                $total % 100
            ) !== (string) $c->total
        ) {
            throw ValidationException::withMessages([
                'payment' =>
                    'Emissão mista incerta incompatível. Reserva preservada.',
            ]);
        }
    }

    public function closeIssuedMixed(
        string $id,
        \App\Models\User $actor,
        array $input
    ): \App\Models\BillingCharge {
        abort_unless($actor->isSuperAdmin(), 403);

        $reject = static function (string $message): never {
            throw ValidationException::withMessages([
                'payment' => $message,
            ]);
        };

        $c = \App\Models\BillingCharge::query()
            ->useWritePdo()
            ->findOrFail($id);

        $payments = $c->payments()->useWritePdo()->get();

        if (
            $payments->count() !== 1 ||
            ($input['confirmation'] ?? null) !== $c->number ||
            ($input['provider_confirmed'] ?? null) !== true ||
            !is_string($input['external_reference'] ?? null) ||
            mb_strlen(trim($input['external_reference'])) < 5 ||
            mb_strlen($input['external_reference']) > 150 ||
            !is_string($input['notes'] ?? null) ||
            mb_strlen(trim($input['notes'])) < 20 ||
            mb_strlen($input['notes']) > 1000
        ) {
            $reject('Encerramento sem confirmação documental válida.');
        }

        $p = $payments->first();

        self::assertMixedClosureContext($p, $c, false);

        $p->setRelation('charge', $c);

        $boKey = trim((string) config(
            'billing.providers.ifthenpay.backoffice_key',
            ''
        ));

        if (
            $boKey === '' ||
            !config('billing.providers.ifthenpay.enabled')
        ) {
            $reject('Integração Ifthenpay indisponível.');
        }

        // An empty lookup is necessary, but is not proof of cancellation.
        // The administrator must have independent provider evidence.

        if ($this->mixedEvidence($p, $boKey) !== null) {
            $reject('Existe pagamento externo. A reserva foi preservada.');
        }

        return \Illuminate\Support\Facades\DB::transaction(
            function () use ($c, $p, $actor, $input, $reject) {

                [$locked, $charge] =
                    BillingService::lockPaymentContext($p->id, true);

                $s = \App\Models\SaasSubscription::query()
                    ->lockForUpdate()
                    ->findOrFail($charge->source_id);

                $all = $charge->payments()->lockForUpdate()->get();

                if (
                    $charge->getAttributes() !== $c->getAttributes() ||
                    $locked->getAttributes() !== $p->getAttributes() ||
                    $s->tenant_id !== $charge->tenant_id ||
                    $all->count() !== 1 ||
                    $all->first()->id !== $locked->id ||
                    \App\Models\SaasCouponRedemption::query()
                        ->where('billing_charge_id', $charge->id)
                        ->lockForUpdate()
                        ->first()
                ) {
                    $reject('Cobrança alterada durante o encerramento.');
                }

                self::assertMixedClosureContext(
                    $locked, $charge, false
                );

                if (
                    data_get($charge->metadata, 'credit_issuance.mb_key_hash')
                        !== self::mixedAccountHash()
                ) {
                    $reject('Conta Multibanco alterada.');
                }

                $closure = [
                    'kind' => 'provider_confirmed',
                    'closed_by_user_id' => (string) $actor->id,
                    'closed_at' => now()->toIso8601String(),
                    'external_reference' => trim($input['external_reference']),
                    'notes' => trim($input['notes']),
                    'provider_confirmation_declared' => true,
                    'payment_lookup_empty' => true,
                ];

                $meta = $charge->metadata;
                $meta['credit_closure'] = $closure;
                $meta['credit_issuance']['state'] = 'closed';
                $meta['credit_issuance']['closed_at'] = $closure['closed_at'];

                $charge->metadata = $meta;
                $charge->status = \App\Models\BillingCharge::STATUS_EXPIRED;

                $paymentMeta = $locked->metadata;
                $paymentMeta['credit_closure'] = $closure;

                $locked->metadata = $paymentMeta;
                $locked->status = BillingPayment::STATUS_EXPIRED;

                $charge->save();
                $locked->save();

                app(SaasCreditAllocationService::class)
                    ->releaseClosedPartial($charge);

                return $charge->refresh();

            },
            1
        );
    }

    private static function assertMixedClosureContext(
        BillingPayment $p,
        \App\Models\BillingCharge $c,
        bool $closed
    ): void {
        $credit = data_get($c->metadata, 'credit_settlement.amount_cents');
        $external = data_get($c->metadata, 'credit_settlement.external_cents');
        $total = data_get($c->metadata, 'credit_settlement.total_cents');

        $decimal = static fn (int $n): string =>
            sprintf('%d.%02d', intdiv($n, 100), $n % 100);

        $closure = data_get($c->metadata, 'credit_closure');

        if (
            !$c->tenant_id ||
            $c->source_type !== \App\Models\BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
            $p->billing_charge_id !== $c->id ||
            $c->paid_at || $p->paid_at ||
            $c->currency !== 'EUR' || $p->currency !== 'EUR' ||
            $c->status !== ($closed ? 'expired' : 'pending') ||
            $p->status !== ($closed ? 'expired' : 'pending') ||
            $p->provider !== 'ifthenpay' ||
            $p->method !== BillingPayment::METHOD_MULTIBANCO ||
            !$p->expires_at || !$p->expires_at->isPast() ||
            $p->provider_reference !== $c->number ||
            !preg_match('/\ASAAS-[A-F0-9]{20}\z/', $c->number) ||
            !preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', (string) $p->external_id) ||
            !preg_match('/\A[0-9]{5}\z/', (string) $p->entity) ||
            !preg_match('/\A[0-9]{9}\z/', (string) $p->reference) ||
            data_get($p->metadata, 'mock') !== false ||
            data_get($p->metadata, 'sandbox') !== false ||
            data_get($p->metadata, 'payment_kind') !== 'partial_credit_external' ||
            data_get($p->metadata, 'order_id') !== $c->number ||
            data_get($p->metadata, 'request_id') !== $p->external_id ||
            data_get($c->metadata, 'renewal') !== true ||
            data_get($c->metadata, 'initial_checkout') !== false ||
            data_get($c->metadata, 'advance_issuance') !== null ||
            data_get($c->metadata, 'settlement_kind') !== null ||
            data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
            data_get($c->metadata, 'credit_settlement.version') !== 1 ||
            data_get($c->metadata, 'credit_issuance.state') !==
                ($closed ? 'closed' : 'issued') ||
            data_get($c->metadata, 'credit_issuance.sandbox') !== false ||
            !filled(data_get($c->metadata, 'credit_issuance.started_at')) ||
            !filled(data_get($c->metadata, 'credit_issuance.issued_at')) ||
            !preg_match(
                '/\A[a-f0-9]{64}\z/',
                (string) data_get($c->metadata, 'credit_issuance.mb_key_hash')
            ) ||
            !is_int($credit) || !is_int($external) || !is_int($total) ||
            $credit <= 0 || $external <= 0 || $credit >= $total ||
            $external !== $total - $credit ||
            $total > 999999999999 ||
            $decimal($total) !== (string) $c->total ||
            $decimal($external) !== (string) $p->amount ||
            (string) $c->subtotal !== (string) $c->total ||
            (string) $c->discount !== '0.00' ||
            (!$closed && (
                $closure !== null ||
                data_get($p->metadata, 'credit_closure') !== null ||
                data_get($p->metadata, 'late_payment_review.state')
            )) ||
            ($closed && (
                !is_array($closure) ||
                $closure !== data_get($p->metadata, 'credit_closure') ||
                ($closure['kind'] ?? null) !== 'provider_confirmed' ||
                ($closure['provider_confirmation_declared'] ?? null) !== true ||
                ($closure['payment_lookup_empty'] ?? null) !== true ||
                !filled($closure['closed_by_user_id'] ?? null) ||
                !filled($closure['external_reference'] ?? null) ||
                !filled($closure['notes'] ?? null) ||
                !filled($closure['closed_at'] ?? null) ||
                data_get($c->metadata, 'credit_issuance.closed_at') !==
                    ($closure['closed_at'] ?? null)
            ))
        ) {
            throw ValidationException::withMessages([
                'payment' => 'Encerramento misto incompatível. Reserva preservada.',
            ]);
        }
    }

    public static function assertClosedMixed(
        BillingPayment $p,
        \App\Models\BillingCharge $c
    ): void {
        self::assertMixedClosureContext($p, $c, true);
    }

    public function verifyClosedMixed(
        BillingPayment $payment,
        string $boKey,
        ?string $actorId = null
    ): bool {
        $p = BillingPayment::query()
            ->useWritePdo()
            ->findOrFail($payment->id);

        $c = $p->charge()->useWritePdo()->firstOrFail();

        self::assertClosedMixed($p, $c);

        $hash = self::mixedAccountHash();

        if (
            data_get($c->metadata, 'credit_issuance.mb_key_hash') !== $hash ||
            data_get($p->metadata, 'late_payment_review.state') !== 'reported'
        ) {
            throw new RuntimeException('Regularização mista incompatível.');
        }

        $row = $this->readMixedRow($c, $boKey);

        if ($row === null) {
            return false;
        }

        $evidence = $this->mixedEvidenceFromRow(
            $p, $c, $row, $hash
        );

        return \Illuminate\Support\Facades\DB::transaction(
            function () use ($p, $c, $evidence, $actorId): bool {

                [$locked, $charge] =
                    BillingService::lockPaymentContext($p->id, true);

                if (
                    $locked->getAttributes() !== $p->getAttributes() ||
                    $charge->getAttributes() !== $c->getAttributes()
                ) {
                    return false;
                }

                self::assertClosedMixed($locked, $charge);
                self::assertMixedEvidence($locked, $charge, $evidence);

                $meta = $locked->metadata;

                $meta['late_payment_review']['state'] =
                    'verified_for_manual_review';

                $meta['late_payment_review']['verified_at'] =
                    now()->toIso8601String();

                $meta['late_payment_review']['verification_source'] =
                    'ifthenpay_payments_read';

                $meta['late_payment_review']['verification_trigger'] =
                    $actorId ? 'backoffice_manual' : 'scheduled';

                if ($actorId) {
                    $meta['late_payment_review']['verified_by_user_id'] =
                        $actorId;
                }

                $meta['mixed_late_verification'] = $evidence;

                // No settlement, no access and no credit consumption.
                $locked->metadata = $meta;
                $locked->save();

                return true;
            },
            1
        );
    }

    private static function mixedAccountHash(): string
    {
        $key = trim(
            (string) config(
                'billing.providers.ifthenpay.mb_key',
                ''
            )
        );

        $appKey = (string) config('app.key');

        if (
            $key === '' ||

            $appKey === '' ||

            config(
                'billing.providers.ifthenpay.sandbox',
                true
            ) !== false
        ) {
            throw new RuntimeException(
                'Conta Multibanco indisponível para reconciliação.'
            );
        }

        return hash_hmac(
            'sha256',
            $key,
            $appKey
        );
    }

    /**
     * Recheck provider account and payment date
     * after BillingService acquires its financial locks.
     */
    public static function assertMixedEvidence(
        BillingPayment $payment,
        \App\Models\BillingCharge $charge,
        array $evidence
    ): void {
        $raw =
            $evidence['payment_datetime'] ?? null;

        $hash =
            $evidence['account_hash'] ?? null;

        $entity =
            $evidence['provider_entity'] ?? null;

        $started = data_get(
            $charge->metadata,
            'credit_issuance.started_at'
        );

        if (
            !is_string($hash) ||

            !hash_equals(
                self::mixedAccountHash(),
                $hash
            ) ||

            !hash_equals(
                (string) data_get(
                    $charge->metadata,
                    'credit_issuance.mb_key_hash'
                ),
                $hash
            ) ||

            !is_string($entity) ||

            !in_array(
                $entity,
                [
                    'MB',
                    $payment->entity,
                ],
                true
            ) ||

            !is_string($started) ||

            $started === '' ||

            !is_string($raw) ||

            !preg_match(
                '/\A[0-9]{2}-[0-9]{2}-[0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/',
                $raw
            )
        ) {
            throw new RuntimeException(
                'Conta, entidade ou data externa incompatível.'
            );
        }

        $date =
            \DateTimeImmutable::createFromFormat(
                '!d-m-Y H:i:s',
                $raw,
                new \DateTimeZone('Europe/Lisbon')
            );

        if (
            !$date ||

            $date->format('d-m-Y H:i:s') !== $raw ||

            $date->getTimestamp() <
                (new \DateTimeImmutable($started))
                    ->getTimestamp() ||

            $date->getTimestamp() >
                now()->timestamp
        ) {
            throw new RuntimeException(
                'Data externa fora do intervalo de emissão.'
            );
        }
    }

    private function isPaid(
        BillingPayment $payment,
        string $backofficeKey
    ): bool {
        $url =
            (string) config(
                'billing.providers.ifthenpay.reconciliation_url',
                'https://api.ifthenpay.com/v2/payments/read'
            );

        try {
            $response =
                Http::acceptJson()
                    ->asJson()
                    ->timeout(
                        max(
                            1,
                            (int) config(
                                'billing.providers.ifthenpay.reconciliation_timeout',
                                15
                            )
                        )
                    )
                    ->post(
                        $url,
                        [
                            'boKey' =>
                                $backofficeKey,

                            'reference' =>
                                $payment
                                    ->reference,

                            'requestId' =>
                                $payment
                                    ->external_id,

                            'amount' =>
                                number_format(
                                    (float) $payment
                                        ->amount,
                                    2,
                                    '.',
                                    ''
                                ),

                            'orderId' =>
                                $payment
                                    ->provider_reference,

                            'dateStart' =>
                                null,

                            'dateEnd' =>
                                null,
                        ]
                    );
        } catch (ConnectionException $exception) {
            throw new RuntimeException(
                'Não foi possível comunicar com a Ifthenpay durante a reconciliação.',
                0,
                $exception
            );
        }

        if ($response->status() === 403) {
            throw new RuntimeException(
                'A Ifthenpay recusou a Backoffice Key.'
            );
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                sprintf(
                    'A Ifthenpay respondeu com HTTP %d durante a reconciliação.',
                    $response->status()
                )
            );
        }

        $data =
            $response->json();

        if (! is_array($data)) {
            throw new RuntimeException(
                'A Ifthenpay devolveu uma resposta inválida durante a reconciliação.'
            );
        }

        $payments =
            $data['payments']
            ?? null;

        if ($payments === null) {
            return false;
        }

        if (! is_array($payments)) {
            throw new RuntimeException(
                'A lista de pagamentos devolvida pela Ifthenpay é inválida.'
            );
        }

        // A API devolve uma lista de pagamentos.
        // Uma lista nao vazia nao comprova que esta
        // cobranca especifica tenha sido liquidada.

        $expectedAmount = number_format(
            (float) $payment->amount,
            2,
            '.',
            ''
        );

        foreach ($payments as $item) {
            if (! is_array($item)) {
                continue;
            }

            $reference = trim((string) (
                $item['reference']
                ?? $item['Referencia']
                ?? ''
            ));

            $requestId = trim((string) (
                $item['requestId']
                ?? $item['request_id']
                ?? ''
            ));

            $orderId = trim((string) (
                $item['orderId']
                ?? $item['order_id']
                ?? ''
            ));

            $rawAmount = str_replace(
                ',',
                '.',
                trim((string) (
                    $item['amount']
                    ?? $item['Valor']
                    ?? ''
                ))
            );

            if (! preg_match(
                '/\A\d+(?:\.\d{1,2})?\z/D',
                $rawAmount
            )) {
                continue;
            }

            $actualAmount = number_format(
                (float) $rawAmount,
                2,
                '.',
                ''
            );

            if (
                $reference !== (string) $payment->reference ||
                $requestId !== (string) $payment->external_id ||
                $orderId !== (string) $payment->provider_reference ||
                $actualAmount !== $expectedAmount
            ) {
                continue;
            }

            // A API de listagem destina-se a pagamentos
            // concluidos. Se devolver estado explicito,
            // este nao pode indicar pendencia ou falha.

            $status = strtolower(trim((string) (
                $item['status']
                ?? $item['paymentStatus']
                ?? 'paid'
            )));

            if (! in_array(
                $status,
                [
                    'paid',
                    'completed',
                    'confirmed',
                    'settled',
                    'success',
                ],
                true
            )) {
                continue;
            }

            // Se a entidade for devolvida, confirmar
            // que corresponde tambem a esta referencia.

            $entity = $item['entity']
                ?? $item['Entidade']
                ?? null;

            if (
                $entity !== null &&
                trim((string) $entity) !==
                    trim((string) $payment->entity)
            ) {
                continue;
            }

            return true;
        }

        return false;
    }
}