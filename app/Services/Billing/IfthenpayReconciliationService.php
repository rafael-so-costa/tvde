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