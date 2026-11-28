<?php

namespace App\Http\Controllers;

use App\Models\BillingPayment;
use App\Services\SaasRenewalService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SaasRenewalController extends Controller
{
    public function __construct(
        private SaasRenewalService $renewal,
        private TenantContext $tenantContext
    ) {}

    public function show(Request $request): JsonResponse
    {
        $tenantId = $this->tenantContext->requireId();

        return response()->json([
            'data' => $this->renewal->status(
                $tenantId,
                $this->canManage($request, $tenantId)
            ) + [
                'coupons_enabled' => (bool) config('billing.coupons.enabled', false),
            ],
        ]);
    }

    public function issue(Request $request): JsonResponse
    {
        $tenantId = $this->tenantContext->requireId();

        abort_unless(
            $this->canManage($request, $tenantId),
            403,
            'Apenas o administrador pode emitir pagamentos.'
        );

        $request->validate([
            'tenant_id' => ['prohibited'],
            'subscription_id' => ['prohibited'],
            'amount' => ['prohibited'],
            'price_amount' => ['prohibited'],
            'status' => ['prohibited'],
            'currency' => ['prohibited'],
            'discount' => ['prohibited'],
            'coupon_code' => ['prohibited'],
        ]);

        $payment = $this->renewal
            ->issue($tenantId)
            ->loadMissing('charge');

        return response()->json([
            'message' =>
                'Referência Multibanco preparada. O acesso será restabelecido após a confirmação do pagamento.',
            'data' => $this->serialize($payment),
        ], 201);
    }

    public function couponQuote(Request $request): JsonResponse
    {
        [$tenantId, $code] = $this->authorizedRenewalCoupon($request);

        return response()->json([
            'data' => $this->renewal->quoteFreeRenewal(
                $tenantId,
                $code
            ),
        ]);
    }

    public function couponActivate(Request $request): JsonResponse
    {
        [$tenantId, $code] = $this->authorizedRenewalCoupon($request);

        $payment = $this->renewal
            ->issueFreeRenewal($tenantId, $code)
            ->loadMissing('charge');

        return response()->json([
            'message' =>
                'Subscricao renovada gratuitamente. Nenhum pagamento necessario.',
            'data' => $this->serialize($payment) + [
                'provider' => $payment->provider,
                'method' => $payment->method,
                'settlement_kind' => 'free_coupon',
            ],
        ], 201);
    }

    private function authorizedRenewalCoupon(Request $request): array
    {
        $tenantId = $this->tenantContext->requireId();

        abort_unless(
            $this->canManage($request, $tenantId),
            403
        );

        $validated = $request->validate([
            'coupon_code' => [
                'required',
                'string',
                'max:64',
                'regex:/\A[A-Za-z0-9_-]{2,64}\z/',
            ],

            'tenant_id' => ['prohibited'],
            'subscription_id' => ['prohibited'],
            'charge_id' => ['prohibited'],
            'coupon_id' => ['prohibited'],
            'amount' => ['prohibited'],
            'price_amount' => ['prohibited'],
            'subtotal' => ['prohibited'],
            'discount' => ['prohibited'],
            'total' => ['prohibited'],
            'status' => ['prohibited'],
            'currency' => ['prohibited'],
            'plan_code' => ['prohibited'],
            'plan_id' => ['prohibited'],
            'billing_cycle' => ['prohibited'],
            'period_start' => ['prohibited'],
            'period_end' => ['prohibited'],
        ]);

        return [
            $tenantId,
            strtoupper(trim($validated['coupon_code'])),
        ];
    }

    private function canManage(
        Request $request,
        string $tenantId
    ): bool {
        $user = $request->user();

        return $user && (
            $user->isSuperAdmin() ||
            $user->hasRole('admin_empresa', $tenantId)
        );
    }

    private function serialize(
        BillingPayment $payment
    ): array {
        return [
            'id' => $payment->id,
            'status' => $payment->status,
            'entity' => $payment->entity,
            'reference' => $payment->reference,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'expires_at' => $payment->expires_at,
            'mock' => (bool) data_get(
                $payment->metadata,
                'mock',
                false
            ),
            'charge_id' => $payment->charge?->id,
            'charge_number' => $payment->charge?->number,
        ];
    }
}