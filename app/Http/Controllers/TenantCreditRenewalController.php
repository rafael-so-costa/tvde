<?php

namespace App\Http\Controllers;

use App\Services\Billing\SaasCreditRenewalQuoteService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class TenantCreditRenewalController extends Controller
{
    public function quote(
        Request $request,
        TenantContext $context,
        SaasCreditRenewalQuoteService $service
    ): JsonResponse {
        $tenant = $this->authorizeTenant(
            $request,
            $context
        );

        $this->validateScope(
            $request,
            $tenant,
            []
        );

        return response()->json([
            'data' => $service->quote(
                $tenant,
                (string) $request->user()->id
            ),
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    public function confirm(
        Request $request,
        TenantContext $context,
        SaasCreditRenewalQuoteService $service
    ): JsonResponse {
        $tenant = $this->authorizeTenant(
            $request,
            $context
        );

        $input = $this->validateScope(
            $request,
            $tenant,
            [
                'request_id' => [
                    'required',
                    'uuid',
                ],

                'expires_at' => [
                    'required',
                    'integer',
                    'min:1',
                    'max:4102444800',
                ],

                'quote_key' => [
                    'required',
                    'string',
                    'regex:/\A[a-f0-9]{64}\z/',
                ],

                'confirmed' => [
                    'required',
                    'boolean',
                ],
            ]
        );

        if ($input['confirmed'] !== true) {
            throw ValidationException::withMessages([
                'confirmed' =>
                    'Confirmação explícita obrigatória.',
            ]);
        }

        $p = $service->confirm(
            $tenant,
            (string) $request->user()->id,
            strtolower($input['request_id']),
            (int) $input['expires_at'],
            $input['quote_key']
        );

        $c = $p->charge;

        abort_unless(
            $c && $c->tenant_id === $tenant,
            403
        );

        return response()->json([
            'data' => [
                'tenant_id' => $tenant,

                'payment_id' => $p->id,

                'charge_number' => $c->number,

                'status' => $p->status,

                'settlement_kind' =>
                    'full_credit',

                'amount' => $p->amount,

                'currency' => $p->currency,

                'period_start' =>
                    $c->period_start?->toIso8601String(),

                'period_end' =>
                    $c->period_end?->toIso8601String(),
            ],
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    public function partialStatus(
        Request $request,
        TenantContext $context,
        SaasCreditRenewalQuoteService $service
    ): JsonResponse {
        $tenant = $context->id();

        $user = $request->user();

        abort_unless(
            $tenant && $user && (
                $user->isSuperAdmin() ||
                $user->hasRole('admin_empresa', $tenant)
            ),
            403
        );

        $this->validateScope($request, $tenant, []);

        return response()->json([
            'data' => $service->partialStatus($tenant),
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    public function partialQuote(
        Request $request,
        TenantContext $context,
        SaasCreditRenewalQuoteService $service
    ): JsonResponse {
        $tenant = $this->authorizeTenant(
            $request,
            $context
        );

        $this->validateScope($request, $tenant, []);

        return response()->json([
            'data' => $service->quote(
                $tenant,
                (string) $request->user()->id,
                true
            ),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function partialConfirm(
        Request $request,
        TenantContext $context,
        SaasCreditRenewalQuoteService $service
    ): JsonResponse {
        return $this->partialAction(
            $request,
            $context,
            $service,
            false
        );
    }

    public function partialCancel(
        Request $request,
        TenantContext $context,
        SaasCreditRenewalQuoteService $service
    ): JsonResponse {
        return $this->partialAction(
            $request,
            $context,
            $service,
            true
        );
    }

    private function partialAction(
        Request $request,
        TenantContext $context,
        SaasCreditRenewalQuoteService $service,
        bool $cancel
    ): JsonResponse {
        $tenant = $this->authorizeTenant(
            $request,
            $context,
            !$cancel
        );

        $input = $this->validateScope(
            $request,
            $tenant,
            [
                'request_id' => [
                    'required', 'uuid'
                ],

                'expires_at' => [
                    'required', 'integer', 'min:1', 'max:4102444800'
                ],

                'quote_key' => [
                    'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'
                ],

                'confirmed' => [
                    'required', 'boolean'
                ],
            ]
        );

        if ($input['confirmed'] !== true) {
            throw ValidationException::withMessages([
                'confirmed' => 'Confirmação explícita obrigatória.',
            ]);
        }

        $args = [
            $tenant,
            (string) $request->user()->id,
            strtolower($input['request_id']),
            (int) $input['expires_at'],
            $input['quote_key'],
        ];

        $data = $cancel
            ? $service->cancelPartial(...$args)
            : $service->confirmPartial(...$args);

        return response()->json(
            ['data' => $data],
            $data['status'] === 'issuance_uncertain' ? 202 : 200
        )->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    private function authorizeTenant(
        Request $request,
        TenantContext $context,
        bool $requireSpending = true
    ): string {
        $id = $context->id();

        $user = $request->user();

        abort_unless(
            $id && $user && (
                $user->isSuperAdmin() ||
                $user->hasRole(
                    'admin_empresa',
                    $id
                )
            ),
            403
        );

        abort_unless(
            config(
                'billing.credits.enabled',
                false
            ) === true &&
            (
                !$requireSpending ||
                config('billing.credits.spending_enabled', false) === true
            ),
            503
        );

        return $id;
    }

    private function validateScope(
        Request $request,
        string $tenant,
        array $rules
    ): array {
        $rules = [
            'expected_tenant' => [
                'required',
                'uuid',
            ],
        ] + $rules;

        if (array_diff(
            array_keys($request->all()),
            array_keys($rules)
        )) {
            throw ValidationException::withMessages([
                'request' =>
                    'Parâmetros não permitidos.',
            ]);
        }

        $input = $request->validate($rules);

        abort_unless(
            $input['expected_tenant'] === $tenant,
            409
        );

        return $input;
    }
}