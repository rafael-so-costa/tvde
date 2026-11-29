<?php

namespace App\Services\Billing;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class IfthenpayLatePaymentService
{
    public function recordCallback(
        BillingPayment $payment,
        array $evidence
    ): void {
        $created = DB::transaction(
            function () use ($payment, $evidence): bool {
                [$locked, $charge] = BillingService::lockPaymentContext($payment->id);

                if (!$this->eligible($locked, $charge)) {
                    throw ValidationException::withMessages([
                        'payment' =>
                            'Pagamento não elegível para reconciliação tardia.',
                    ]);
                }

                $metadata = $locked->metadata ?? [];

                if (data_get(
                    $metadata,
                    'late_payment_review.state'
                )) {
                    return false;
                }

                $metadata['late_payment_review'] = [
                    'state' => 'reported',
                    'reported_at' => now()->toIso8601String(),
                    'payment_datetime' =>
                        $evidence['payment_datetime'] ?? null,
                    'source' => 'ifthenpay_callback',
                ];

                $locked->metadata = $metadata;
                $locked->save();

                return true;
            }
        );

        if ($created) {
            Log::warning(
                'FrotaPro: pagamento tardio comunicado.',
                [
                    'billing_payment_id' => $payment->id,
                    'status' => 'reported',
                ]
            );
        }
    }

    public function reconcile(
        ?int $limit = null,
        ?string $paymentId = null,
        ?string $verifiedBy = null
    ): array
    {
        $key = trim((string) config(
            'billing.providers.ifthenpay.backoffice_key',
            ''
        ));

        if ($key === '') {
            throw ValidationException::withMessages([
                'provider' => 'Backoffice Key não configurada.',
            ]);
        }

        $limit = max(1, min(100, $limit ?? 20));

        $payments = BillingPayment::query()
            ->where('provider', 'ifthenpay')
            ->where('method', BillingPayment::METHOD_MULTIBANCO)
            ->where('status', BillingPayment::STATUS_EXPIRED)
            ->where(
                'metadata->late_payment_review->state',
                'reported'
            )
            ->when(
                $paymentId !== null,
                fn ($query) =>
                    $query->whereKey($paymentId)
            )
            ->oldest('created_at')
            ->limit($limit)
            ->get();

        $result = [
            'checked' => 0,
            'verified' => 0,
            'unconfirmed' => 0,
            'errors' => 0,
        ];

        foreach ($payments as $payment) {
            $result['checked']++;

            try {
                if ($paymentId !== null) {

                    $charge = $payment->charge;

                    if (
                        !$charge ||
                        !$this->eligible($payment, $charge) ||
                        (bool) data_get(
                            $payment->metadata,
                            'mock',
                            false
                        ) ||
                        (bool) data_get(
                            $payment->metadata,
                            'sandbox',
                            false
                        ) ||
                        !filled($payment->reference) ||
                        !filled($payment->external_id) ||
                        !filled($payment->provider_reference) ||
                        (float) $payment->amount <= 0 ||
                        (string) $payment->amount !==
                            (string) $charge->total ||
                        $payment->currency !== $charge->currency
                    ) {
                        $result['errors']++;
                        continue;
                    }
                }

                if (!$this->confirmedByProvider($payment, $key)) {
                    $result['unconfirmed']++;
                    continue;
                }

                $updated = DB::transaction(
                    function () use (
                        $payment,
                        $paymentId,
                        $verifiedBy
                    ): bool {
                        [$locked, $charge] = BillingService::lockPaymentContext($payment->id);

                        if (!$this->eligible($locked, $charge)) {
                            return false;
                        }

                        $metadata = $locked->metadata ?? [];

                        if (
                            data_get(
                                $metadata,
                                'late_payment_review.state'
                            ) !== 'reported'
                        ) {
                            return false;
                        }

                        $metadata['late_payment_review']['state'] =
                            'verified_for_manual_review';

                        $metadata['late_payment_review']['verified_at'] =
                            now()->toIso8601String();

                        $metadata['late_payment_review']['verification_source'] =
                            'ifthenpay_payments_read';

                        if ($paymentId !== null) {

                            if (
                                (bool) data_get(
                                    $locked->metadata,
                                    'mock',
                                    false
                                ) ||
                                (bool) data_get(
                                    $locked->metadata,
                                    'sandbox',
                                    false
                                ) ||
                                $locked->reference !==
                                    $payment->reference ||
                                $locked->external_id !==
                                    $payment->external_id ||
                                $locked->provider_reference !==
                                    $payment->provider_reference ||
                                (string) $locked->amount !==
                                    (string) $payment->amount ||
                                (string) $locked->amount !==
                                    (string) $charge->total ||
                                $locked->currency !==
                                    $payment->currency ||
                                $locked->currency !==
                                    $charge->currency
                            ) {
                                return false;
                            }

                            $metadata['late_payment_review']['verified_by_user_id'] =
                                $verifiedBy;

                            $metadata['late_payment_review']['verification_trigger'] =
                                'backoffice_manual';
                        }

                        $locked->metadata = $metadata;
                        $locked->save();

                        return true;
                    }
                );

                if ($updated) {
                    $result['verified']++;

                    Log::warning(
                        'FrotaPro: pagamento tardio verificado; regularização financeira necessária.',
                        [
                            'billing_payment_id' => $payment->id,
                            'review_state' =>
                                'verified_for_manual_review',
                        ]
                    );
                }
            } catch (Throwable $exception) {
                $result['errors']++;

                Log::warning(
                    'FrotaPro: falha ao reconciliar pagamento tardio.',
                    [
                        'billing_payment_id' => $payment->id,
                        'error' => $exception->getMessage(),
                    ]
                );
            }
        }

        return $result;
    }

