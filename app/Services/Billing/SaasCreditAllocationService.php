<?php

namespace App\Services\Billing;

use App\Models\BillingCharge;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SaasCreditAllocationService
{
    public function balance(
        string $tenantId
    ): array {
        abort_unless(
            config('billing.credits.enabled', false) === true,
            503
        );

        return DB::transaction(
            function () use ($tenantId): array {
                [$totals] = $this->ledger($tenantId);

                return $totals;
            },
            1
        );
    }

    public function reserve(
        BillingCharge $charge
    ): int {
        $this->requireSpendingTransaction();

        return DB::transaction(
            function () use ($charge): int {

                [$current, $amount] =
                    $this->lockCharge($charge);

                if (
                    $current->status !==
                        BillingCharge::STATUS_PENDING
                ) {
                    $this->reject(
                        'A cobrança não está pendente.'
                    );
                }

                [$totals, $grants, $rows] =
                    $this->ledger($current->tenant_id);

                $existing = $rows->where(
                    'billing_charge_id',
                    $current->id
                );

                if ($existing->isNotEmpty()) {

                    if (
                        $existing->every(
                            fn ($row) =>
                                $row->state === 'reserved'
                        ) &&
                        (int) $existing->sum(
                            'amount_cents'
                        ) === $amount
                    ) {
                        return $amount;
                    }

                    $this->reject(
                        'A cobrança já possui movimentos de crédito incompatíveis.'
                    );
                }

                if (
                    $amount > $totals['available_cents']
                ) {
                    $this->reject(
                        'Crédito comercial insuficiente.'
                    );
                }

                $remaining = $amount;

                // FIFO: oldest grants are used first.

                foreach ($grants as $grant) {

                    $part = min(
                        $remaining,
                        $grant['available_cents']
                    );

                    if ($part <= 0) {
                        continue;
                    }

                    DB::table(
                        'saas_credit_allocations'
                    )->insert([
                        'id' =>
                            (string) Str::uuid(),

                        'tenant_id' =>
                            $current->tenant_id,

                        'credit_grant_id' =>
                            $grant['id'],

                        'billing_charge_id' =>
                            $current->id,

                        'amount_cents' =>
                            $part,

                        'state' =>
                            'reserved',

                        'reserved_at' =>
                            now(),
                    ]);

                    $remaining -= $part;

                    if ($remaining === 0) {
                        break;
                    }
                }

                if ($remaining !== 0) {
                    throw new \LogicException(
                        'Inconsistência na reserva de crédito.'
                    );
                }

                return $amount;

            },
            1
        );
    }

    public function releaseUnissued(
        BillingCharge $charge
    ): int {
        // Release remains possible if spending was
        // subsequently disabled.

        $this->requireTransaction();

        abort_unless(
            config('billing.credits.enabled', false) === true,
            503
        );

        return DB::transaction(
            function () use ($charge): int {

                [$current, $amount] =
                    $this->lockCharge($charge);

                if (!in_array(
                    $current->status,
                    [
                        BillingCharge::STATUS_CANCELED,
                        BillingCharge::STATUS_EXPIRED,
                    ],
                    true
                )) {
                    $this->reject(
                        'A cobrança tem de estar encerrada.'
                    );
                }

                [, , $rows] =
                    $this->ledger($current->tenant_id);

                $existing = $rows->where(
                    'billing_charge_id',
                    $current->id
                );

                if (
                    $existing->isEmpty() ||
                    (int) $existing->sum(
                        'amount_cents'
                    ) !== $amount
                ) {
                    $this->reject(
                        'Reserva inexistente ou incompatível.'
                    );
                }

                if ($existing->every(
                    fn ($row) =>
                        $row->state === 'released'
                )) {
                    return $amount;
                }

                if (!$existing->every(
                    fn ($row) =>
                        $row->state === 'reserved'
                )) {
                    $this->reject(
                        'Não é possível libertar estes movimentos.'
                    );
                }

                $updated = DB::table(
                    'saas_credit_allocations'
                )
                    ->where(
                        'tenant_id',
                        $current->tenant_id
                    )
                    ->where(
                        'billing_charge_id',
                        $current->id
                    )
                    ->where(
                        'state',
                        'reserved'
                    )
                    ->update([
                        'state' =>
                            'released',

                        'released_at' =>
                            now(),
                    ]);

                if ($updated !== $existing->count()) {
                    throw new \LogicException(
                        'Reserva alterada durante a libertação.'
                    );
                }

                return $amount;

            },
            1
        );
    }

    public function consumeFull(
        BillingCharge $charge,
        bool $replay = false
    ): \App\Models\BillingPayment {
        $this->requireSpendingTransaction();

        return DB::transaction(
            function () use (
                $charge,
                $replay
            ): \App\Models\BillingPayment {

                $s = SaasSubscription::query()
                    ->lockForUpdate()
                    ->findOrFail($charge->source_id);

                $c = BillingCharge::query()
                    ->lockForUpdate()
                    ->findOrFail($charge->id);

                $payments = $c->payments()
                    ->lockForUpdate()
                    ->get();

                $p = $payments->first();

                $amount = $this->cents(
                    (string) $c->total
                );

                if (
                    !$c->tenant_id ||
                    $c->tenant_id !== $s->tenant_id ||
                    $c->source_id !== $s->id ||
                    $c->source_type !==
                        BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
                    $c->status !== BillingCharge::STATUS_PAID ||
                    !$c->paid_at ||
                    $c->currency !== 'EUR' ||
                    $amount === null ||
                    $amount <= 0 ||
                    (string) $c->subtotal !== (string) $c->total ||
                    (string) $c->discount !== '0.00' ||
                    data_get($c->metadata, 'renewal') !== true ||
                    data_get($c->metadata, 'credit_settlement.version') !== 1 ||
                    data_get($c->metadata, 'credit_settlement.amount_cents') !== $amount ||
                    data_get($c->metadata, 'settlement_kind') !== 'full_credit' ||
                    $payments->count() !== 1 ||
                    !$p ||
                    $p->provider !== 'internal_credit' ||
                    $p->method !== 'credit' ||
                    $p->status !== \App\Models\BillingPayment::STATUS_PAID ||
                    !$p->paid_at?->equalTo($c->paid_at) ||
                    $p->currency !== 'EUR' ||
                    (string) $p->amount !== (string) $c->total ||
                    data_get($p->metadata, 'settlement_kind') !== 'full_credit' ||
                    data_get($p->metadata, 'credit_amount_cents') !== $amount ||
                    data_get($p->metadata, 'mock') !== false ||
                    data_get($p->metadata, 'sandbox') !== false ||
                    $p->external_id !== null ||
                    $p->provider_reference !== null ||
                    $p->reference !== null ||
                    $p->entity !== null ||
                    $p->expires_at !== null
                ) {
                    $this->reject(
                        'Liquidação por crédito incompatível.'
                    );
                }

                [, , $rows] =
                    $this->ledger($c->tenant_id);

                $existing = $rows->where(
                    'billing_charge_id',
                    $c->id
                );

                $state = $replay
                    ? 'consumed'
                    : 'reserved';

                if (
                    $existing->isEmpty() ||
                    (int) $existing->sum('amount_cents') !== $amount ||
                    !$existing->every(
                        fn ($row) =>
                            $row->state === $state
                    )
                ) {
                    $this->reject(
                        'Movimentos de crédito incompatíveis com a liquidação.'
                    );
                }

                if (!$replay) {

                    $updated = DB::table(
                        'saas_credit_allocations'
                    )
                        ->where('tenant_id', $c->tenant_id)
                        ->where('billing_charge_id', $c->id)
                        ->where('state', 'reserved')
                        ->update([
                            'state' => 'consumed',
                            'consumed_at' => $c->paid_at,
                        ]);

                    if ($updated !== $existing->count()) {
                        throw new \LogicException(
                            'Reserva alterada durante a liquidação.'
                        );
                    }
                }

                return $p->setRelation('charge', $c);

            },
            1
        );
    }

    /** Internal: verify existing reservations without creating new ones. */
    public function assertPartialReservation(
        BillingCharge $charge,
        bool $readOnly = false
    ): void {
        if ($readOnly) {
            $this->requireTransaction();
        } else {
            $this->requireSpendingTransaction();
        }

        $amount = data_get($charge->metadata, 'credit_settlement.amount_cents');

        if ($charge->status !== BillingCharge::STATUS_PENDING ||
            data_get($charge->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
            !is_int($amount) || $amount <= 0 || !$charge->tenant_id) {
            $this->reject('Reserva de pagamento misto incompatível.');
        }

        [, , $rows] = $this->ledger($charge->tenant_id);

        $existing = $rows->where(
            'billing_charge_id',
            $charge->id
        );

        $all = DB::table('saas_credit_allocations')
            ->where('billing_charge_id', $charge->id)
            ->lockForUpdate()
            ->get();

        if ($existing->isEmpty() ||
            $all->count() !== $existing->count() ||
            !$existing->every(fn ($row) => $row->state === 'reserved') ||
            (int) $existing->sum('amount_cents') !== $amount) {
            $this->reject('Reserva de pagamento misto incompatível.');
        }
    }

    /** Consume the original reserved credit only after the matching external settlement. */
    public function consumePartial(BillingCharge $charge, bool $replay = false): void
    {
        $this->requireTransaction();

        $s = SaasSubscription::query()
            ->lockForUpdate()
            ->findOrFail($charge->source_id);

        $c = BillingCharge::query()
            ->lockForUpdate()
            ->findOrFail($charge->id);

        $payments = $c->payments()->lockForUpdate()->get();

        $p = $payments->first();

        $credit = data_get(
            $c->metadata,
            'credit_settlement.amount_cents'
        );

        $external = data_get(
            $c->metadata,
            'credit_settlement.external_cents'
        );

        $total = $this->cents((string) $c->total);

        if (
            !$c->tenant_id ||
            $c->tenant_id !== $s->tenant_id ||
            $c->source_id !== $s->id ||
            $c->source_type !== BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
            $c->status !== BillingCharge::STATUS_PAID ||
            !$c->paid_at ||
            $c->currency !== 'EUR' ||
            (string) $c->subtotal !== (string) $c->total ||
            (string) $c->discount !== '0.00' ||
            data_get($c->metadata, 'credit_settlement.version') !== 1 ||
            data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
            data_get($c->metadata, 'settlement_kind') !== 'partial_credit' ||
            data_get($c->metadata, 'credit_issuance.state') !== 'settled' ||
            !is_int($credit) ||
            !is_int($external) ||
            $total === null ||
            $credit <= 0 ||
            $external <= 0 ||
            $credit >= $total ||
            $external !== $total - $credit ||
            data_get($c->metadata, 'credit_settlement.total_cents') !== $total ||
            $payments->count() !== 1 ||
            !$p ||
            $p->provider !== 'ifthenpay' ||
            $p->method !== \App\Models\BillingPayment::METHOD_MULTIBANCO ||
            $p->status !== \App\Models\BillingPayment::STATUS_PAID ||
            !$p->paid_at?->equalTo($c->paid_at) ||
            $p->currency !== 'EUR' ||
            $this->cents((string) $p->amount) !== $external ||
            $p->provider_reference !== $c->number ||
            data_get($p->metadata, 'payment_kind') !== 'partial_credit_external' ||
            data_get($p->metadata, 'mock') !== false ||
            data_get($p->metadata, 'sandbox') !== false ||
            (
                data_get(
                    $p->metadata,
                    'ifthenpay_callback.source'
                ) !== 'ifthenpay_callback' &&

                data_get(
                    $p->metadata,
                    'ifthenpay_reconciliation.source'
                ) !== 'ifthenpay_reconciliation'
            )
        ) {
            $this->reject(
                'Liquidação de crédito misto incompatível.'
            );
        }

        [, , $rows] = $this->ledger(
            $c->tenant_id
        );

        $existing = $rows->where(
            'billing_charge_id',
            $c->id
        );

        $all = DB::table('saas_credit_allocations')
            ->where('billing_charge_id', $c->id)
            ->lockForUpdate()
            ->get();

        $state = $replay
            ? 'consumed'
            : 'reserved';

        if (
            $existing->isEmpty() ||
            $all->count() !== $existing->count() ||
            !$existing->every(fn ($row) => $row->state === $state) ||
            (int) $existing->sum('amount_cents') !== $credit ||
            (
                $replay &&
                !$existing->every(
                    fn ($row) => $c->paid_at->equalTo(
                        \Illuminate\Support\Carbon::parse(
                            $row->consumed_at
                        )
                    )
                )
            )
        ) {
            $this->reject(
                'Reserva de pagamento misto incompatível.'
            );
        }

        if (!$replay) {

            $updated = DB::table('saas_credit_allocations')
                ->where('tenant_id', $c->tenant_id)
                ->where('billing_charge_id', $c->id)
                ->where('state', 'reserved')
                ->update([
                    'state' => 'consumed',
                    'consumed_at' => $c->paid_at,
                ]);

            if ($updated !== $existing->count()) {
                throw new \LogicException(
                    'Reserva alterada durante a liquidação mista.'
                );
            }
        }
    }

    public function releaseClosedPartial(BillingCharge $charge): int
    {
        $this->requireTransaction();

        $s = SaasSubscription::query()
            ->lockForUpdate()
            ->findOrFail($charge->source_id);

        $c = BillingCharge::query()
            ->lockForUpdate()
            ->findOrFail($charge->id);

        $payments = $c->payments()->lockForUpdate()->get();

        if (
            $s->tenant_id !== $c->tenant_id ||
            $payments->count() !== 1 ||
            \App\Models\SaasCouponRedemption::query()
                ->where('billing_charge_id', $c->id)
                ->lockForUpdate()
                ->first()
        ) {
            $this->reject('Identidade de encerramento incompatível.');
        }

        IfthenpayReconciliationService::assertClosedMixed(
            $payments->first(),
            $c
        );

        $amount = data_get(
            $c->metadata,
            'credit_settlement.amount_cents'
        );

        [, , $rows] = $this->ledger($c->tenant_id);

        $existing = $rows->where(
            'billing_charge_id',
            $c->id
        );

        $all = DB::table('saas_credit_allocations')
            ->where('billing_charge_id', $c->id)
            ->lockForUpdate()
            ->get();

        if (
            $existing->isEmpty() ||
            $existing->count() !== $all->count() ||
            (int) $existing->sum('amount_cents') !== $amount
        ) {
            $this->reject('Reserva original incompatível.');
        }

        if ($existing->every(fn ($row) => $row->state === 'released')) {
            return $amount;
        }

        if (!$existing->every(fn ($row) => $row->state === 'reserved')) {
            $this->reject('Não é possível libertar os movimentos.');
        }

        $updated = DB::table('saas_credit_allocations')
            ->where('tenant_id', $c->tenant_id)
            ->where('billing_charge_id', $c->id)
            ->where('state', 'reserved')
            ->update([
                'state' => 'released',
                'released_at' => now(),
            ]);

        if ($updated !== $existing->count()) {
            throw new \LogicException('Libertação de reserva inconsistente.');
        }

        return $amount;
    }

    private function lockCharge(
        BillingCharge $charge
    ): array {
        // Lock order:
        // subscription -> charge -> existing payments.
        // Wallet operations subsequently lock the tenant.

        $s = SaasSubscription::query()
            ->lockForUpdate()
            ->find($charge->source_id);

        $current = BillingCharge::query()
            ->lockForUpdate()
            ->findOrFail($charge->id);

        $amount = data_get(
            $current->metadata,
            'credit_settlement.amount_cents'
        );

        $total = $this->cents(
            (string) $current->total
        );

        $kind = data_get(
            $current->metadata,
            'credit_settlement.kind'
        );

        $issuance = data_get(
            $current->metadata,
            'credit_issuance'
        );

        if ($kind === 'partial_credit' || $issuance !== null) {

            $state = data_get($issuance, 'state');

            $safeState =
                $state === 'prepared' ||
                (
                    $state === 'closed' &&
                    $current->status === BillingCharge::STATUS_CANCELED &&
                    filled(data_get($issuance, 'closed_at'))
                );

            if (
                $kind !== 'partial_credit' ||
                !$safeState ||
                !filled(data_get($issuance, 'prepared_at')) ||
                data_get($issuance, 'started_at') !== null ||
                $total === null ||
                !is_int($amount) ||
                $amount <= 0 ||
                $amount >= $total ||
                data_get(
                    $current->metadata,
                    'credit_settlement.total_cents'
                ) !== $total ||
                data_get(
                    $current->metadata,
                    'credit_settlement.external_cents'
                ) !== $total - $amount
            ) {
                $this->reject(
                    'Emissão iniciada ou composição financeira incompatível. Reserva preservada.'
                );
            }
        }

        if (
            !$s ||
            !$current->tenant_id ||
            $s->id !== $current->source_id ||
            $s->tenant_id !== $current->tenant_id ||
            $current->source_type !==
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
            $current->currency !== 'EUR' ||
            $s->currency !== 'EUR' ||
            $current->paid_at !== null ||
            data_get(
                $current->metadata,
                'renewal'
            ) !== true ||
            data_get(
                $current->metadata,
                'credit_settlement.version'
            ) !== 1 ||
            !is_int($amount) ||
            $amount <= 0 ||
            $total === null ||
            $amount > $total ||
            (string) $current->subtotal !==
                (string) $current->total ||
            (string) $current->discount !== '0.00' ||
            data_get(
                $current->metadata,
                'advance_issuance'
            ) !== null ||
            $current->payments()
                ->lockForUpdate()
                ->first() ||
            \App\Models\SaasCouponRedemption::query()
                ->where(
                    'billing_charge_id',
                    $current->id
                )
                ->lockForUpdate()
                ->first()
        ) {
            $this->reject(
                'Cobrança incompatível com a reserva de crédito sem emissão externa.'
            );
        }

        return [$current, $amount];
    }

    private function ledger(
        string $tenantId
    ): array {
        // One mutex per tenant for allocation operations.
        // Grant creation only appends new funds.

        Tenant::query()
            ->lockForUpdate()
            ->findOrFail($tenantId);

        $grants = DB::table('saas_credit_grants')
            ->where(
                'tenant_id',
                $tenantId
            )
            ->where(
                'currency',
                'EUR'
            )
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $rows = DB::table('saas_credit_allocations')
            ->where(
                function ($query) use (
                    $tenantId,
                    $grants
                ): void {

                    $query
                        ->where(
                            'tenant_id',
                            $tenantId
                        )
                        ->orWhereIn(
                            'credit_grant_id',
                            $grants->pluck('id')->all()
                        );
                }
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $totals = [
            'granted_cents' => 0,
            'reserved_cents' => 0,
            'consumed_cents' => 0,
            'available_cents' => 0,
        ];

        $available = [];

        foreach ($grants as $grant) {

            $value = $this->positiveInteger(
                $grant->amount_cents
            );

            $totals['granted_cents'] =
                $this->add(
                    $totals['granted_cents'],
                    $value
                );

            $available[$grant->id] = [
                'id' =>
                    $grant->id,

                'available_cents' =>
                    $value,
            ];
        }

        foreach ($rows as $row) {

            $value = $this->positiveInteger(
                $row->amount_cents
            );

            $id = $row->credit_grant_id;

            if (
                $row->tenant_id !== $tenantId ||
                !isset($available[$id]) ||
                !in_array(
                    $row->state,
                    [
                        'reserved',
                        'consumed',
                        'released',
                    ],
                    true
                )
            ) {
                throw new \LogicException(
                    'Movimento de crédito inconsistente.'
                );
            }

            if ($row->state === 'released') {

                if (
                    !$row->released_at ||
                    $row->consumed_at
                ) {
                    throw new \LogicException(
                        'Libertação inconsistente.'
                    );
                }

                continue;
            }

            if (
                $row->released_at ||
                (
                    ($row->state === 'consumed') !==
                    ($row->consumed_at !== null)
                )
            ) {
                throw new \LogicException(
                    'Estado de crédito inconsistente.'
                );
            }

            if (
                $value >
                    $available[$id]['available_cents']
            ) {
                throw new \LogicException(
                    'Crédito alocado acima do valor atribuído.'
                );
            }

            $available[$id]['available_cents'] -= $value;

            $key = $row->state === 'reserved'
                ? 'reserved_cents'
                : 'consumed_cents';

            $totals[$key] = $this->add(
                $totals[$key],
                $value
            );
        }

        $totals['available_cents'] =
            $totals['granted_cents'] -
            $totals['reserved_cents'] -
            $totals['consumed_cents'];

        return [
            $totals,
            $available,
            $rows,
        ];
    }

    private function positiveInteger(
        mixed $value
    ): int {
        $s = (string) $value;

        if (!preg_match(
            '/\A[1-9][0-9]{0,17}\z/',
            $s
        )) {
            throw new \LogicException(
                'Montante de crédito inválido.'
            );
        }

        return (int) $s;
    }

    private function add(
        int $a,
        int $b
    ): int {
        if ($a > PHP_INT_MAX - $b) {
            throw new \LogicException(
                'Limite monetário excedido.'
            );
        }

        return $a + $b;
    }

    private function cents(
        string $value
    ): ?int {
        if (!preg_match(
            '/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/',
            $value,
            $m
        )) {
            return null;
        }

        return (int) $m[1] * 100 +
            (int) $m[2];
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException(
                'A operação exige uma transação financeira.'
            );
        }
    }

    private function requireSpendingTransaction(): void
    {
        $this->requireTransaction();

        abort_unless(
            config(
                'billing.credits.enabled',
                false
            ) === true &&
            config(
                'billing.credits.spending_enabled',
                false
            ) === true,
            503
        );
    }

    private function reject(
        string $message
    ): never {
        throw ValidationException::withMessages([
            'credit' => $message,
        ]);
    }
}