<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaasCreditWalletController extends Controller
{
    public function tenant(
        Request $request,
        TenantContext $context
    ): JsonResponse {
        $id = $context->id();
        $user = $request->user();

        abort_unless($id && $user && (
            $user->isSuperAdmin() ||
            $user->hasRole('admin_empresa', $id)
        ), 403);

        $input = $request->validate([
            'expected_tenant' => ['required', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        $this->rejectUnknown(
            $request,
            ['expected_tenant', 'page']
        );

        abort_unless(
            $input['expected_tenant'] === $id,
            409
        );

        return $this->statement(
            $id,
            (int) ($input['page'] ?? 1)
        );
    }

    public function backoffice(
        Request $request,
        string $tenantId
    ): JsonResponse {
        abort_unless(
            $request->user()?->isSuperAdmin(),
            403
        );

        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        $this->rejectUnknown($request, ['page']);

        abort_unless(
            Tenant::query()
                ->useWritePdo()
                ->whereKey($tenantId)
                ->exists(),
            404
        );

        return $this->statement(
            $tenantId,
            (int) ($input['page'] ?? 1)
        );
    }

    private function statement(
        string $id,
        int $page
    ): JsonResponse {
        $enabled =
            config('billing.credits.enabled', false) === true;

        $data = [
            'tenant_id' => $id,
            'enabled' => $enabled,
            'currency' => 'EUR',
            'total_granted_cents' => null,
            'items' => [],
            'page' => 1,
            'last_page' => 1,
            'total' => 0,
        ];

        // The operational table may not exist while disabled.

        if ($enabled) {

            $data = DB::transaction(
                function () use ($id, $page, $data): array {

                    $query = DB::table('saas_credit_grants as g')
                        ->useWritePdo()
                        ->join(
                            'billing_charges as c',
                            function ($join): void {
                                $join
                                    ->on('c.id', '=', 'g.billing_charge_id')
                                    ->on('c.tenant_id', '=', 'g.tenant_id');
                            }
                        )
                        ->where('g.tenant_id', $id)
                        ->where('g.currency', 'EUR');

                    $data['total_granted_cents'] =
                        (string) (clone $query)->sum(
                            'g.amount_cents'
                        );

                    $result = (clone $query)
                        ->orderByDesc('g.created_at')
                        ->orderByDesc('g.id')
                        ->paginate(10, [
                            'g.id',
                            'g.amount_cents',
                            'g.created_at',
                            'c.number as charge_number',
                        ], 'page', $page);

                    $data['items'] =
                        $result->getCollection()
                            ->map(fn ($row) => [
                                'id' => $row->id,
                                'kind' => 'grant',
                                'amount_cents' =>
                                    (string) $row->amount_cents,
                                'charge_number' =>
                                    $row->charge_number,
                                'created_at' =>
                                    Carbon::parse(
                                        $row->created_at
                                    )->toIso8601String(),
                            ])
                            ->values()
                            ->all();

                    $data['page'] =
                        $result->currentPage();

                    $data['last_page'] =
                        $result->lastPage();

                    $data['total'] =
                        $result->total();

                    return $data;

                },
                1
            );
        }

        return response()->json([
            'data' => $data,
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    private function rejectUnknown(
        Request $request,
        array $allowed
    ): void {
        if (array_diff(
            array_keys($request->all()),
            $allowed
        )) {
            throw ValidationException::withMessages([
                'request' =>
                    'Parâmetros não permitidos.',
            ]);
        }
    }
}