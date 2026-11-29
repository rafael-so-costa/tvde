<?php

namespace App\Http\Controllers;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Services\Billing\IfthenpayLatePaymentService;
use App\Services\Billing\BillingService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class IfthenpayCallbackController extends Controller
{
    public function __construct(
        private BillingService $billing,
        private IfthenpayLatePaymentService $latePayments
    ) {}

    public function __invoke(Request $request): Response
    {
        $payload = [
            'key' =>
                $this->queryString(
                    $request,
                    'key'
                ),

            'order_id' =>
                $this->queryString(
                    $request,
                    'orderId'
                ),

            'amount' =>
                $this->queryString(
                    $request,
                    'amount'
                ),

            'request_id' =>
                $this->queryString(
                    $request,
                    'requestId'
                ),

            'entity' =>
                preg_replace(
                    '/\D+/',
                    '',
                    $this->queryString(
                        $request,
                        'entity'
                    )
                ) ?? '',

            'reference' =>
                preg_replace(
                    '/\D+/',
                    '',
                    $this->queryString(
                        $request,
                        'reference'
                    )
                ) ?? '',

            'payment_datetime' =>
                $this->queryString(
                    $request,
                    'payment_datetime'
                ),
        ];

        foreach (
            [
                'key',
                'order_id',
                'amount',
                'request_id',
                'entity',
                'reference',
                'payment_datetime',
            ] as $required
        ) {
            if (
                $payload[$required] === ''
            ) {
                return $this->reject(
                    'missing_' . $required,
                    $payload
                );
            }
        }

        $expectedKey =
            trim(
                (string) config(
                    'billing.providers.ifthenpay.callback_key',
                    ''
                )
            );

        if (
            $expectedKey === '' ||
            ! hash_equals(
                $expectedKey,
                $payload['key']
            )
        ) {
            return $this->reject(
                'invalid_antiphishing_key',
                $payload
            );
        }

        $callbackCents =
            $this->amountToCents(
                $payload['amount']
            );

        if (
            $callbackCents === null ||
            $callbackCents <= 0
        ) {
            return $this->reject(
                'invalid_amount',
                $payload
            );
        }

        $payment =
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
                    'provider_reference',
                    $payload['order_id']
                )
                ->where(
                    'external_id',
                    $payload['request_id']
                )
                ->where(function ($query) use ($payload) {

                    $query->where(
                        'entity',
                        $payload['entity']
                    );

                    if (
                        preg_match(
                            '/\A[0-9]{5}\z/',
                            $payload['entity']
                        )
                    ) {
                        $query->orWhere(
                            function ($recovered) {

                                $recovered
                                    ->whereNull('entity')
                                    ->where(
                                        'status',
                                        BillingPayment::STATUS_PAID
                                    )
                                    ->where(
                                        'metadata->advance_recovery->source',
                                        'backoffice_advance_missing_reference'
                                    )
                                    ->whereHas(
                                        'charge',
                                        fn ($charge) => $charge
                                            ->where(
                                                'source_type',
                                                BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                                            )
                                            ->where(
                                                'status',
                                                BillingCharge::STATUS_PAID
                                            )
                                            ->where(
                                                'metadata->advance_payment',
                                                true
                                            )
                                    );
                            }
                        );
                    }
                })
                ->where(
                    'reference',
                    $payload['reference']
                )
                ->latest()
                ->first();

        if (! $payment) {
            return $this->reject(
                'payment_not_found',
                $payload
            );
        }

        $paymentCents =
            $this->amountToCents(
                (string) $payment->amount
            );

        if (
            $paymentCents === null ||
            $paymentCents !==
            $callbackCents
        ) {
            return $this->reject(
                'amount_mismatch',
                $payload
            );
        }

        $isMixed = data_get(
            $payment->charge?->metadata,
            'credit_settlement.kind'
        ) === 'partial_credit';

        if (
            $isMixed &&
            (
                $this->queryString($request, 'entity') !== $payload['entity'] ||
                $this->queryString($request, 'reference') !== $payload['reference'] ||
                !in_array(
                    $payment->status,
                    [
                        BillingPayment::STATUS_PENDING,
                        BillingPayment::STATUS_PAID,
                    ],
                    true
                )
            )
        ) {
            return $this->reject(
                'mixed_payment_requires_review',
                $payload
            );
        }

        // Referência expirada comunicada como paga:
        // preservar evidência e reconciliar sem reativação imediata.
        if (
            $payment->status === BillingPayment::STATUS_EXPIRED
        ) {
            $charge = $payment->charge;

            if (
                $charge &&
                $charge->status === BillingCharge::STATUS_EXPIRED &&
                $charge->source_type ===
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION &&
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
                )
            ) {
                try {
                    $this->latePayments->recordCallback(
                        $payment,
                        [
                            'payment_datetime' =>
                                $payload['payment_datetime'],
                        ]
                    );
                } catch (ValidationException) {
                    return $this->reject(
                        'late_payment_review_rejected',
                        $payload
                    );
                }

                return response(
                    'OK',
                    200,
                    ['Content-Type' => 'text/plain']
                );
            }
        }

        if (
            ! in_array(
                $payment->status,
                [
                    BillingPayment::STATUS_PENDING,
                    BillingPayment::STATUS_PAID,
                ],
                true
            )
        ) {
            return $this->reject(
                'invalid_payment_status',
                $payload
            );
        }

        try {
            $this->billing
                ->confirmPaid(
                    $payment,
                    [
                        ...($isMixed ? ['source' => 'ifthenpay_callback'] : []),

                        'received_at' =>
                            now()
                                ->toIso8601String(),

                        'order_id' =>
                            $payload['order_id'],

                        'request_id' =>
                            $payload['request_id'],

                        'entity' =>
                            $payload['entity'],

                        'reference' =>
                            $payload['reference'],

                        'amount' =>
                            $payload['amount'],

                        'payment_datetime' =>
                            $payload['payment_datetime'],
                    ]
                );
        } catch (
            ValidationException
        ) {
            return $this->reject(
                'payment_confirmation_rejected',
                $payload
            );
        }

        return response(
            'OK',
            200,
            [
                'Content-Type' =>
                    'text/plain',
            ]
        );
    }

    private function queryString(
        Request $request,
        string $key
    ): string {
        $value =
            $request->query(
                $key
            );

        if (
            ! is_string($value) &&
            ! is_numeric($value)
        ) {
            return '';
        }

        return trim(
            (string) $value
        );
    }

    private function amountToCents(
        string $amount
    ): ?int {
        $normalized =
            str_replace(
                ',',
                '.',
                trim($amount)
            );

        if (
            ! preg_match(
                '/^\d+(?:\.\d{1,2})?$/',
                $normalized
            )
        ) {
            return null;
        }

        [
            $whole,
            $fraction,
        ] =
            array_pad(
                explode(
                    '.',
                    $normalized,
                    2
                ),
                2,
                '0'
            );

        return
            ((int) $whole * 100) +
            (int) str_pad(
                $fraction,
                2,
                '0'
            );
    }

    private function reject(
        string $reason,
        array $payload
    ): Response {
        Log::warning(
            'Callback Ifthenpay rejeitado.',
            [
                'reason' =>
                    $reason,

                'order_id' =>
                    $payload['order_id']
                    ?? null,

                'request_id' =>
                    $payload['request_id']
                    ?? null,

                'entity' =>
                    $payload['entity']
                    ?? null,

                'reference' =>
                    $payload['reference']
                    ?? null,

                'amount' =>
                    $payload['amount']
                    ?? null,
            ]
        );

        return response(
            'error',
            400,
            [
                'Content-Type' =>
                    'text/plain',
            ]
        );
    }
}