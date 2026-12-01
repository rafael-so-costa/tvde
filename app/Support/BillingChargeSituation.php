<?php

namespace App\Support;

use App\Models\BillingCharge;
use App\Models\BillingPayment;

final class BillingChargeSituation
{
    public static function describe(
        BillingCharge $charge
    ): array {
        $payments = $charge->payments;

        $paid = $payments->where(
            'status',
            BillingPayment::STATUS_PAID
        );

        $pending = $payments->where(
            'status',
            BillingPayment::STATUS_PENDING
        );

        $late = $payments->contains(
            fn ($p) => in_array(
                data_get(
                    $p->metadata,
                    'late_payment_review.state'
                ),
                [
                    'reported',
                    'verified_for_manual_review',
                    'under_review',
                    'refund_requested',
                ],
                true
            )
        );

        $resolved = $payments->contains(
            fn ($p) =>
                data_get(
                    $p->metadata,
                    'late_payment_review.state'
                ) === 'resolution_recorded'
        );

        $advance =
            $charge->source_type ===
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION &&
            data_get(
                $charge->metadata,
                'advance_payment'
            ) === true;

        $simulation = fn ($p) =>
            (bool) data_get(
                $p->metadata,
                'mock',
                false
            ) ||
            (bool) data_get(
                $p->metadata,
                'sandbox',
                false
            );

        $p = $pending->first();

        $code = match (true) {
            $late =>
                'late_review',

            $paid->count() > 1 ||
            $pending->count() > 1 =>
                'review',

            $charge->status === 'paid' &&
            $paid->count() !== 1 =>
                'review',

            $charge->status === 'paid' &&
            $pending->isNotEmpty() =>
                'review',

            $charge->status === 'paid' &&
            $simulation($paid->first()) =>
                'simulation',

            $charge->status === 'paid' =>
                'settled',

            $charge->status === 'expired' &&
            $resolved &&
            $paid->isEmpty() &&
            $pending->isEmpty() =>
                'resolution_recorded',

            $charge->status === 'expired' =>
                'expired',

            $charge->status !== 'pending' =>
                'closed',

            $paid->isNotEmpty() =>
                'review',

            !$p &&
            $payments->isEmpty() &&
            $advance =>
                'issuance_review',

            !$p &&
            $payments->contains(
                'status',
                'expired'
            ) =>
                'expired',

            !$p =>
                'no_reference',

            $simulation($p) =>
                'simulation',

            $p->expires_at?->lte(now()) === true =>
                'expired',

            $p->method !== BillingPayment::METHOD_MULTIBANCO =>
                'pending',

            !filled($p->entity) ||
            !filled($p->reference) =>
                'review',

            !$p->expires_at =>
                'unknown_expiry',

            default =>
                'reference_valid',
        };

        return [
            'payment_situation' => $code,

            'payment_situation_label' => match ($code) {
                'late_review' =>
                    'Pagamento tardio em revisão',

                'resolution_recorded' =>
                    'Resolução externa documentada',

                'review' =>
                    'Requer verificação',

                'simulation' =>
                    'Teste / simulação',

                'settled' =>
                    'Liquidação registada',

                'expired' =>
                    'Referência ou cobrança expirada',

                'closed' =>
                    'Cobrança encerrada',

                'issuance_review' =>
                    'Emissão por verificar',

                'no_reference' =>
                    'Sem referência pendente',

                'pending' =>
                    'Pagamento pendente',

                'unknown_expiry' =>
                    'Validade não registada',

                'reference_valid' =>
                    'Referência dentro da validade registada',
            },
        ];
    }
}
