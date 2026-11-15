<?php

namespace App\Http\Controllers;

use App\Models\BillingCharge;
use App\Models\SaasSubscription;
use App\Services\SaasInitialCheckoutService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SaasInitialCheckoutController extends Controller
{
    public function __construct(
        private SaasInitialCheckoutService $checkout,
        private TenantContext $tenantContext
    ) {}

    public function show(Request $request): JsonResponse
    {
        $tenantId = $this->authorizedTenant($request);

        $subscription = SaasSubscription::query()
            ->where('tenant_id', $tenantId)
            ->firstOrFail();

        $charge = BillingCharge::query()
            ->where(
                'source_type',
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION
            )
            ->where('source_id', $subscription->id)
            ->orderBy('created_at')
            ->first();

        return response()->json([
            'data' => [
                'plans' => $this->checkout->catalog(),
                'subscription' => [
                    'id' => $subscription->id,
                    'status' => $subscription->status,
                    'saas_plan_id' => $subscription->saas_plan_id,
                    'billing_cycle' => $subscription->billing_cycle,
                ],
                'charge' => $charge
                    ? $this->serializeCharge($charge)
                    : null,
            ],
        ]);
    }

    public function prepare(Request $request): JsonResponse
    {
        $tenantId = $this->authorizedTenant($request);

        $validated = $request->validate([
            'plan_code' => [
                'required',
                'string',
                'max:50',
                'regex:/\A[a-z0-9][a-z0-9_-]*\z/',
            ],
            'billing_cycle' => [
                'required',
                Rule::in([
                    SaasSubscription::BILLING_MONTHLY,
                    SaasSubscription::BILLING_YEARLY,
                ]),
            ],
            'tenant_id' => ['prohibited'],
            'saas_plan_id' => ['prohibited'],
            'subscription_id' => ['prohibited'],
            'status' => ['prohibited'],
            'price_amount' => ['prohibited'],
            'currency' => ['prohibited'],
            'discount' => ['prohibited'],
            'total' => ['prohibited'],
            'period_start' => ['prohibited'],
            'period_end' => ['prohibited'],
        ]);

        $charge = $this->checkout->prepare(
            $tenantId,
            $validated['plan_code'],
            $validated['billing_cycle']
        );

        return response()->json([
            'message' =>
                'Cobrança preparada. A subscrição continua pendente de pagamento.',
            'data' => $this->serializeCharge($charge),
        ], 201);
    }

    private function authorizedTenant(Request $request): string
    {
        $tenantId = $this->tenantContext->requireId();
        $user = $request->user();

        abort_unless(
            $user && (
                $user->isSuperAdmin() ||
                $user->hasRole('admin_empresa', $tenantId)
            ),
            403,
            'Sem autorização para gerir a subscrição.'
        );

        return $tenantId;
    }

    private function serializeCharge(
        BillingCharge $charge
    ): array {
        return [
            'id' => $charge->id,
            'number' => $charge->number,
            'status' => $charge->status,
            'subtotal' => $charge->subtotal,
            'discount' => $charge->discount,
            'total' => $charge->total,
            'currency' => $charge->currency,
            'period_start' => $charge->period_start,
            'period_end' => $charge->period_end,
            'due_at' => $charge->due_at,
        ];
    }
}