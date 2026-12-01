<?php

namespace App\Http\Controllers;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use App\Services\SaasRenewalService;
use App\Services\TenantContext;
use App\Support\BillingChargeSituation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantSubscriptionController extends Controller
{
    public function __construct(
        private TenantContext $tenantContext,
        private SaasRenewalService $renewal
    ) {}

    public function show(Request $request): JsonResponse
    {
        $tenantId = $this->tenantContext->id();
        $user = $request->user();

        abort_unless($tenantId && $user && (
            $user->isSuperAdmin() || $user->hasRole('admin_empresa', $tenantId)
        ), 403);

        $filters = $request->validate([
            'status' => ['nullable', 'in:pending,paid,canceled,expired,refunded'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'tenant_id' => ['prohibited'],
            'subscription_id' => ['prohibited'],
        ]);

        $subscriptions = SaasSubscription::query()->where('tenant_id', $tenantId);
        $subscription = (clone $subscriptions)->with('plan')->first();

        $charges = BillingCharge::query()->useWritePdo()
            ->where('tenant_id', $tenantId)
            ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
            ->whereIn('source_id', (clone $subscriptions)->select('id'));

        // Count each settled charge once, not every payment attempt.
        // Simulated payments are not receipts of money.
        $settled = (clone $charges)
            ->where('status', BillingCharge::STATUS_PAID)
            ->whereHas('payments', function ($query): void {
                $query->where('status', BillingPayment::STATUS_PAID)
                    ->where(function ($query): void {
                        $query->whereNull('metadata->mock')
                            ->orWhere('metadata->mock', false);
                    })->where(function ($query): void {
                        $query->whereNull('metadata->sandbox')
                            ->orWhere('metadata->sandbox', false);
                    });
            })
            ->selectRaw('currency, SUM(total) AS settled, SUM(discount) AS discount')
            ->groupBy('currency')
            ->get()
            ->keyBy('currency');

        $pending = (clone $charges)
            ->where('status', BillingCharge::STATUS_PENDING)
            ->selectRaw('currency, SUM(total) AS pending')
            ->groupBy('currency')
            ->get()
            ->keyBy('currency');

        // Keep the nominal totals for compatibility, but derive verified components
        // from the same documentary policy used by CSV and PDF.
        $verified = [];
        (clone $charges)->where('status', BillingCharge::STATUS_PAID)
            ->with('payments')->chunkById(200, function ($batch) use (&$verified): void {
                foreach ($batch as $charge) {
                    $currency = $charge->currency;
                    $verified[$currency] ??= ['credit_cents' => 0, 'external_cents' => 0, 'unverified' => 0];

                    $parts = TenantSubscriptionDocumentsController::settlement($charge);

                    if (!$parts) {
                        if (!$charge->payments->contains(fn ($p) =>
                            $p->status === BillingPayment::STATUS_PAID &&
                            ((bool) data_get($p->metadata, 'mock', false) ||
                             (bool) data_get($p->metadata, 'sandbox', false)))) {
                            $verified[$currency]['unverified']++;
                        }

                        continue;
                    }

                    foreach (['credit_cents', 'external_cents'] as $key) {
                        if ($verified[$currency][$key] > PHP_INT_MAX - $parts[$key]) {
                            throw new \LogicException('Limite monetário do histórico excedido.');
                        }

                        $verified[$currency][$key] += $parts[$key];
                    }
                }
            });

        $currencies = $settled->keys()
            ->merge(array_keys($verified))
            ->merge($pending->keys())
            ->push($subscription?->currency ?: 'EUR')
            ->unique()
            ->sort()
            ->values();

        $totals = $currencies->map(fn ($currency) => [
            'currency' => $currency,
            'settled' => $this->money($settled->get($currency)?->settled ?? 0),
            'discount' => $this->money($settled->get($currency)?->discount ?? 0),
            'pending' => $this->money($pending->get($currency)?->pending ?? 0),
            'credit_used' => TenantSubscriptionDocumentsController::decimalCents($verified[$currency]['credit_cents'] ?? 0),
            'external_paid' => TenantSubscriptionDocumentsController::decimalCents($verified[$currency]['external_cents'] ?? 0),
            'unverified_count' => $verified[$currency]['unverified'] ?? 0,
        ]);

        $history = (clone $charges)
            ->when(
                !empty($filters['status']),
                fn ($query) => $query->where('status', $filters['status'])
            )
            ->with([
                'payments' => fn ($query) => $query
                    ->orderByDesc('created_at')
                    ->orderByDesc('id'),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10);

        $history->through(function (BillingCharge $charge): array {
            $parts = TenantSubscriptionDocumentsController::settlement($charge);
            return [
            ...BillingChargeSituation::describe($charge),
            'id' => $charge->id,
            'number' => $charge->number,
            'advance_payment' =>
                data_get($charge->metadata, 'advance_payment') === true,
            'receipt_available' => $parts !== null,
            'settlement' => $parts,
            'description' => $charge->description,
            'status' => $charge->status,
            'subtotal' => $charge->subtotal,
            'discount' => $charge->discount,
            'total' => $charge->total,
            'currency' => $charge->currency,
            'period_start' => $charge->period_start?->toIso8601String(),
            'period_end' => $charge->period_end?->toIso8601String(),
            'due_at' => $charge->due_at?->toIso8601String(),
            'paid_at' => $charge->paid_at?->toIso8601String(),
            'created_at' => $charge->created_at?->toIso8601String(),
            'free_coupon' => data_get($charge->metadata, 'settlement_kind') === 'free_coupon',
            'payments' => $charge->payments->map(fn (BillingPayment $payment) => [
                'id' => $payment->id,
                'method' => $payment->method,
                'status' => $payment->status === BillingPayment::STATUS_PENDING &&
                    $payment->expires_at?->lte(now()) ? 'expired' : $payment->status,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'entity' => $payment->entity,
                'reference' => $payment->reference,
                'expires_at' => $payment->expires_at?->toIso8601String(),
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'mock' => (bool) data_get($payment->metadata, 'mock', false),
                'sandbox' => (bool) data_get($payment->metadata, 'sandbox', false),
            ])->values(),
            ];
        });

        return response()->json([
            'data' => [
                'tenant_id' => $tenantId,
                'subscription' => $subscription ? [
                    'status' => $subscription->status,
                    'mode' => $this->renewal->mode($subscription),
                    'plan_name' => $subscription->plan?->nome,
                    'billing_cycle' => $subscription->billing_cycle,
                    'price_amount' => $subscription->price_amount,
                    'currency' => $subscription->currency,
                    'current_period_starts_at' => $subscription->current_period_starts_at?->toIso8601String(),
                    'current_period_ends_at' => $subscription->current_period_ends_at?->toIso8601String(),
                    'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                    'cancels_at' => $subscription->cancels_at?->toIso8601String(),
                ] : null,
                'totals' => $totals,
                'history' => [
                    'items' => $history->items(),
                    'page' => $history->currentPage(),
                    'last_page' => $history->lastPage(),
                    'total' => $history->total(),
                ],
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
