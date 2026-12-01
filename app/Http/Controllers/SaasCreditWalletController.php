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
            'view' => ['sometimes', 'string', 'in:grants,movements'],
        ]);

        $this->rejectUnknown(
            $request,
            ['expected_tenant', 'page', 'view']
        );

        abort_unless(
            $input['expected_tenant'] === $id,
            409
        );

        return $this->statement(
            $id,
            (int) ($input['page'] ?? 1),
            $input['view'] ?? 'grants'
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
            'view' => ['sometimes', 'string', 'in:grants,movements'],
        ]);

        $this->rejectUnknown($request, ['page', 'view']);

        abort_unless(
            Tenant::query()
                ->useWritePdo()
                ->whereKey($tenantId)
                ->exists(),
            404
        );

        return $this->statement(
            $tenantId,
            (int) ($input['page'] ?? 1),
            $input['view'] ?? 'grants'
        );
    }

    private function statement(
        string $id,
        int $page,
        string $view
    ): JsonResponse {
        $enabled =
            config('billing.credits.enabled', false) === true;

        $data = [
            'tenant_id' => $id,
            'enabled' => $enabled,
            'currency' => 'EUR',
            'view' => $view,
            'total_granted_cents' => null,
            'reserved_cents' => null,
            'consumed_cents' => null,
            'available_cents' => null,

            'spending_enabled' =>
                $enabled &&
                config('billing.credits.spending_enabled', false) === true,

            'partial_enabled' =>
                $enabled &&
                config('billing.credits.spending_enabled', false) === true &&
                config('billing.credits.partial_enabled', false) === true,
            'items' => [],
            'page' => 1,
            'last_page' => 1,
            'total' => 0,
        ];

        // The operational table may not exist while disabled.

        if ($enabled) {

            $data = DB::transaction(
                function () use ($id, $page, $data, $view): array {

                    // Acquire the tenant wallet lock first.
                    // Keep grant totals and pagination in
                    // the same transaction.

                    $balance = app(
                        \App\Services\Billing\SaasCreditAllocationService::class
                    )->balance($id);

                    $data['reserved_cents'] =
                        (string) $balance['reserved_cents'];

                    $data['consumed_cents'] =
                        (string) $balance['consumed_cents'];

                    $data['available_cents'] =
                        (string) $balance['available_cents'];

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

                    if (
                        $data['total_granted_cents'] !==
                            (string) $balance['granted_cents']
                    ) {
                        throw new \LogicException(
                            'Totais da carteira incompatíveis.'
                        );
                    }

                    if ($view === 'movements') {
                        return array_replace(
                            $data,
                            $this->movements($id, $page, $query)
                        );
                    }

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

    private function movements(string $id, int $page, $grants): array
    {
        // The wallet mutex and ledger validation are already held by statement().
        $allocations = DB::table('saas_credit_allocations as a')
            ->useWritePdo()
            ->join('saas_credit_grants as g', function ($join): void {
                $join->on('g.id', '=', 'a.credit_grant_id')
                    ->on('g.tenant_id', '=', 'a.tenant_id');
            })
            ->join('billing_charges as c', function ($join): void {
                $join->on('c.id', '=', 'a.billing_charge_id')
                    ->on('c.tenant_id', '=', 'a.tenant_id');
            })
            ->join('billing_charges as origin', function ($join): void {
                $join->on('origin.id', '=', 'g.billing_charge_id')
                    ->on('origin.tenant_id', '=', 'g.tenant_id');
            })
            ->where('a.tenant_id', $id)
            ->where('g.currency', 'EUR')
            ->where('c.currency', 'EUR')
            ->where('c.source_type', \App\Models\BillingCharge::SOURCE_SAAS_SUBSCRIPTION);

        $count = DB::table('saas_credit_allocations')
            ->useWritePdo()
            ->where('tenant_id', $id)
            ->count();

        if (
            (clone $allocations)->count() !== $count ||
            (clone $allocations)->where(function ($q): void {
                $q->whereNull('a.reserved_at')
                    ->orWhereColumn('a.reserved_at', '<', 'g.created_at')
                    ->orWhereColumn('a.consumed_at', '<', 'a.reserved_at')
                    ->orWhereColumn('a.released_at', '<', 'a.reserved_at');
            })->exists()
        ) {
            throw new \LogicException(
                'Origem ou cronologia dos movimentos incompatível.'
            );
        }

        $events = (clone $grants)->select([
            'g.id as event_id',
            'g.amount_cents',
            'g.created_at as occurred_at',
            'c.number as charge_number',
            'c.number as origin_charge_number',
        ])->selectRaw("'grant' as kind, 0 as event_rank");

        foreach ([
            ['reserve', 'reserved_at', 1, null],
            ['consume', 'consumed_at', 2, 'consumed'],
            ['release', 'released_at', 2, 'released'],
        ] as [$kind, $column, $rank, $state]) {

            $event = (clone $allocations)->select([
                'a.id as event_id',
                'a.amount_cents',
                'a.'.$column.' as occurred_at',
                'c.number as charge_number',
                'origin.number as origin_charge_number',
            ])->selectRaw(
                '? as kind, ? as event_rank',
                [$kind, $rank]
            );

            if ($state !== null) {
                $event->where('a.state', $state);
            }

            $events->unionAll($event);
        }

        $result = DB::query()
            ->useWritePdo()
            ->fromSub($events, 'events')
            ->orderByDesc('occurred_at')
            ->orderByDesc('event_rank')
            ->orderByDesc('event_id')
            ->paginate(10, ['*'], 'page', $page);

        return [
            'items' => $result->getCollection()
                ->map(fn ($row) => [
                    'id' => $row->kind.':'.$row->event_id,
                    'kind' => $row->kind,
                    'amount_cents' => (string) $row->amount_cents,
                    'charge_number' => $row->charge_number,
                    'origin_charge_number' => $row->origin_charge_number,
                    'created_at' => Carbon::parse(
                        $row->occurred_at
                    )->toIso8601String(),
                ])->values()->all(),

            'page' => $result->currentPage(),
            'last_page' => $result->lastPage(),
            'total' => $result->total(),
        ];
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
