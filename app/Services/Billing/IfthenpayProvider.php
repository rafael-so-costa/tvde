<?php

namespace App\Services\Billing;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class IfthenpayProvider implements BillingProvider
{
    private const DEFAULT_MULTIBANCO_URL =
        'https://api.ifthenpay.com/multibanco/reference/init';

    public function code(): string
    {
        return 'ifthenpay';
    }

    public function supports(
        string $method
    ): bool {
        return in_array(
            $method,
            [
                BillingPayment::METHOD_MULTIBANCO,
            ],
            true
        );
    }

    public function createPayment(
        BillingCharge $charge,
        string $method
    ): ProviderPaymentResult {
        if (data_get($charge->metadata, 'credit_settlement') !== null) {
            throw ValidationException::withMessages([
                'payment' => 'Utilize a emissão própria de pagamento misto.',
            ]);
        }

        return $this->requestPayment($charge, $method);
    }

    /** Internal: BillingService owns the durable issuance claim. */
    public function createPartialPayment(BillingCharge $charge): ProviderPaymentResult
    {
        $credit = data_get($charge->metadata, 'credit_settlement.amount_cents');
        $external = data_get($charge->metadata, 'credit_settlement.external_cents');
        $total = data_get($charge->metadata, 'credit_settlement.total_cents');

        if (!config('billing.credits.enabled', false) ||
            !config('billing.credits.spending_enabled', false) ||
            !config('billing.credits.partial_enabled', false) ||
            config('billing.providers.ifthenpay.sandbox', true) !== false ||
            \Illuminate\Support\Facades\DB::transactionLevel() < 1 ||
            !$charge->exists ||
            $charge->source_type !== BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
            $charge->status !== BillingCharge::STATUS_PENDING ||
            $charge->currency !== 'EUR' || $charge->paid_at ||
            data_get($charge->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
            data_get($charge->metadata, 'credit_issuance.state') !== 'started' ||
            !is_int($credit) || !is_int($external) || !is_int($total) ||
            $credit <= 0 || $external <= 0 || $credit >= $total ||
            $external !== $total - $credit ||
            !preg_match('/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/', (string) $charge->total, $m) ||
            (int) $m[1] * 100 + (int) $m[2] !== $total) {
            throw ValidationException::withMessages([
                'payment' => 'Composição de emissão mista inválida.',
            ]);
        }

        $amount = sprintf('%d.%02d', intdiv($external, 100), $external % 100);

        return $this->requestPayment($charge, BillingPayment::METHOD_MULTIBANCO, $amount);
    }

    private function requestPayment(
        BillingCharge $charge,
        string $method,
        ?string $partialAmount = null
    ): ProviderPaymentResult {
        if (
            ! config(
                'billing.providers.ifthenpay.enabled',
                false
            )
        ) {
            throw ValidationException::withMessages([
                'provider' =>
                    'A integração Ifthenpay está desativada.',
            ]);
        }

        if (
            ! $this->supports(
                $method
            )
        ) {
            throw ValidationException::withMessages([
                'method' =>
                    'O método de pagamento não é suportado pela Ifthenpay.',
            ]);
        }

        $mbKey = trim(
            (string) config(
                'billing.providers.ifthenpay.mb_key',
                ''
            )
        );

        if ($mbKey === '') {
            throw ValidationException::withMessages([
                'provider' =>
                    'A MB KEY da Ifthenpay não está configurada.',
            ]);
        }

        $orderId =
            $this->orderId(
                $charge
            );

        $amount = $partialAmount ?? number_format(
            (float) $charge->total, 2, '.', ''
        );

        $expiryDays =
            $this->expiryDays();

        $url =
            (string) config(
                'billing.providers.ifthenpay.multibanco_url',
                self::DEFAULT_MULTIBANCO_URL
            );

        try {
            $response =
                Http::acceptJson()
                    ->asJson()
                    ->timeout(
                        max(
                            1,
                            (int) config(
                                'billing.providers.ifthenpay.timeout',
                                15
                            )
                        )
                    )
                    ->post(
                        $url,
                        [
                            'mbKey' =>
                                $mbKey,

                            'orderId' =>
                                $orderId,

                            'amount' =>
                                $amount,

                            'description' =>
                                Str::limit(
                                    (string) (
                                        $charge->description
                                        ?: $charge->number
                                    ),
                                    255,
                                    ''
                                ),

                            'expiryDays' =>
                                $expiryDays,
                        ]
                    );
        } catch (
            ConnectionException $exception
        ) {
            throw new RuntimeException(
                'Não foi possível comunicar com a Ifthenpay.',
                0,
                $exception
            );
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                sprintf(
                    'A Ifthenpay respondeu com HTTP %d.',
                    $response->status()
                )
            );
        }

        $data =
            $response->json();

        if (! is_array($data)) {
            throw new RuntimeException(
                'A Ifthenpay devolveu uma resposta inválida.'
            );
        }

        $status =
            (string) (
                $data['Status']
                ?? ''
            );

        if ($status !== '0') {
            $message =
                trim(
                    (string) (
                        $data['Message']
                        ?? ''
                    )
                );

            throw ValidationException::withMessages([
                'provider' =>
                    $message !== ''
                        ? 'Ifthenpay: ' . $message
                        : 'A Ifthenpay recusou a geração da referência Multibanco.',
            ]);
        }

        $entity =
            trim(
                (string) (
                    $data['Entity']
                    ?? ''
                )
            );

        $reference =
            preg_replace(
                '/\D+/',
                '',
                (string) (
                    $data['Reference']
                    ?? ''
                )
            );

        $requestId =
            trim(
                (string) (
                    $data['RequestId']
                    ?? ''
                )
            );

        $responseOrderId =
            trim(
                (string) (
                    $data['OrderId']
                    ?? ''
                )
            );

        if (
            $entity === '' ||
            $reference === '' ||
            $requestId === '' ||
            $responseOrderId === ''
        ) {
            throw new RuntimeException(
                'A Ifthenpay não devolveu todos os dados obrigatórios da referência Multibanco.'
            );
        }

        if (
            ! hash_equals(
                $orderId,
                $responseOrderId
            )
        ) {
            throw new RuntimeException(
                'O identificador devolvido pela Ifthenpay não corresponde à cobrança.'
            );
        }

        if ($partialAmount !== null) {
            $raw = $data['Amount'] ?? null;

            if ((!is_string($raw) && !is_int($raw) && !is_float($raw)) ||
                !preg_match('/\A(0|[1-9][0-9]{0,9})(?:[.,]([0-9]{1,2}))?\z/', (string) $raw, $m) ||
                $m[1].'.'.str_pad($m[2] ?? '', 2, '0') !== $partialAmount ||
                !preg_match('/\A[0-9]{5}\z/', $entity) ||
                !preg_match('/\A[0-9]{9}\z/', (string) ($data['Reference'] ?? '')) ||
                !preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', $requestId)) {
                throw new RuntimeException('Resposta da emissão mista incompatível.');
            }
        }

        $responseAmount =
            $partialAmount ?? number_format(
                (float) (
                    $data['Amount']
                    ?? 0
                ),
                2,
                '.',
                ''
            );

        if (
            ! hash_equals(
                $amount,
                $responseAmount
            )
        ) {
            throw new RuntimeException(
                'O valor devolvido pela Ifthenpay não corresponde à cobrança.'
            );
        }

        return new ProviderPaymentResult(
            status:
                BillingPayment::STATUS_PENDING,

            externalId:
                $requestId,

            providerReference:
                $orderId,

            entity:
                $entity,

            reference:
                $reference,

            expiresAt:
                $this->expiresAt(
                    $data,
                    $charge
                ),

            metadata: [
                'mock' => false,

                'sandbox' =>
                    (bool) config(
                        'billing.providers.ifthenpay.sandbox',
                        true
                    ),

                'order_id' =>
                    $orderId,

                'request_id' =>
                    $requestId,

                'provider_message' =>
                    $data['Message']
                    ?? null,
            ]
        );
    }

