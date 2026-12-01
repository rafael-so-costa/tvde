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
        $snapshotCharge = $payment->charge;

        $created = DB::transaction(
            function () use ($payment, $snapshotCharge, $evidence): bool {
                [$locked, $charge] = BillingService::lockPaymentContext($payment->id, true);

                if (
                    !$this->eligible($locked, $charge) ||
                    !$this->sameContext($payment, $snapshotCharge, $locked, $charge) ||
                    !$this->matchesCallback($locked, $evidence)
                ) {
                    throw ValidationException::withMessages([
                        'payment' =>
                            'Pagamento não elegível para reconciliação tardia.',
                    ]);
                }

                if (
                    data_get($charge->metadata, 'credit_settlement.kind')
                        === 'partial_credit'
                ) {
                    IfthenpayReconciliationService::assertClosedMixed(
                        $locked,
                        $charge
                    );

                    $raw = $evidence['amount'] ?? null;

                    if (
                        !is_string($raw) ||
                        !preg_match(
                            '/\A(0|[1-9][0-9]{0,9})(?:[.,]([0-9]{1,2}))?\z/',
                            $raw,
                            $m
                        ) ||
                        $m[1].'.'.str_pad($m[2] ?? '', 2, '0') !==
                            (string) $locked->amount ||
                        ($evidence['order_id'] ?? null) !== $locked->provider_reference ||
                        ($evidence['request_id'] ?? null) !== $locked->external_id ||
                        ($evidence['reference'] ?? null) !== $locked->reference ||
                        ($evidence['entity'] ?? null) !== $locked->entity ||
                        !is_string($evidence['payment_datetime'] ?? null) ||
                        trim($evidence['payment_datetime']) === '' ||
                        strlen($evidence['payment_datetime']) > 100
                    ) {
                        throw ValidationException::withMessages([
                            'payment' => 'Evidência tardia mista incompatível.',
                        ]);
                    }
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

        $payments = BillingPayment::query()->useWritePdo()
            ->with('charge')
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

            $mixed = false;

            try {
                $mixed = data_get(
                    $payment->charge?->metadata,
                    'credit_settlement.kind'
                ) === 'partial_credit';

                if ($mixed) {

                    $verified = app(
                        IfthenpayReconciliationService::class
                    )->verifyClosedMixed(
                        $payment,
                        $key,
                        $verifiedBy
                    );

                    if ($verified) {
                        $result['verified']++;
                    } else {
                        $result['unconfirmed']++;
                    }

                    continue;
                }

                $snapshotCharge = $payment->charge;

                if (
                    !$snapshotCharge ||
                    !$this->conventionalEligible($payment, $snapshotCharge)
                ) {
                    $result['errors']++;
                    continue;
                }


                if (!$this->confirmedByProvider($payment, $key)) {
                    $result['unconfirmed']++;
                    continue;
                }

                $updated = DB::transaction(
                    function () use (
                        $payment,
                        $snapshotCharge,
                        $paymentId,
                        $verifiedBy,
                        $key
                    ): bool {
                        [$locked, $charge] = BillingService::lockPaymentContext($payment->id, true);

                        if (
                            !$this->conventionalEligible($locked, $charge) ||
                            !$this->sameContext($payment, $snapshotCharge, $locked, $charge) ||
                            $locked->getAttributes() !== $payment->getAttributes() ||
                            trim((string) config('billing.providers.ifthenpay.backoffice_key', '')) !== $key
                        ) {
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
                } else {
                    $result['unconfirmed']++;
                }
            } catch (Throwable $exception) {
                $result['errors']++;

                Log::warning(
                    'FrotaPro: falha ao reconciliar pagamento tardio.',
                    [
                        'billing_payment_id' => $payment->id,
                        'error' => $mixed ? $exception::class : $exception->getMessage(),
                    ]
                );
            }
        }

        return $result;
    }

    private function decimalAmount(string $value): ?string
    {
        if (!preg_match('/\A([0-9]{1,10})(?:[.,]([0-9]{1,2}))?\z/', $value, $m)) {
            return null;
        }

        return (string) (int) $m[1].'.'.str_pad($m[2] ?? '', 2, '0');
    }

    private function sameContext(
        BillingPayment $snapshot,
        ?BillingCharge $snapshotCharge,
        BillingPayment $locked,
        BillingCharge $charge
    ): bool {
        if (!$snapshotCharge ||
            $snapshotCharge->getAttributes() !== $charge->getAttributes() ||
            $locked->paid_at !== null || $charge->paid_at !== null ||
            (string) $snapshot->amount !== (string) $locked->amount
        ) {
            return false;
        }

        foreach (['id', 'billing_charge_id', 'provider', 'method', 'status',
            'external_id', 'provider_reference', 'entity', 'reference', 'currency'] as $field) {
            if ($snapshot->{$field} !== $locked->{$field}) {
                return false;
            }
        }

        return true;
    }

    private function matchesCallback(BillingPayment $p, array $evidence): bool
    {
        $raw = $evidence['amount'] ?? null;
        $date = $evidence['payment_datetime'] ?? null;

        return is_string($raw) &&
            $this->decimalAmount($raw) === (string) $p->amount &&
            (string) $p->amount !== '0.00' &&
            ($evidence['order_id'] ?? null) === $p->provider_reference &&
            ($evidence['request_id'] ?? null) === $p->external_id &&
            ($evidence['entity'] ?? null) === $p->entity &&
            ($evidence['reference'] ?? null) === $p->reference &&
            is_string($date) && trim($date) !== '' && strlen($date) <= 100;
    }

    private function conventionalEligible(BillingPayment $p, BillingCharge $c): bool
    {
        $amount = $this->decimalAmount((string) $p->amount);

        return $this->eligible($p, $c) &&
            $p->paid_at === null && $c->paid_at === null &&
            data_get($c->metadata, 'credit_settlement') === null &&
            !(bool) data_get($p->metadata, 'mock', false) &&
            !(bool) data_get($p->metadata, 'sandbox', false) &&
            filled($p->reference) && filled($p->external_id) &&
            filled($p->provider_reference) &&
            $amount !== null && $amount !== '0.00' &&
            $amount === (string) $c->total && $p->currency === $c->currency;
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

        $expectedAmount = $this->decimalAmount((string) $payment->amount);

        if ($expectedAmount === null || $expectedAmount === '0.00') {
            return false;
        }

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

        if (count($data['payments']) !== 1 ||
            (array_key_exists('status', $data) && (string) $data['status'] !== '200')
        ) {
            return false;
        }

        $item = array_values($data['payments'])[0];

        if (!is_array($item)) {
            return false;
        }

        $raw = $item['amount'] ?? null;

        if ((!is_string($raw) && !is_int($raw) && !is_float($raw)) ||
            $this->decimalAmount((string) $raw) !== $expectedAmount ||
            ($item['reference'] ?? null) !== $payment->reference ||
            ($item['requestId'] ?? null) !== $payment->external_id ||
            ($item['orderId'] ?? null) !== $payment->provider_reference ||
            (array_key_exists('entity', $item) &&
                !in_array($item['entity'], ['MB', $payment->entity], true))
        ) {
            return false;
        }

        foreach (['status', 'paymentStatus'] as $field) {
            if (array_key_exists($field, $item) &&
                (!is_string($item[$field]) || !in_array(
                    strtolower(trim($item[$field])),
                    ['paid', 'completed', 'confirmed', 'settled', 'success'],
                    true
                ))
            ) {
                return false;
            }
        }

        return true;
    }
}
