<?php

namespace App\Services\Billing;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SaasCreditGrantService
{
    public function grant(
        string $id,
        User $actor,
        string $notes
    ): array {
        abort_unless(
            $actor->isSuperAdmin(),
            403
        );

        abort_unless(
            config('billing.credits.enabled', false) === true,
            503
        );

        $notes = trim($notes);

        if (
            mb_strlen($notes) < 20 ||
            mb_strlen($notes) > 2000
        ) {
            $this->reject('Justificação inválida.');
        }

        $payment = BillingPayment::query()
            ->useWritePdo()
            ->with('charge')
            ->findOrFail($id);

        $charge = $payment->charge;

        $cents = $this->eligible(
            $payment,
            $charge
        );

        // Consult the provider before acquiring database locks.

        $evidence = $this->verify(
            $payment,
            $charge,
            $cents
        );

        return DB::transaction(function () use (
            $payment,
            $charge,
            $actor,
            $notes,
            $cents,
            $evidence
        ): array {

            // Preserve the existing financial lock order:
            // subscription -> charge -> payment.

            [$p, $c] =
                BillingService::lockPaymentContext(
                    $payment->id,
                    true
                );

            if (
                $p->getAttributes() !==
                    $payment->getAttributes() ||

                $c->getAttributes() !==
                    $charge->getAttributes() ||

                $this->eligible($p, $c) !== $cents ||

                !SaasSubscription::query()
                    ->whereKey($c->source_id)
                    ->where('tenant_id', $c->tenant_id)
                    ->lockForUpdate()
                    ->first() ||

                $c->payments()
                    ->lockForUpdate()
                    ->get()
                    ->count() !== 1 ||

                \App\Models\SaasCouponRedemption::query()
                    ->where('billing_charge_id', $c->id)
                    ->lockForUpdate()
                    ->first()
            ) {
                $this->reject(
                    'A situação foi alterada ou existe uma cobrança incompatível.'
                );
            }

            $duplicate = BillingPayment::query()
                ->where('provider', 'ifthenpay')
                ->where('id', '<>', $p->id)
                ->where(
                    fn ($q) => $q
                        ->where(
                            'external_id',
                            $p->external_id
                        )
                        ->orWhere(
                            'provider_reference',
                            $p->provider_reference
                        )
                )
                ->lockForUpdate()
                ->first();

            if ($duplicate) {
                $this->reject(
                    'Identidade externa associada a outro pagamento.'
                );
            }

            $key = hash(
                'sha256',
                'ifthenpay:' .
                strtolower((string) $p->external_id)
            );

            if (
                DB::table('saas_credit_grants')
                    ->where(
                        'provider_request_key',
                        $key
                    )
                    ->orWhere(
                        'billing_payment_id',
                        $p->id
                    )
                    ->orWhere(
                        'billing_charge_id',
                        $c->id
                    )
                    ->lockForUpdate()
                    ->first()
            ) {
                $this->reject(
                    'Este pagamento já originou um crédito.'
                );
            }

            $grantId = (string) Str::uuid();

            $now = now();

            DB::table('saas_credit_grants')->insert([
                'id' => $grantId,

                'tenant_id' =>
                    $c->tenant_id,

                'billing_payment_id' =>
                    $p->id,

                'billing_charge_id' =>
                    $c->id,

                'provider_request_key' =>
                    $key,

                'amount_cents' =>
                    $cents,

                'currency' =>
                    'EUR',

                'granted_by_user_id' =>
                    $actor->id,

                'notes' =>
                    $notes,

                'evidence' =>
                    json_encode(
                        $evidence,
                        JSON_THROW_ON_ERROR
                    ),

                'created_at' =>
                    $now,
            ]);

            // Close the review in the same transaction.
            // An external refund cannot subsequently be
            // recorded through the old resolution flow.

            $meta = $p->metadata;

            $review = $meta['late_payment_review'];

            $events = $review['events'] ?? [];

            if (!is_array($events)) {
                $this->reject(
                    'Histórico de revisão incompatível.'
                );
            }

            $review['resolution'] = [
                'type' =>
                    'internal_credit_granted',

                'credit_grant_id' =>
                    $grantId,

                'external_reference' =>
                    $p->external_id,

                'notes' =>
                    $notes,

                'recorded_at' =>
                    $now->toIso8601String(),

                'recorded_by_user_id' =>
                    (string) $actor->id,

                'externally_declared' =>
                    false,
            ];

            $events[] = [
                'action' =>
                    'record_resolution',

                'from_state' =>
                    'under_review',

                'to_state' =>
                    'resolution_recorded',

                'resolution_type' =>
                    'internal_credit_granted',

                'credit_grant_id' =>
                    $grantId,

                'external_reference' =>
                    $p->external_id,

                'at' =>
                    $now->toIso8601String(),

                'by_user_id' =>
                    (string) $actor->id,

                'notes' =>
                    $notes,
            ];

            $review['events'] = $events;

            $review['state'] =
                'resolution_recorded';

            $review['updated_at'] =
                $now->toIso8601String();

            $meta['late_payment_review'] = $review;

            $p->metadata = $meta;

            $p->save();

            // Do not mark the original expired charge as paid.
            // No subscription period is granted at this stage.

            return [
                'id' => $grantId,

                'amount_cents' => $cents,

                'currency' => 'EUR',
            ];

        }, 1);
    }

