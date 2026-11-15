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

            try {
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
                            $exception
                                ->getMessage(),
                    ]
                );
            }
        }

        return $result;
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