    private function orderId(
        BillingCharge $charge
    ): string {
        $number =
            trim(
                (string) $charge->number
            );

        if (
            $number !== '' &&
            mb_strlen(
                $number
            ) <= 25
        ) {
            return $number;
        }

        return
            'FP' .
            Str::upper(
                substr(
                    str_replace(
                        '-',
                        '',
                        $charge->id
                    ),
                    0,
                    23
                )
            );
    }

    private function expiryDays(): ?int
    {
        $value =
            config(
                'billing.providers.ifthenpay.multibanco_expiry_days',
                7
            );

        if (
            $value === null ||
            $value === ''
        ) {
            return null;
        }

        $days =
            (int) $value;

        $allowed = [
            ...range(
                0,
                32
            ),
            45,
            60,
            90,
            120,
        ];

        if (
            ! in_array(
                $days,
                $allowed,
                true
            )
        ) {
            throw ValidationException::withMessages([
                'provider' =>
                    'O prazo Multibanco da Ifthenpay é inválido.',
            ]);
        }

        return $days;
    }

    private function expiresAt(
        array $data,
        BillingCharge $charge
    ): ?CarbonInterface {
        $expiry =
            trim(
                (string) (
                    $data['ExpiryDate']
                    ?? ''
                )
            );

        if ($expiry === '') {
            return $charge->due_at;
        }

        try {
            return Carbon::createFromFormat(
                'd-m-Y',
                $expiry,
                config(
                    'app.timezone',
                    'Europe/Lisbon'
                )
            )->endOfDay();
        } catch (Throwable) {
            return $charge->due_at;
        }
    }
}