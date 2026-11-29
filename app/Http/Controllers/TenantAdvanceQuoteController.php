<?php

namespace App\Http\Controllers;

use App\Services\SaasAdvanceQuoteService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class TenantAdvanceQuoteController extends Controller
{
    public function __invoke(
        Request $request,
        TenantContext $context,
        SaasAdvanceQuoteService $service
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

        if (array_diff(array_keys($request->all()), ['periods'])) {
            throw ValidationException::withMessages([
                'request' => 'Campos nao permitidos.',
            ]);
        }

        $input = $request->validate([
            'periods' => [
                'required',
                'integer',
                'in:1,3,6,12',
            ],
        ]);

        return response()->json([
            'data' => $service->quote(
                $tenantId,
                (int) $input['periods']
            ) + [
                'issuance_enabled' =>
                    config('billing.advance_payments.enabled', false) === true,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}