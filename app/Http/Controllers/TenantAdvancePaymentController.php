<?php

namespace App\Http\Controllers;

use App\Services\SaasAdvancePaymentService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class TenantAdvancePaymentController extends Controller
{
    public function __invoke(
        Request $request,
        TenantContext $context,
        SaasAdvancePaymentService $service
    ): JsonResponse {
        $tenantId = $context->id();
        $user = $request->user();

        abort_unless(
            $tenantId && $user && (
                $user->isSuperAdmin() ||
                $user->hasRole('admin_empresa', $tenantId)
            ),
            403
        );

        abort_unless(
            config('billing.advance_payments.enabled', false) === true,
            503,
            'Emissão antecipada temporariamente indisponível.'
        );

        if (
            array_diff(
                array_keys($request->all()),
                ['periods', 'quote_key']
            )
        ) {
            throw ValidationException::withMessages([
                'request' => 'Campos não permitidos.',
            ]);
        }

        $input = $request->validate([
            'periods' => [
                'required',
                'integer',
                'in:1,3,6,12',
            ],

            'quote_key' => [
                'required',
                'string',
                'regex:/\A[a-f0-9]{64}\z/',
            ],
        ]);

        $payment = $service->issue(
            $tenantId,
            (int) $input['periods'],
            $input['quote_key']
        )->loadMissing('charge');

        $charge = $payment->charge;

        abort_unless(
            $charge && $charge->tenant_id === $tenantId,
            403
        );

        return response()->json([
            'data' => [
                'tenant_id' => $tenantId,
                'charge_number' => $charge->number,
                'id' => $payment->id,
                'status' => $payment->status,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'entity' => $payment->entity,
                'reference' => $payment->reference,
                'expires_at' => $payment->expires_at?->toIso8601String(),

                'mock' => (bool) data_get(
                    $payment->metadata,
                    'mock',
                    false
                ),
            ],
        ], 201)->header(
            'Cache-Control',
            'private, no-store'
        );
    }
}