    public function canGrant(
        BillingPayment $payment,
        ?BillingCharge $charge
    ): bool {
        if (
            config('billing.credits.enabled', false) !== true
        ) {
            return false;
        }

        try {
            return $this->eligible(
                $payment,
                $charge
            ) > 0;

        } catch (ValidationException) {
            return false;
        }
    }

    private function eligible(
        BillingPayment $p,
        ?BillingCharge $c
    ): int {
        $key = trim((string) config(
            'billing.providers.ifthenpay.mb_key',
            ''
        ));

        if (
            !$c ||

            !$c->tenant_id ||

            $c->source_type !==
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||

            data_get(
                $c->metadata,
                'advance_payment'
            ) !== true ||

            $c->status !==
                BillingCharge::STATUS_EXPIRED ||

            $c->paid_at ||

            $p->status !==
                BillingPayment::STATUS_EXPIRED ||

            $p->paid_at ||

            $p->provider !== 'ifthenpay' ||

            $p->method !==
                BillingPayment::METHOD_MULTIBANCO ||

            (bool) data_get(
                $p->metadata,
                'mock',
                false
            ) ||

            (bool) data_get(
                $p->metadata,
                'sandbox',
                false
            ) ||

            $p->currency !== 'EUR' ||

            $c->currency !== 'EUR' ||

            $p->provider_reference !==
                $c->number ||

            !filled($p->external_id) ||

            !preg_match(
                '/\A[0-9]{5}\z/',
                (string) $p->entity
            ) ||

            !preg_match(
                '/\A[0-9]{9}\z/',
                (string) $p->reference
            ) ||

            data_get(
                $p->metadata,
                'late_payment_review.state'
            ) !== 'under_review' ||

            data_get(
                $p->metadata,
                'late_payment_review.resolution'
            ) !== null ||

            data_get(
                $p->metadata,
                'late_payment_review.refund_request'
            ) !== null ||

            !filled(data_get(
                $p->metadata,
                'late_payment_review.verified_at'
            )) ||

            data_get(
                $p->metadata,
                'late_payment_review.verification_source'
            ) !== 'ifthenpay_payments_read' ||

            data_get(
                $c->metadata,
                'advance_closure.kind'
            ) !== 'provider_confirmed' ||

            data_get(
                $c->metadata,
                'advance_issuance.state'
            ) !== 'closed' ||

            data_get(
                $c->metadata,
                'advance_issuance.sandbox'
            ) !== false ||

            !config(
                'billing.providers.ifthenpay.enabled'
            ) ||

            config(
                'billing.providers.ifthenpay.sandbox',
                true
            ) !== false ||

            $key === '' ||

            data_get(
                $c->metadata,
                'advance_issuance.mb_key_hash'
            ) !== hash_hmac(
                'sha256',
                $key,
                (string) config('app.key')
            )
        ) {
            $this->reject(
                'Pagamento não elegível para crédito interno.'
            );
        }

        $cents = $this->cents(
            (string) $p->amount
        );

        if (
            $cents === null ||

            $cents <= 0 ||

            $cents !== $this->cents(
                (string) $c->total
            )
        ) {
            $this->reject(
                'Montante incompatível.'
            );
        }

        return $cents;
    }