    private function eligible(
        BillingPayment $payment,
        BillingCharge $charge
    ): bool {
        return
            $payment->status === BillingPayment::STATUS_EXPIRED &&
            $charge->status === BillingCharge::STATUS_EXPIRED &&
            $charge->source_type ===
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION &&
            $payment->provider === 'ifthenpay' &&
            $payment->method ===
                BillingPayment::METHOD_MULTIBANCO &&
            (
                (bool) data_get(
                    $charge->metadata,
                    'renewal',
                    false
                ) ||
                (bool) data_get(
                    $charge->metadata,
                    'initial_checkout',
                    false
                )
            );
    }

    private function confirmedByProvider(
        BillingPayment $payment,
        string $key
    ): bool {
        $url = (string) config(
            'billing.providers.ifthenpay.reconciliation_url',
            'https://api.ifthenpay.com/v2/payments/read'
        );

        $expectedAmount = number_format(
            (float) $payment->amount,
            2,
            '.',
            ''
        );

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
            ->post($url, [
                'boKey' => $key,
                'reference' => $payment->reference,
                'requestId' => $payment->external_id,
                'orderId' => $payment->provider_reference,
                'amount' => $expectedAmount,
                'dateStart' => null,
                'dateEnd' => null,
            ]);

        if (!$response->successful()) {
            throw new RuntimeException(
                'Consulta de pagamentos Ifthenpay falhou: HTTP ' .
                $response->status()
            );
        }

        $data = $response->json();

        if (
            !is_array($data) ||
            !isset($data['payments']) ||
            !is_array($data['payments'])
        ) {
            throw new RuntimeException(
                'Resposta de reconciliação inválida.'
            );
        }

        foreach ($data['payments'] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $rawAmount = str_replace(
                ',',
                '.',
                (string) ($item['amount'] ?? '')
            );

            if (!preg_match(
                '/\A\d+(?:\.\d{1,2})?\z/',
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
                (string) ($item['reference'] ?? '') ===
                    (string) $payment->reference &&
                (string) ($item['requestId'] ?? '') ===
                    (string) $payment->external_id &&
                (string) ($item['orderId'] ?? '') ===
                    (string) $payment->provider_reference &&
                $actualAmount === $expectedAmount
            ) {
                return true;
            }
        }

        return false;
    }
}