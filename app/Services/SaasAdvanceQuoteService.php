<?php

namespace App\Services;

use App\Models\BillingCharge;
use App\Models\SaasSubscription;
use Illuminate\Validation\ValidationException;

final class SaasAdvanceQuoteService
{
    public function quote(string $tenantId, int $periods): array
    {
        $subscription = SaasSubscription::query()->useWritePdo()
            ->with('plan')
            ->where('tenant_id', $tenantId)
            ->firstOrFail();

        $now = now();

        $anchor = match ($subscription->status) {
            SaasSubscription::STATUS_TRIALING =>
                $subscription->trial_ends_at,

            SaasSubscription::STATUS_ACTIVE =>
                $subscription->current_period_starts_at?->lte($now)
                    ? $subscription->current_period_ends_at
                    : null,

            default => null,
        };

        if (
            !$anchor ||
            !$anchor->gt($now) ||
            $subscription->cancels_at !== null ||
            $subscription->canceled_at !== null
        ) {
            $this->reject(
                'subscription',
                'A subscricao nao permite pagamentos antecipados.'
            );
        }

        $cycle = $subscription->billing_cycle;

        $allowed = match ($cycle) {
            SaasSubscription::BILLING_MONTHLY =>
                [1, 3, 6, 12],

            SaasSubscription::BILLING_YEARLY =>
                [1],

            default => [],
        };

        if (!in_array($periods, $allowed, true)) {
            $this->reject(
                'periods',
                'Quantidade de periodos incompativel com a subscricao.'
            );
        }

        $price = (string) $subscription->price_amount;

        if (
            $subscription->currency !== 'EUR' ||
            !preg_match(
                '/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/',
                $price,
                $parts
            )
        ) {
            $this->reject(
                'price_amount',
                'Preco contratado ou moeda por configurar.'
            );
        }

        $cents = (int) $parts[1] * 100 + (int) $parts[2];

        $total = $cents * $periods;

        if ($cents <= 0 || $total > 999999999999) {
            $this->reject(
                'price_amount',
                'Montante contratado invalido.'
            );
        }

        if (
            BillingCharge::query()->useWritePdo()
                ->where('tenant_id', $tenantId)
                ->where(
                    'source_type',
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                )
                ->where('status', BillingCharge::STATUS_PENDING)
                ->exists()
        ) {
            $this->reject(
                'payment',
                'Existem cobrancas pendentes. Consulte o historico antes de antecipar.'
            );
        }

        $end = $cycle === SaasSubscription::BILLING_YEARLY
            ? $anchor->copy()->addYearNoOverflow()
            : $anchor->copy()->addMonthsNoOverflow($periods);

        $result = [
            'tenant_id' => $tenantId,
            'plan_name' => $subscription->plan?->nome,
            'billing_cycle' => $cycle,
            'periods' => $periods,
            'unit_price' => $price,

            'total' => sprintf(
                '%d.%02d',
                intdiv($total, 100),
                $total % 100
            ),

            'currency' => 'EUR',
            'period_start' => $anchor->toIso8601String(),
            'period_end' => $end->toIso8601String(),
        ];

        $closures = BillingCharge::query()->useWritePdo()
            ->where('tenant_id', $tenantId)
            ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
            ->where('source_id', $subscription->id)
            ->whereIn('status', [
                BillingCharge::STATUS_EXPIRED,
                BillingCharge::STATUS_CANCELED,
            ])
            ->whereIn('metadata->advance_closure->kind', [
                'never_started',
                'provider_confirmed',
            ])
            ->count();

        if ($closures > 0) {
            $result['closure_generation'] = $closures;
        }

        $result['quote_key'] = hash(
            'sha256',
            json_encode([
                $subscription->id,
                $subscription->saas_plan_id,
                $subscription->status,
                $result,
            ], JSON_THROW_ON_ERROR)
        );

        return $result;
    }

    private function reject(
        string $field,
        string $message
    ): never {
        throw ValidationException::withMessages([
            $field => $message,
        ]);
    }
}