    private function verify(
        BillingPayment $p,
        BillingCharge $c,
        int $cents
    ): array {
        $key = trim((string) config(
            'billing.providers.ifthenpay.backoffice_key',
            ''
        ));

        $mbKey = trim((string) config(
            'billing.providers.ifthenpay.mb_key',
            ''
        ));

        if ($key === '') {
            $this->reject(
                'Backoffice Key não configurada.'
            );
        }

        try {

            $response = Http::acceptJson()
                ->asJson()
                ->timeout(15)
                ->post(
                    (string) config(
                        'billing.providers.ifthenpay.reconciliation_url',
                        'https://api.ifthenpay.com/v2/payments/read'
                    ),
                    [
                        'boKey' => $key,
                        'orderId' => $c->number,
                    ]
                );

            $data = $response->json();

        } catch (\Throwable) {

            $this->reject(
                'Consulta externa indisponível.'
            );
        }

        if (
            !$response->successful() ||

            !is_array($data) ||

            (string) ($data['status'] ?? '') !== '200' ||

            !is_array($data['payments'] ?? null) ||

            count($data['payments']) !== 1
        ) {
            $this->reject(
                'Não existe confirmação externa inequívoca.'
            );
        }

        $row = array_values($data['payments'])[0];

        $state = is_array($row)
            ? (
                $row['status']
                ?? $row['paymentStatus']
                ?? 'paid'
            )
            : null;

        if (
            !is_array($row) ||

            ($row['orderId'] ?? null) !==
                $c->number ||

            ($row['requestId'] ?? null) !==
                $p->external_id ||

            ($row['reference'] ?? null) !==
                $p->reference ||

            ($row['subEntity'] ?? null) !==
                $mbKey ||

            !in_array(
                $row['entity'] ?? null,
                ['MB', (string) $p->entity],
                true
            ) ||

            !is_scalar($row['amount'] ?? null) ||

            is_bool($row['amount']) ||

            $this->cents(
                (string) $row['amount']
            ) !== $cents ||

            !is_string($state) ||

            !in_array(
                strtolower(trim($state)),
                [
                    'paid',
                    'completed',
                    'confirmed',
                    'settled',
                    'success',
                ],
                true
            ) ||

            !is_string(
                $row['paymentDate'] ?? null
            )
        ) {
            $this->reject(
                'Identidade ou montante externo incompatível.'
            );
        }

        $date = \DateTimeImmutable::createFromFormat(
            '!d-m-Y H:i:s',
            $row['paymentDate'],
            new \DateTimeZone('Europe/Lisbon')
        );

        if (
            !$date ||

            $date->format('d-m-Y H:i:s') !==
                $row['paymentDate']
        ) {
            $this->reject(
                'Data externa inválida.'
            );
        }

        // Store evidence, but never the provider credentials.

        return [
            'source' =>
                'ifthenpay_payments_read',

            'order_id' =>
                $c->number,

            'request_id' =>
                $p->external_id,

            'reference' =>
                $p->reference,

            'amount_cents' =>
                $cents,

            'provider_payment_date' =>
                $row['paymentDate'],

            'verified_at' =>
                now()->toIso8601String(),
        ];
    }

    private function cents(
        string $value
    ): ?int {
        if (!preg_match(
            '/\A(0|[1-9][0-9]{0,9})(?:[.,]([0-9]{1,2}))?\z/',
            trim($value),
            $m
        )) {
            return null;
        }

        return
            (int) $m[1] * 100 +
            (int) str_pad(
                $m[2] ?? '',
                2,
                '0'
            );
    }

    private function reject(
        string $message
    ): never {
        throw ValidationException::withMessages([
            'payment' => $message,
        ]);
    }
}
