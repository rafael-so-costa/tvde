<?php

namespace App\Http\Controllers;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BackofficeLatePaymentController extends Controller
{
    private const STATES = [
        'reported',
        'verified_for_manual_review',
        'under_review',
        'refund_requested',
        'resolution_recorded',
    ];

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'state' => [
                'nullable',
                Rule::in(self::STATES),
            ],
            'advance_only' => [
                'sometimes',
                'boolean',
            ],

            'per_page' => [
                'nullable',
                Rule::in([15, 25, 50]),
            ],
        ]);

        $query = BillingPayment::query()
            ->with('charge.tenant')
            ->where('provider', 'ifthenpay')
            ->where(
                'method',
                BillingPayment::METHOD_MULTIBANCO
            )
            ->where(
                'status',
                BillingPayment::STATUS_EXPIRED
            )
            ->whereNotNull(
                'metadata->late_payment_review->state'
            )
            ->whereHas('charge', function ($query): void {
                $query
                    ->where(
                        'source_type',
                        BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                    )
                    ->where(
                        'status',
                        BillingCharge::STATUS_EXPIRED
                    );
            });

        if (!empty($input['advance_only'])) {
            $query->whereHas(
                'charge',
                fn ($charge) =>
                    $charge->where(
                        'metadata->advance_payment',
                        true
                    )
            );
        }

        if (!empty($input['state'])) {
            $query->where(
                'metadata->late_payment_review->state',
                $input['state']
            );
        }

        $result = $query
            ->orderByDesc('updated_at')
            ->paginate(
                (int) ($input['per_page'] ?? 15)
            );

        return response()->json([
            'data' => array_map(
                fn (BillingPayment $payment): array =>
                    $this->serialize($payment),
                $result->items()
            ),
            'meta' => [
                'current_page' => $result->currentPage(),
                'last_page' => $result->lastPage(),
                'total' => $result->total(),
                'per_page' => $result->perPage(),
            ],
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $payment = BillingPayment::query()
            ->with('charge.tenant')
            ->findOrFail($id);

        $this->assertEligible($payment);

        return response()->json([
            'data' => $this->serialize($payment),
        ]);
    }

    private function pendingAdvances(): \Illuminate\Database\Eloquent\Builder
    {
        return BillingCharge::query()
            ->useWritePdo()
            ->where(
                'source_type',
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION
            )
            ->where(
                'status',
                BillingCharge::STATUS_PENDING
            )
            ->where(
                'metadata->advance_payment',
                true
            );
    }

    public function mixedQueue(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        if (array_diff(array_keys($request->all()), ['page'])) {
            throw ValidationException::withMessages([
                'request' => 'Parâmetros não permitidos.',
            ]);
        }

        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        $result = BillingCharge::query()
            ->useWritePdo()
            ->where('source_type', BillingCharge::SOURCE_SAAS_SUBSCRIPTION)
            ->where('status', BillingCharge::STATUS_PENDING)
            ->where('metadata->credit_settlement->kind', 'partial_credit')
            ->with(['tenant', 'payments'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15, ['*'], 'page', (int) ($input['page'] ?? 1));

        return response()->json([
            'data' => $result->getCollection()
                ->map(fn (BillingCharge $c) => $this->mixedQueueItem($c))
                ->values(),

            'meta' => [
                'current_page' => $result->currentPage(),
                'last_page' => $result->lastPage(),
                'total' => $result->total(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function mixedQueueItem(BillingCharge $c): array
    {
        $credit = data_get($c->metadata, 'credit_settlement.amount_cents');
        $external = data_get($c->metadata, 'credit_settlement.external_cents');
        $total = data_get($c->metadata, 'credit_settlement.total_cents');

        $state = data_get($c->metadata, 'credit_issuance.state');
        $started = data_get($c->metadata, 'credit_issuance.started_at');
        $issued = data_get($c->metadata, 'credit_issuance.issued_at');

        $decimal = static fn (int $n): string =>
            sprintf('%d.%02d', intdiv($n, 100), $n % 100);

        $valid =
            is_int($total) &&
            is_int($credit) &&
            is_int($external) &&
            $total <= 999999999999 &&
            $credit > 0 &&
            $credit < $total &&
            $external === $total - $credit &&
            $decimal($total) === (string) $c->total &&
            (string) $c->subtotal === (string) $c->total &&
            (string) $c->discount === '0.00' &&
            $c->currency === 'EUR' &&
            !$c->paid_at &&
            $c->tenant !== null &&
            data_get($c->metadata, 'renewal') === true &&
            data_get($c->metadata, 'initial_checkout') === false &&
            data_get($c->metadata, 'credit_settlement.version') === 1 &&
            data_get($c->metadata, 'credit_closure') === null &&
            data_get($c->metadata, 'settlement_kind') === null;

        $status = 'review';
        $action = null;

        $p = $c->payments->count() === 1
            ? $c->payments->first()
            : null;

        if (
            $valid &&
            $state === 'prepared' &&
            $started === null &&
            $issued === null &&
            $c->payments->isEmpty()
        ) {
            $status = 'prepared';

            if (config('billing.credits.enabled', false) === true) {
                $action = 'cancel_prepared';
            }

        } elseif (
            $valid &&
            $state === 'started' &&
            filled($started) &&
            $issued === null &&
            $c->payments->isEmpty() &&
            data_get($c->metadata, 'credit_issuance.sandbox') === false
        ) {
            $status = 'issuance_uncertain';
            $action = 'recover_missing';

        } elseif (
            $valid &&
            $state === 'issued' &&
            filled($started) &&
            filled($issued) &&
            $p &&
            $p->status === BillingPayment::STATUS_PENDING &&
            !$p->paid_at &&
            $p->expires_at &&
            $p->provider === 'ifthenpay' &&
            $p->method === BillingPayment::METHOD_MULTIBANCO &&
            $p->currency === 'EUR' &&
            (string) $p->amount === $decimal($external) &&
            $p->provider_reference === $c->number &&
            data_get($p->metadata, 'payment_kind') === 'partial_credit_external' &&
            data_get($p->metadata, 'mock') === false &&
            data_get($p->metadata, 'sandbox') === false &&
            data_get($p->metadata, 'late_payment_review.state') === null &&
            data_get($c->metadata, 'credit_issuance.sandbox') === false &&
            preg_match('/\A[0-9]{5}\z/', (string) $p->entity) &&
            preg_match('/\A[0-9]{9}\z/', (string) $p->reference)
        ) {
            $status = $p->expires_at->isPast()
                ? 'reference_expired'
                : 'reference_ready';

            if ($status === 'reference_expired') {
                $action = 'close_issued';
            }
        }

        // Action suggestions are not mutation authorization.
        // Each financial endpoint revalidates its own context.

        return [
            'id' => $c->id,
            'number' => $c->number,
            'tenant' => $c->tenant?->nome,
            'currency' => $c->currency,

            'total_cents' => $valid ? $total : null,
            'credit_cents' => $valid ? $credit : null,
            'external_cents' => $valid ? $external : null,

            'status' => $status,
            'action' => $action,

            'created_at' => $c->created_at?->toIso8601String(),
            'expires_at' => $p?->expires_at?->toIso8601String(),
        ];
    }

    public function cancelPreparedMixed(
        Request $request,
        string $id
    ): JsonResponse {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        if (array_diff(
            array_keys($request->all()),
            ['confirmation', 'notes']
        )) {
            throw ValidationException::withMessages([
                'request' => 'Parâmetros não permitidos.',
            ]);
        }

        $input = $request->validate([
            'confirmation' => ['required', 'string', 'max:50'],
            'notes' => ['required', 'string', 'min:20', 'max:1000'],
        ]);

        $c = DB::transaction(function () use (
            $id, $input, $request
        ): BillingCharge {

            $hint = BillingCharge::query()
                ->useWritePdo()
                ->findOrFail($id);

            abort_unless(
                $hint->source_type === BillingCharge::SOURCE_SAAS_SUBSCRIPTION,
                404
            );

            // Lock order:
            // subscription -> charge -> payments -> wallet.

            $s = \App\Models\SaasSubscription::query()
                ->lockForUpdate()
                ->findOrFail($hint->source_id);

            $current = BillingCharge::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $current->setRelation(
                'payments',
                $current->payments()->lockForUpdate()->get()
            );

            $requestId = data_get(
                $current->metadata,
                'credit_settlement.request_id'
            );

            if (
                $current->source_type !== BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
                $current->source_id !== $s->id ||
                $current->tenant_id !== $s->tenant_id ||
                $current->status !== BillingCharge::STATUS_PENDING ||
                $current->number !== $input['confirmation'] ||
                mb_strlen(trim($input['notes'])) < 20 ||
                data_get($current->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
                !is_string($requestId) ||
                !\Illuminate\Support\Str::isUuid($requestId) ||
                $current->idempotency_key !==
                    'saas-credit-partial:'.$s->id.':'.strtolower($requestId) ||
                $this->mixedQueueItem($current)['action'] !== 'cancel_prepared'
            ) {
                throw ValidationException::withMessages([
                    'payment' =>
                        'Preparação incompatível. Reserva preservada.',
                ]);
            }

            app(
                \App\Services\Billing\SaasCreditAllocationService::class
            )->assertPartialReservation($current, true);

            $closed = app(
                \App\Services\SaasRenewalService::class
            )->cancelPreparedPartialCreditRenewal(
                $s->tenant_id,
                $requestId
            );

            if (
                $closed->id !== $current->id ||
                $closed->status !== BillingCharge::STATUS_CANCELED
            ) {
                throw new \LogicException('Encerramento incompatível.');
            }

            $meta = $closed->metadata;

            $meta['credit_closure'] = [
                'kind' => 'never_started',

                'closed_by_user_id' =>
                    (string) $request->user()->id,

                'closed_at' =>
                    data_get($meta, 'credit_issuance.closed_at'),

                'notes' => trim($input['notes']),

                'provider_confirmation_declared' => false,

                'payment_lookup_empty' => false,
            ];

            $closed->metadata = $meta;
            $closed->save();

            return $closed;

        }, 1);

        return response()->json([
            'message' => 'Preparação encerrada e reserva libertada.',

            'data' => [
                'charge_id' => $c->id,
                'status' => $c->status,

                'released_cents' =>
                    data_get($c->metadata, 'credit_settlement.amount_cents'),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function advances(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->isSuperAdmin(),
            403
        );

        $request->validate([
            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
        ]);

        $result = $this->pendingAdvances()
            ->with(['tenant', 'payments'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15);

        $items = $result->getCollection()
            ->map(function (BillingCharge $charge): array {

                $pending = $charge->payments->where(
                    'status',
                    BillingPayment::STATUS_PENDING
                );

                $payment = $pending->count() === 1
                    ? $pending->first()
                    : null;

                return [
                    'id' => $charge->id,
                    'number' => $charge->number,
                    'total' => $charge->total,
                    'currency' => $charge->currency,
                    'status' => $charge->status,

                    'tenant' => $charge->tenant?->nome,

                    'created_at' =>
                        $charge->created_at?->toIso8601String(),

                    'period_start' =>
                        $charge->period_start?->toIso8601String(),

                    'period_end' =>
                        $charge->period_end?->toIso8601String(),

                    'expires_at' =>
                        $payment?->expires_at?->toIso8601String(),

                    'closure_kind' =>
                        $this->advanceClosureKind($charge),

                    'has_reference' =>
                        $payment !== null &&
                        filled($payment->reference),

                    ...\App\Support\BillingChargeSituation::describe(
                        $charge
                    ),
                ];
            })
            ->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $result->currentPage(),
                'last_page' => $result->lastPage(),
                'total' => $result->total(),
            ],
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    public function recoverAdvance(
        Request $request,
        string $id
    ): JsonResponse {
        return $this->inspectAdvance($request, $id, true);
    }

    public function inspectAdvance(
        Request $request,
        string $id,
        bool $recover = false
    ): JsonResponse {
        abort_unless(
            $request->user()?->isSuperAdmin(),
            403
        );

        if ($request->all() !== []) {
            throw ValidationException::withMessages([
                'request' =>
                    'A consulta não aceita parâmetros financeiros.',
            ]);
        }

        $charge = $this->pendingAdvances()
            ->with('payments')
            ->findOrFail($id);

        $payments = $charge->payments;

        $pending = $payments->where(
            'status',
            BillingPayment::STATUS_PENDING
        );

        $reject = static function (string $message): never {
            throw ValidationException::withMessages([
                'payment' => $message,
            ]);
        };

        if (
            $pending->count() > 1 ||
            $payments->contains('status', 'paid') ||
            ($payments->isNotEmpty() && $pending->isEmpty()) ||
            $charge->paid_at !== null ||
            $charge->currency !== 'EUR' ||
            (float) $charge->total <= 0
        ) {
            $reject(
                'Cobrança com dados incompatíveis. Requer análise.'
            );
        }

        // Advance charges use their number as provider orderId.
        // Never guess a different external identity.

        $orderId = (string) $charge->number;

        if (!preg_match(
            '/\A[A-Za-z0-9-]{1,25}\z/',
            $orderId
        )) {
            $reject(
                'Identificador externo incompatível.'
            );
        }

        $payment = $pending->first();

        if ($payment && (
            $payment->provider !== 'ifthenpay' ||
            $payment->method !== BillingPayment::METHOD_MULTIBANCO ||
            (bool) data_get($payment->metadata, 'mock', false) ||
            (bool) data_get($payment->metadata, 'sandbox', false) ||
            $payment->paid_at !== null ||
            !filled($payment->reference) ||
            !filled($payment->external_id) ||
            $payment->provider_reference !== $orderId ||
            (string) $payment->amount !== (string) $charge->total ||
            $payment->currency !== $charge->currency
        )) {
            $reject(
                'Pagamento simulado ou com identidade incompatível.'
            );
        }

        if ($recover && (
            !$payment ||
            $payments->count() !== 1 ||
            !preg_match('/\A[0-9]{5}\z/', (string) $payment->entity) ||
            data_get($payment->metadata, 'late_payment_review.state') ||
            !$charge->tenant_id
        )) {
            $reject(
                'A recuperação exige uma única referência local elegível.'
            );
        }

        $key = trim((string) config(
            'billing.providers.ifthenpay.backoffice_key',
            ''
        ));

        if ($key === '') {
            throw ValidationException::withMessages([
                'provider' =>
                    'Backoffice Key não configurada.',
            ]);
        }

        $url = (string) config(
            'billing.providers.ifthenpay.reconciliation_url',
            'https://api.ifthenpay.com/v2/payments/read'
        );

        try {
            // Query by orderId, without an amount filter.
            // Divergent or duplicated payments must remain visible.

            $response = \Illuminate\Support\Facades\Http::acceptJson()
                ->asJson()
                ->timeout(
                    max(
                        1,
                        min(
                            30,
                            (int) config(
                                'billing.providers.ifthenpay.reconciliation_timeout',
                                15
                            )
                        )
                    )
                )
                ->post($url, [
                    'boKey' => $key,
                    'orderId' => $orderId,
                ]);

            $data = $response->json();

            if (
                !$response->successful() ||
                !is_array($data) ||
                !isset($data['payments']) ||
                !is_array($data['payments']) ||
                (
                    isset($data['status']) &&
                    (string) $data['status'] !== '200'
                )
            ) {
                throw new \RuntimeException(
                    'Resposta externa incompatível.'
                );
            }
        } catch (\Throwable) {
            \Illuminate\Support\Facades\Log::warning(
                'FrotaPro: consulta de antecipação indisponível.',
                [
                    'charge_id' => $charge->id,
                    'user_id' => (string) $request->user()->id,
                ]
            );

            return response()->json([
                'message' =>
                    'Não foi possível consultar a Ifthenpay.',
            ], 502)->header(
                'Cache-Control',
                'private, no-store'
            );
        }

        $found = 0;
        $matched = 0;
        $malformed = 0;

        $expected = $this->advanceAmountCents(
            (string) $charge->total
        );

        foreach ($data['payments'] as $item) {

            if (
                !is_array($item) ||
                !isset($item['orderId']) ||
                !is_scalar($item['orderId'])
            ) {
                $malformed++;
                continue;
            }

            if (
                (string) $item['orderId'] !== $orderId
            ) {
                continue;
            }

            $found++;

            if (
                !isset(
                    $item['amount'],
                    $item['reference'],
                    $item['requestId']
                ) ||
                !is_scalar($item['amount']) ||
                !is_scalar($item['reference']) ||
                !is_scalar($item['requestId'])
            ) {
                continue;
            }

            $actual = $this->advanceAmountCents(
                (string) $item['amount']
            );

            if (
                $actual === null ||
                $expected === null ||
                $actual !== $expected ||
                !filled((string) $item['reference']) ||
                !filled((string) $item['requestId'])
            ) {
                continue;
            }

            if ($payment && (
                (string) $item['reference'] !==
                    (string) $payment->reference ||
                (string) $item['requestId'] !==
                    (string) $payment->external_id
            )) {
                continue;
            }

            $status =
                $item['status']
                ?? $item['paymentStatus']
                ?? 'paid';

            $entity =
                $item['entity']
                ?? $item['Entidade']
                ?? null;

            if (!is_string($status) || !in_array(
                strtolower(trim($status)),
                [
                    'paid',
                    'completed',
                    'confirmed',
                    'settled',
                    'success',
                ],
                true
            )) {
                continue;
            }

            $entityMatches =
                $payment &&
                is_scalar($entity) &&
                in_array(
                    (string) $entity,
                    [
                        (string) $payment->entity,
                        'MB',
                    ],
                    true
                );

            if (
                $payment &&
                $entity !== null &&
                !$entityMatches
            ) {
                continue;
            }

            if ($recover && !$entityMatches) {
                continue;
            }

            $matched++;
        }

        $outcome = match (true) {
            $malformed > 0 =>
                'review',

            $found === 0 =>
                'not_found',

            $found !== 1 || $matched !== 1 =>
                'review',

            $payment === null =>
                'candidate_found',

            default =>
                'match_found',
        };

        if ($recover) {
            if ($outcome !== 'match_found' || !$payment) {
                $reject(
                    'Não existe confirmação externa inequívoca para liquidar a cobrança.'
                );
            }

            $settled = DB::transaction(function () use (
                $charge,
                $payment,
                $request,
                $reject
            ): BillingPayment {

                // Lock order:
                // subscription -> charge -> payment.

                [$locked, $current] =
                    \App\Services\Billing\BillingService::lockPaymentContext(
                        $payment->id,
                        true
                    );

                $subscription =
                    \App\Models\SaasSubscription::query()
                        ->lockForUpdate()
                        ->find($current->source_id);

                if (
                    !$subscription ||
                    $subscription->tenant_id !==
                        $current->tenant_id ||
                    $current->getAttributes() !==
                        $charge->getAttributes() ||
                    $locked->getAttributes() !==
                        $payment->getAttributes() ||
                    $current->payments()
                        ->lockForUpdate()
                        ->get()
                        ->count() !== 1 ||
                    $current->status !==
                        BillingCharge::STATUS_PENDING ||
                    $locked->status !==
                        BillingPayment::STATUS_PENDING
                ) {
                    $reject(
                        'A situação foi alterada. Atualize a listagem.'
                    );
                }

                // Do not settle when a competing obligation
                // or more recent settlement exists.

                $other = BillingCharge::query()
                    ->where(
                        'tenant_id',
                        $current->tenant_id
                    )
                    ->where(
                        'source_type',
                        BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                    )
                    ->where(
                        'id',
                        '<>',
                        $current->id
                    )
                    ->where(function ($query) use ($current) {

                        $query->where(
                            'status',
                            BillingCharge::STATUS_PENDING
                        )->orWhere(function ($q) use ($current) {

                            $q->where(
                                'status',
                                BillingCharge::STATUS_PAID
                            )->where(
                                'paid_at',
                                '>=',
                                $current->created_at
                            );
                        });
                    })
                    ->lockForUpdate()
                    ->first(['id']);

                if ($other) {
                    $reject(
                        'Existe outra cobrança concorrente. Requer regularização.'
                    );
                }

                $evidence = [
                    'source' =>
                        'backoffice_advance_recovery',

                    'verified_by_user_id' =>
                        (string) $request->user()->id,

                    'verified_at' =>
                        now()->toIso8601String(),

                    'order_id' =>
                        $locked->provider_reference,

                    'request_id' =>
                        $locked->external_id,

                    'entity' =>
                        $locked->entity,

                    'reference' =>
                        $locked->reference,

                    'amount' =>
                        (string) $locked->amount,
                ];

                // Use the existing settlement engine.
                // It validates the original commercial quote,
                // amount, subscription, plan and purchased period.

                $settled =
                    app(\App\Services\Billing\BillingService::class)
                        ->confirmPaid(
                            $locked,
                            $evidence
                        );

                // Persist administrative recovery evidence.
                // This is inside the same financial transaction.

                $metadata = $settled->metadata ?? [];

                $metadata['advance_recovery'] = $evidence;

                $settled->metadata = $metadata;
                $settled->save();

                return $settled;
            }, 1);

            return response()->json([
                'message' =>
                    'Pagamento confirmado e subscrição regularizada.',

                'data' => [
                    'payment_id' => $settled->id,

                    'financial_state_changed' => true,
                ],
            ])->header(
                'Cache-Control',
                'private, no-store'
            );
        }

        $message = match ($outcome) {
            'not_found' =>
                'Não foram encontrados pagamentos correspondentes. Isto não confirma o cancelamento da referência.',

            'candidate_found' =>
                'Encontrado um possível pagamento sem referência local associada. Requer recuperação validada.',

            'match_found' =>
                'Encontrado um pagamento correspondente à referência e ao montante registados. Requer reconciliação pelo motor financeiro.',

            default =>
                'Resposta, montantes, identificadores ou pagamentos múltiplos requerem análise.',
        };

        \Illuminate\Support\Facades\Log::info(
            'FrotaPro: consulta administrativa de antecipação.',
            [
                'charge_id' => $charge->id,
                'user_id' => (string) $request->user()->id,
                'outcome' => $outcome,
                'found' => $found,
                'matched' => $matched,
            ]
        );

        return response()->json([
            'message' => $message,
            'data' => [
                'outcome' => $outcome,
                'found' => $found,
                'matched' => $matched,
                'financial_state_changed' => false,
                'checked_at' => now()->toIso8601String(),
            ],
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    public function closeIssuedMixed(
        Request $request,
        string $id
    ): JsonResponse {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $input = $request->validate([
            'confirmation' => ['required', 'string', 'max:50'],
            'notes' => ['required', 'string', 'min:20', 'max:1000'],
            'external_reference' => ['required', 'string', 'min:5', 'max:150'],
            'provider_confirmed' => ['required', 'boolean'],
        ]);

        if (
            array_diff(array_keys($request->all()), array_keys($input)) ||
            $input['provider_confirmed'] !== true
        ) {
            throw ValidationException::withMessages([
                'payment' => 'Confirmação documental obrigatória.',
            ]);
        }

        try {
            $charge = app(
                \App\Services\Billing\IfthenpayReconciliationService::class
            )->closeIssuedMixed(
                $id,
                $request->user(),
                $input
            );
        } catch (
            \Illuminate\Http\Client\ConnectionException |
            \RuntimeException $exception
        ) {
            throw ValidationException::withMessages([
                'payment' => 'Consulta ou encerramento incompatível. Reserva preservada.',
            ]);
        }

        return response()->json([
            'message' => 'Referência encerrada e reserva libertada.',
            'data' => [
                'charge_id' => $charge->id,
                'status' => $charge->status,
                'released_cents' => data_get(
                    $charge->metadata,
                    'credit_settlement.amount_cents'
                ),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function recoverMissingMixed(
        Request $request,
        string $id
    ): JsonResponse {
        abort_unless(
            $request->user()?->isSuperAdmin(),
            403
        );

        if ($request->all() !== []) {
            throw ValidationException::withMessages([
                'payment' =>
                    'A recuperação não aceita parâmetros financeiros.',
            ]);
        }

        try {

            $payment = app(
                \App\Services\Billing\IfthenpayReconciliationService::class
            )->recoverMissingMixed(
                $id,
                $request->user()
            );

        } catch (
            \Illuminate\Http\Client\ConnectionException |
            \RuntimeException $exception
        ) {
            throw ValidationException::withMessages([
                'payment' =>
                    'Evidência externa incompatível ou indisponível. Reserva preservada.',
            ]);
        }

        return response()->json([
            'message' =>
                'Pagamento misto original recuperado e liquidado.',

            'data' => [
                'payment_id' => $payment->id,
                'status' => $payment->status,
                'amount' => $payment->amount,
                'currency' => $payment->currency,

                'financial_state_changed' => true,
            ],
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    public function recoverMissingAdvance(
        Request $request,
        string $id
    ): JsonResponse {
        abort_unless(
            $request->user()?->isSuperAdmin(),
            403
        );

        $reject = static function (
            string $message
        ): never {
            throw ValidationException::withMessages([
                'payment' => $message,
            ]);
        };

        if ($request->all() !== []) {
            $reject(
                'A recuperação não aceita parâmetros financeiros.'
            );
        }

        $charge = $this->pendingAdvances()
            ->with('payments')
            ->findOrFail($id);

        $mbKey = trim((string) config(
            'billing.providers.ifthenpay.mb_key',
            ''
        ));

        $boKey = trim((string) config(
            'billing.providers.ifthenpay.backoffice_key',
            ''
        ));

        $attempt = data_get(
            $charge->metadata,
            'advance_issuance',
            []
        );

        if (
            !$charge->tenant_id ||
            $charge->paid_at ||
            $charge->payments->isNotEmpty() ||
            $charge->currency !== 'EUR' ||
            (float) $charge->total <= 0 ||
            !preg_match(
                '/\ASAAS-[A-F0-9]{20}\z/',
                $charge->number
            ) ||
            !config('billing.providers.ifthenpay.enabled') ||
            config(
                'billing.providers.ifthenpay.sandbox',
                true
            ) !== false ||
            $mbKey === '' ||
            $boKey === '' ||
            data_get($attempt, 'state') !== 'started' ||
            data_get($attempt, 'sandbox') !== false ||
            data_get(
                $attempt,
                'mb_key_hash'
            ) !== hash_hmac(
                'sha256',
                $mbKey,
                (string) config('app.key')
            ) ||
            !filled(
                data_get($attempt, 'started_at')
            )
        ) {
            $reject(
                'Emissão sem evidência local suficiente ou integração incompatível.'
            );
        }

        try {

            $response =
                \Illuminate\Support\Facades\Http::acceptJson()
                    ->asJson()
                    ->timeout(15)
                    ->post(
                        (string) config(
                            'billing.providers.ifthenpay.reconciliation_url',
                            'https://api.ifthenpay.com/v2/payments/read'
                        ),
                        [
                            'boKey' => $boKey,
                            'orderId' => $charge->number,
                        ]
                    );

            $data = $response->json();

            if (
                !$response->successful() ||
                !is_array($data) ||
                (string) ($data['status'] ?? '') !== '200' ||
                !is_array($data['payments'] ?? null)
            ) {
                throw new \RuntimeException(
                    'Resposta externa inválida.'
                );
            }

        } catch (\Throwable) {

            return response()->json([
                'message' =>
                    'Não foi possível consultar a Ifthenpay.',
            ], 502)->header(
                'Cache-Control',
                'private, no-store'
            );
        }

        if (count($data['payments']) !== 1) {
            $reject(
                'A consulta não devolveu exatamente um pagamento concluído.'
            );
        }

        $row = array_values($data['payments'])[0];

        if (
            !is_array($row) ||
            ($row['orderId'] ?? null) !== $charge->number ||
            ($row['subEntity'] ?? null) !== $mbKey ||
            !is_string($row['reference'] ?? null) ||
            !preg_match(
                '/\A[0-9]{9}\z/',
                $row['reference']
            ) ||
            !is_string($row['requestId'] ?? null) ||
            !preg_match(
                '/\A[A-Za-z0-9_-]{1,255}\z/',
                $row['requestId']
            ) ||
            !is_scalar($row['amount'] ?? null) ||
            is_bool($row['amount']) ||
            $this->advanceAmountCents(
                (string) $row['amount']
            ) !== $this->advanceAmountCents(
                (string) $charge->total
            ) ||
            !is_string($row['entity'] ?? null) ||
            !is_string($row['paymentDate'] ?? null) ||
            !preg_match(
                '/\A[0-9]{2}-[0-9]{2}-[0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/',
                $row['paymentDate']
            )
        ) {
            $reject(
                'Identidade, conta Multibanco ou montante incompatível.'
            );
        }

        $status =
            $row['status']
            ?? $row['paymentStatus']
            ?? 'paid';

        if (
            !is_string($status) ||
            !in_array(
                strtolower(trim($status)),
                [
                    'paid',
                    'completed',
                    'confirmed',
                    'settled',
                    'success',
                ],
                true
            )
        ) {
            $reject(
                'O pagamento não está concluído.'
            );
        }

        // MB identifies the method, not a numeric entity.

        $entity = $row['entity'] === 'MB'
            ? null
            : $row['entity'];

        if (
            $entity !== null &&
            !preg_match('/\A[0-9]{5}\z/', $entity)
        ) {
            $reject(
                'Método de pagamento incompatível.'
            );
        }

        $date = \DateTimeImmutable::createFromFormat(
            '!d-m-Y H:i:s',
            $row['paymentDate']
        );

        if (
            !$date ||
            $date->format('d-m-Y H:i:s') !==
                $row['paymentDate']
        ) {
            $reject(
                'Data externa inválida.'
            );
        }

        $settled = DB::transaction(function () use (
            $charge,
            $row,
            $entity,
            $request,
            $reject
        ): BillingPayment {

            // Lock order:
            // subscription -> charge -> payment.

            $subscription =
                \App\Models\SaasSubscription::query()
                    ->lockForUpdate()
                    ->find($charge->source_id);

            $current = BillingCharge::query()
                ->lockForUpdate()
                ->findOrFail($charge->id);

            if (
                !$subscription ||
                $subscription->tenant_id !==
                    $current->tenant_id ||
                $current->getAttributes() !==
                    $charge->getAttributes() ||
                $current->payments()
                    ->lockForUpdate()
                    ->first() ||
                $current->status !==
                    BillingCharge::STATUS_PENDING ||
                \App\Models\SaasCouponRedemption::query()
                    ->where('billing_charge_id', $current->id)
                    ->lockForUpdate()
                    ->first()
            ) {
                $reject(
                    'A situação foi alterada. Atualize a listagem.'
                );
            }

            $other = BillingCharge::query()
                ->where(
                    'tenant_id',
                    $current->tenant_id
                )
                ->where(
                    'source_type',
                    BillingCharge::SOURCE_SAAS_SUBSCRIPTION
                )
                ->where(
                    'id',
                    '<>',
                    $current->id
                )
                ->where(function ($q) use ($current) {

                    $q->where(
                        'status',
                        BillingCharge::STATUS_PENDING
                    )->orWhere(
                        fn ($p) => $p
                            ->where(
                                'status',
                                BillingCharge::STATUS_PAID
                            )
                            ->where(
                                'paid_at',
                                '>=',
                                $current->created_at
                            )
                    );
                })
                ->lockForUpdate()
                ->first();

            if ($other) {
                $reject(
                    'Existe outra cobrança concorrente. Requer análise.'
                );
            }

            $duplicate = BillingPayment::query()
                ->where('provider', 'ifthenpay')
                ->where(
                    fn ($q) => $q
                        ->where(
                            'external_id',
                            $row['requestId']
                        )
                        ->orWhere(
                            'provider_reference',
                            $current->number
                        )
                )
                ->lockForUpdate()
                ->first();

            if ($duplicate) {
                $reject(
                    'A identidade externa já está associada a outro pagamento.'
                );
            }

            $evidence = [
                'source' =>
                    'backoffice_advance_missing_reference',

                'verified_by_user_id' =>
                    (string) $request->user()->id,

                'verified_at' =>
                    now()->toIso8601String(),

                'provider_payment_date' =>
                    $row['paymentDate'],

                'provider_entity' =>
                    $row['entity'],

                'order_id' =>
                    $current->number,

                'request_id' =>
                    $row['requestId'],

                'reference' =>
                    $row['reference'],

                'amount' =>
                    (string) $current->total,
            ];

            // Reconstruct only externally verified fields.
            // Never invent numeric entities or expiry dates.

            $payment = BillingPayment::create([
                'billing_charge_id' =>
                    $current->id,

                'provider' =>
                    'ifthenpay',

                'method' =>
                    BillingPayment::METHOD_MULTIBANCO,

                'status' =>
                    BillingPayment::STATUS_PENDING,

                'amount' =>
                    $current->total,

                'currency' =>
                    $current->currency,

                'external_id' =>
                    $row['requestId'],

                'provider_reference' =>
                    $current->number,

                'entity' =>
                    $entity,

                'reference' =>
                    $row['reference'],

                'expires_at' =>
                    null,

                'metadata' => [
                    'mock' => false,
                    'sandbox' => false,
                    'advance_recovery' => $evidence,
                ],
            ]);

            // Reuse the existing financial engine.
            // Any settlement failure rolls back reconstruction.

            $settled =
                app(\App\Services\Billing\BillingService::class)
                    ->confirmPaid(
                        $payment,
                        $evidence
                    );

            $current->refresh();

            $meta = $current->metadata;

            $meta['advance_issuance']['state'] =
                'recovered';

            $meta['advance_issuance']['recovered_at'] =
                now()->toIso8601String();

            $current->metadata = $meta;
            $current->save();

            return $settled;

        }, 1);

        return response()->json([
            'message' =>
                'Pagamento original recuperado e subscrição regularizada.',

            'data' => [
                'payment_id' =>
                    $settled->id,

                'financial_state_changed' =>
                    true,
            ],
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    private function advanceClosureKind(
        BillingCharge $charge
    ): ?string {
        if (
            !\App\Services\SaasAdvancePaymentService::isAdvance($charge) ||
            $charge->status !== BillingCharge::STATUS_PENDING ||
            $charge->paid_at ||
            !$charge->tenant_id ||
            data_get($charge->metadata, 'advance_closure')
        ) {
            return null;
        }

        $attempt = data_get(
            $charge->metadata,
            'advance_issuance',
            []
        );

        $payments = $charge->payments;

        // No provider request was claimed.

        if (
            $payments->isEmpty() &&
            data_get($attempt, 'state') === 'prepared' &&
            !data_get($attempt, 'started_at') &&
            preg_match(
                '/\A[a-f0-9]{64}\z/',
                (string) data_get($attempt, 'token_hash')
            )
        ) {
            return 'never_started';
        }

        $p = $payments->count() === 1
            ? $payments->first()
            : null;

        $key = trim((string) config(
            'billing.providers.ifthenpay.mb_key',
            ''
        ));

        if (
            !$p ||
            data_get($attempt, 'state') !== 'issued' ||
            data_get($attempt, 'sandbox') !== false ||
            $key === '' ||
            data_get($attempt, 'mb_key_hash') !==
                hash_hmac(
                    'sha256',
                    $key,
                    (string) config('app.key')
                ) ||
            $p->status !== BillingPayment::STATUS_PENDING ||
            $p->paid_at ||
            $p->provider !== 'ifthenpay' ||
            $p->method !== BillingPayment::METHOD_MULTIBANCO ||
            (bool) data_get($p->metadata, 'mock', false) ||
            (bool) data_get($p->metadata, 'sandbox', false) ||
            data_get($p->metadata, 'late_payment_review.state') ||
            !$p->expires_at ||
            $p->expires_at->gt(now()) ||
            $p->provider_reference !== $charge->number ||
            !filled($p->external_id) ||
            !preg_match(
                '/\A[0-9]{5}\z/',
                (string) $p->entity
            ) ||
            !preg_match(
                '/\A[0-9]{9}\z/',
                (string) $p->reference
            ) ||
            (string) $p->amount !== (string) $charge->total ||
            $p->currency !== $charge->currency
        ) {
            return null;
        }

        return 'provider_confirmed';
    }

    public function closeAdvance(
        Request $request,
        string $id
    ): JsonResponse {
        abort_unless(
            $request->user()?->isSuperAdmin(),
            403
        );

        $reject = static function (
            string $message
        ): never {
            throw ValidationException::withMessages([
                'payment' => $message,
            ]);
        };

        $input = $request->validate([
            'confirmation' => [
                'required',
                'string',
                'max:50',
            ],

            'notes' => [
                'required',
                'string',
                'min:15',
                'max:1000',
            ],

            'external_reference' => [
                'nullable',
                'string',
                'min:5',
                'max:150',
            ],

            'provider_confirmed' => [
                'sometimes',
                'boolean',
            ],
        ]);

        if (array_diff(
            array_keys($request->all()),
            array_keys($input)
        )) {
            $reject(
                'Existem parâmetros não permitidos.'
            );
        }

        $charge = $this->pendingAdvances()
            ->with('payments')
            ->findOrFail($id);

        $kind = $this->advanceClosureKind($charge);

        if (
            !$kind ||
            $input['confirmation'] !== $charge->number
        ) {
            $reject(
                'Cobrança não elegível ou confirmação incorreta.'
            );
        }

        $payment = $charge->payments->first();

        if ($kind === 'provider_confirmed') {

            // Expiry and an empty payment query alone
            // do not prove that a reference is unusable.

            if (
                ($input['provider_confirmed'] ?? false) !== true ||
                !filled($input['external_reference'] ?? null)
            ) {
                $reject(
                    'Exige confirmação externa de que a referência está definitivamente indisponível e não foi paga.'
                );
            }

            $key = trim((string) config(
                'billing.providers.ifthenpay.backoffice_key',
                ''
            ));

            if ($key === '') {
                throw ValidationException::withMessages([
                    'provider' =>
                        'Backoffice Key não configurada.',
                ]);
            }

            try {

                $response =
                    \Illuminate\Support\Facades\Http::acceptJson()
                        ->asJson()
                        ->timeout(15)
                        ->post(
                            (string) config(
                                'billing.providers.ifthenpay.reconciliation_url',
                                'https://api.ifthenpay.com/v2/payments/read'
                            ),
                            [
                                'boKey' => $key,
                                'orderId' => $charge->number,
                            ]
                        );

                $data = $response->json();

            } catch (\Throwable) {

                $reject(
                    'Consulta externa indisponível. Cobrança preservada.'
                );
            }

            if (
                !$response->successful() ||
                !is_array($data) ||
                (string) ($data['status'] ?? '') !== '200' ||
                ($data['payments'] ?? null) !== []
            ) {
                $reject(
                    'A consulta não confirma ausência de pagamentos. Cobrança preservada.'
                );
            }

        } elseif (
            !empty($input['provider_confirmed']) ||
            filled($input['external_reference'] ?? null)
        ) {
            $reject(
                'Tentativa não iniciada não exige confirmação externa.'
            );
        }

        DB::transaction(function () use (
            $charge,
            $payment,
            $kind,
            $input,
            $request,
            $reject
        ): void {

            // Lock order:
            // subscription -> charge -> payments.

            $subscription =
                \App\Models\SaasSubscription::query()
                    ->lockForUpdate()
                    ->find($charge->source_id);

            $current = BillingCharge::query()
                ->lockForUpdate()
                ->findOrFail($charge->id);

            $payments = $current->payments()
                ->lockForUpdate()
                ->get();

            $current->setRelation(
                'payments',
                $payments
            );

            if (
                !$subscription ||
                $subscription->tenant_id !== $current->tenant_id ||
                $current->getAttributes() !== $charge->getAttributes() ||
                $this->advanceClosureKind($current) !== $kind ||
                (
                    $payment &&
                    $payments->first()->getAttributes() !==
                        $payment->getAttributes()
                ) ||
                \App\Models\SaasCouponRedemption::query()
                    ->where('billing_charge_id', $current->id)
                    ->lockForUpdate()
                    ->first()
            ) {
                $reject(
                    'A situação foi alterada. Atualize a listagem.'
                );
            }

            $evidence = [
                'kind' =>
                    $kind,

                'closed_by_user_id' =>
                    (string) $request->user()->id,

                'closed_at' =>
                    now()->toIso8601String(),

                'notes' =>
                    $input['notes'],

                'external_reference' =>
                    $input['external_reference'] ?? null,

                'provider_confirmation_declared' =>
                    $kind === 'provider_confirmed',

                'payment_lookup_empty' =>
                    $kind === 'provider_confirmed',
            ];

            $meta = $current->metadata ?? [];

            $meta['advance_closure'] = $evidence;

            $meta['advance_issuance']['state'] =
                'closed';

            unset(
                $meta['advance_issuance']['token_hash']
            );

            $current->metadata = $meta;

            $current->status = $payment
                ? BillingCharge::STATUS_EXPIRED
                : BillingCharge::STATUS_CANCELED;

            if ($payment) {

                $locked = $payments->first();

                $paymentMeta = $locked->metadata ?? [];

                $paymentMeta['advance_closure'] =
                    $evidence;

                $locked->metadata = $paymentMeta;

                // Keep the complete reference identity.
                // Later callbacks enter late payment review.

                $locked->status =
                    BillingPayment::STATUS_EXPIRED;

                $locked->save();
            }

            $current->save();

        }, 1);

        return response()->json([
            'message' =>
                'Cobrança encerrada. Uma nova cotação pode ser solicitada se a subscrição for elegível.',

            'data' => [
                'closed' => true,
                'charge_id' => $charge->id,
            ],
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    private function advanceAmountCents(
        string $amount
    ): ?int {
        $amount = str_replace(',', '.', trim($amount));

        if (!preg_match(
            '/\A(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?\z/',
            $amount,
            $parts
        )) {
            return null;
        }

        return
            ((int) $parts[1] * 100) +
            (int) str_pad(
                $parts[2] ?? '',
                2,
                '0'
            );
    }

    public function verify(
        Request $request,
        string $id,
        \App\Services\Billing\IfthenpayLatePaymentService $service
    ): JsonResponse {
        abort_unless(
            $request->user()?->isSuperAdmin(),
            403
        );

        if ($request->all() !== []) {
            throw ValidationException::withMessages([
                'request' =>
                    'A verificação não aceita parâmetros financeiros.',
            ]);
        }

        $payment = BillingPayment::query()
            ->useWritePdo()
            ->with('charge')
            ->findOrFail($id);

        $this->assertEligible($payment);

        $charge = $payment->charge;

        if (
            data_get(
                $payment->metadata,
                'late_payment_review.state'
            ) !== 'reported'
        ) {
            throw ValidationException::withMessages([
                'payment' =>
                    'Este pagamento já não aguarda confirmação externa.',
            ]);
        }

        if (
            (bool) data_get(
                $payment->metadata,
                'mock',
                false
            ) ||
            (bool) data_get(
                $payment->metadata,
                'sandbox',
                false
            ) ||
            !filled($payment->reference) ||
            !filled($payment->external_id) ||
            !filled($payment->provider_reference) ||
            (float) $payment->amount <= 0 ||
            (
                data_get($charge->metadata, 'credit_settlement.kind')
                    !== 'partial_credit' &&
                (string) $payment->amount !== (string) $charge->total
            ) ||
            $payment->currency !== $charge->currency
        ) {
            throw ValidationException::withMessages([
                'payment' =>
                    'Pagamento simulado ou com dados incompatíveis.',
            ]);
        }

        $result = $service->reconcile(
            1,
            $payment->id,
            (string) $request->user()->id
        );

        $message = match (true) {
            $result['verified'] === 1 =>
                'Pagamento verificado pela Ifthenpay. Pode iniciar a análise.',

            $result['errors'] > 0 =>
                'Não foi possível confirmar o pagamento. Verifique a configuração e tente novamente.',

            $result['unconfirmed'] > 0 =>
                'Não foi encontrado um pagamento correspondente aos dados registados.',

            default =>
                'O registo foi atualizado entretanto. Consulte o estado atual.',
        };

        return response()->json([
            'message' => $message,
            'data' => $result,
        ])->header(
            'Cache-Control',
            'private, no-store'
        );
    }

    public function action(
        Request $request,
        string $id
    ): JsonResponse {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        if ($request->input('action') === 'cancel_refund') {
            return $this->cancelRefund($request, $id);
        }

        if (in_array(
            $request->input('action'),
            ['request_refund', 'confirm_refund'],
            true
        )) {
            return $this->refundAction($request, $id);
        }

        $data = $request->validate([
            'action' => [
                'required',
                Rule::in([
                    'start_review',
                    'record_resolution',
                ]),
            ],
            'notes' => [
                'required',
                'string',
                'min:20',
                'max:2000',
            ],
            'resolution_type' => [
                'required_if:action,record_resolution',
                'nullable',
                Rule::in([
                    'external_credit_declared',
                ]),
            ],
            'external_reference' => [
                'required_if:action,record_resolution',
                'nullable',
                'string',
                'max:120',
            ],
            'tenant_id' => ['prohibited'],
            'payment_status' => ['prohibited'],
            'subscription_status' => ['prohibited'],
            'amount' => ['prohibited'],
            'paid_at' => ['prohibited'],
        ]);

        $payment = DB::transaction(
            function () use (
                $id,
                $data,
                $request
            ): BillingPayment {
                [$payment, $charge] = \App\Services\Billing\BillingService::lockPaymentContext($id);

                $payment->setRelation(
                    'charge',
                    $charge
                );

                $this->assertEligible($payment);

                $metadata = $payment->metadata ?? [];
                $review = data_get(
                    $metadata,
                    'late_payment_review',
                    []
                );

                if (
                    data_get($review, 'refund_request') !== null ||
                    data_get($review, 'resolution') !== null
                ) {
                    $this->rejectRefund(
                        'Já existe um pedido ou resolução registada.'
                    );
                }

                $currentState = $review['state'] ?? null;

                if ($data['action'] === 'start_review') {
                    if (
                        $currentState !==
                        'verified_for_manual_review'
                    ) {
                        throw ValidationException::withMessages([
                            'action' =>
                                'Só é possível iniciar a análise após confirmação pela Ifthenpay.',
                        ]);
                    }

                    $nextState = 'under_review';
                } else {
                    if ($currentState !== 'under_review') {
                        throw ValidationException::withMessages([
                            'action' =>
                                'Inicie a análise antes de documentar a resolução.',
                        ]);
                    }

                    $nextState = 'resolution_recorded';
                }

                $events = $review['events'] ?? [];

                if (!is_array($events)) {
                    $events = [];
                }

                $event = [
                    'action' => $data['action'],
                    'from_state' => $currentState,
                    'to_state' => $nextState,
                    'at' => now()->toIso8601String(),
                    'by_user_id' =>
                        (string) $request->user()->id,
                    'notes' => $data['notes'],
                ];

                if ($data['action'] === 'record_resolution') {
                    $event['resolution_type'] =
                        $data['resolution_type'];

                    $event['external_reference'] =
                        $data['external_reference'];

                    $review['resolution'] = [
                        'type' => $data['resolution_type'],
                        'external_reference' =>
                            $data['external_reference'],
                        'notes' => $data['notes'],
                        'recorded_at' =>
                            now()->toIso8601String(),
                        'recorded_by_user_id' =>
                            (string) $request->user()->id,
                        'externally_declared' => true,
                    ];
                }

                $events[] = $event;

                $review['state'] = $nextState;
                $review['events'] = $events;
                $review['updated_at'] =
                    now()->toIso8601String();

                $metadata['late_payment_review'] = $review;

                $payment->metadata = $metadata;
                $payment->save();

                return $payment->load('charge.tenant');
            }
        );

        return response()->json([
            'message' =>
                'Registo administrativo atualizado. Nenhum pagamento ou acesso foi alterado.',
            'data' => $this->serialize($payment),
        ]);
    }

    private function refundAction(
        Request $request,
        string $id
    ): JsonResponse {
        $confirm = $request->input('action') === 'confirm_refund';

        $rules = [
            'action' => [
                'required',
                Rule::in(['request_refund', 'confirm_refund']),
            ],
            'confirmation' => ['required', 'string', 'max:50'],
            'notes' => ['required', 'string', 'min:20', 'max:2000'],
        ];

        if ($confirm) {
            $rules += [
                'refund_request_id' => ['required', 'uuid'],
                'refund_amount_cents' => [
                    'required', 'integer', 'min:1', 'max:999999999999',
                ],
                'external_reference' => [
                    'required', 'string',
                    'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]{4,119}\z/',
                ],
                'refund_date' => ['required', 'date_format:Y-m-d'],
                'refund_executed' => ['required', 'boolean'],
            ];
        }

        if (array_diff(
            array_keys($request->all()),
            array_keys($rules)
        )) {
            $this->rejectRefund('Parâmetros não permitidos.');
        }

        $input = $request->validate($rules);
        $input['notes'] = trim($input['notes']);

        if (
            mb_strlen($input['notes']) < 20 ||
            ($confirm && (
                $input['refund_executed'] !== true ||
                !is_int($input['refund_amount_cents'])
            ))
        ) {
            $this->rejectRefund('Confirmação documental inválida.');
        }

        $this->ensureRefundReferenceGuard();

        $actor = (string) $request->user()->id;
        $state = $confirm ? 'refund_requested' : 'under_review';

        $evidence = null;
        $snapshot = null;

        if (!$confirm) {

            // Validate before the read-only provider request.
            // Never hold database locks during HTTP.

            [$p, $c, $identity] = DB::transaction(
                fn () => $this->refundContext(
                    $id,
                    $state,
                    $input['confirmation']
                ),
                1
            );

            $snapshot = [
                $p->getAttributes(),
                $c->getAttributes(),
            ];

            $evidence = $this->readRefundReceipt(
                $p,
                $c,
                $identity
            );
        }

        $payment = DB::transaction(function () use (
            $id,
            $state,
            $input,
            $actor,
            $confirm,
            $snapshot,
            $evidence
        ) {

            [$p, $c, $identity] = $this->refundContext(
                $id,
                $state,
                $input['confirmation']
            );

            $meta = $p->metadata;
            $review = $meta['late_payment_review'];
            $events = $review['events'] ?? [];

            if (!is_array($events) || !array_is_list($events)) {
                $this->rejectRefund('Histórico incompatível.');
            }

            $now = now();

            $next = $confirm
                ? 'resolution_recorded'
                : 'refund_requested';

            $event = [
                'action' => $input['action'],
                'from_state' => $state,
                'to_state' => $next,
                'at' => $now->toIso8601String(),
                'by_user_id' => $actor,
                'notes' => $input['notes'],
            ];

            if (!$confirm) {

                if (
                    $snapshot !== [
                        $p->getAttributes(),
                        $c->getAttributes(),
                    ] ||
                    data_get($review, 'refund_request') !== null ||
                    $evidence['account_hash'] !==
                        $this->refundAccountHash()
                ) {
                    $this->rejectRefund(
                        'A situação ou a conta externa foi alterada.'
                    );
                }

                $review['refund_request'] = [
                    'id' => (string) \Illuminate\Support\Str::uuid(),
                    'amount_cents' => $identity['amount_cents'],
                    'currency' => 'EUR',
                    'identity' => $identity,
                    'receipt_evidence' => $evidence,
                    'requested_at' => $now->toIso8601String(),
                    'requested_date' => $now->copy()
                        ->setTimezone('Europe/Lisbon')
                        ->toDateString(),
                    'requested_by_user_id' => $actor,
                    'notes' => $input['notes'],
                ];

            } else {

                $refund = $review['refund_request'] ?? null;

                $today = $now->copy()
                    ->setTimezone('Europe/Lisbon')
                    ->toDateString();

                $storedDate = data_get(
                    $refund,
                    'requested_date'
                );

                $reference = strtoupper(
                    $input['external_reference']
                );

                $storedIdentity = data_get(
                    $refund,
                    'identity'
                );

                if (is_array($storedIdentity)) {
                    ksort($storedIdentity);
                }

                ksort($identity);

                if (
                    !is_array($refund) ||
                    ($refund['id'] ?? null) !==
                        $input['refund_request_id'] ||
                    ($refund['amount_cents'] ?? null) !==
                        $identity['amount_cents'] ||
                    $input['refund_amount_cents'] !==
                        $identity['amount_cents'] ||
                    ($refund['currency'] ?? null) !== 'EUR' ||
                    $storedIdentity !== $identity ||
                    data_get($refund, 'receipt_evidence.source') !==
                        'ifthenpay_payments_read' ||
                    !is_string($storedDate) ||
                    !preg_match(
                        '/\A\d{4}-\d{2}-\d{2}\z/',
                        $storedDate
                    ) ||
                    $input['refund_date'] < $storedDate ||
                    $input['refund_date'] > $today ||
                    BillingPayment::query()
                        ->useWritePdo()
                        ->where('id', '<>', $p->id)
                        ->whereRaw(
                            $this->refundReferenceExpression().' = ?',
                            [$reference]
                        )
                        ->exists()
                ) {
                    $this->rejectRefund(
                        'Pedido, montante, data ou referência de reembolso incompatível.'
                    );
                }

                $review['resolution'] = [
                    'type' =>
                        'external_refund_execution_declared',

                    'refund_request_id' => $refund['id'],
                    'amount_cents' => $identity['amount_cents'],
                    'currency' => 'EUR',
                    'external_reference' => $reference,
                    'refund_date' => $input['refund_date'],
                    'notes' => $input['notes'],
                    'recorded_at' => $now->toIso8601String(),
                    'recorded_by_user_id' => $actor,

                    // This is an administrative declaration.
                    // It is not a provider-confirmed refund.

                    'externally_declared' => true,
                    'provider_refund_verified' => false,
                ];

                $event['resolution_type'] =
                    $review['resolution']['type'];

                $event['external_reference'] = $reference;
            }

            $event['refund_request_id'] =
                $review['refund_request']['id'];

            $event['amount_cents'] =
                $identity['amount_cents'];

            $events[] = $event;

            $review['events'] = $events;
            $review['state'] = $next;
            $review['updated_at'] = $now->toIso8601String();

            $meta['late_payment_review'] = $review;

            // Do not change payment status, charge status,
            // paid_at, subscriptions, grants or allocations.

            $p->metadata = $meta;
            try {

                $p->save();

            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {

                if (
                    !$confirm ||
                    !str_contains(
                        $e->getMessage(),
                        'bp_refund_receipt_uq'
                    )
                ) {
                    throw $e;
                }

                $this->rejectRefund(
                    'Identificador de devolução já utilizado.'
                );
            }

            return $p->load('charge.tenant');

        }, 1);

        return response()->json([
            'message' => $confirm
                ? 'Execução do reembolso declarada administrativamente. Sem transferência pelo FrotaPro.'
                : 'Pedido de reembolso registado. Nenhuma devolução efetuada pelo FrotaPro.',

            'data' => $this->serialize($payment),

        ])->header('Cache-Control', 'private, no-store');
    }

    private function refundReferenceExpression(): string
    {
        $path = "JSON_EXTRACT(metadata, '$.late_payment_review.resolution.external_reference')";

        return DB::connection()->getDriverName() === 'sqlite'
            ? "UPPER(TRIM({$path}))"
            : "UPPER(TRIM(JSON_UNQUOTE({$path})))";
    }

    private function ensureRefundReferenceGuard(): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $valid = false;

        if ($driver === 'sqlite') {

            $type = "JSON_EXTRACT(metadata, '$.late_payment_review.resolution.type')";

            $expression = "CASE WHEN {$type} = 'external_refund_execution_declared' THEN ".
                $this->refundReferenceExpression().
                " ELSE NULL END";

            $index = $connection->selectOne(
                "SELECT sql FROM sqlite_master
                 WHERE type = 'index'
                 AND tbl_name = 'billing_payments'
                 AND name = ?",
                ['bp_refund_receipt_uq'],
                false
            );

            $valid = ($index->sql ?? null) ===
                'CREATE UNIQUE INDEX bp_refund_receipt_uq ON billing_payments ('.
                $expression.')';

        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {

            $schema = $connection->getSchemaBuilder();

            $valid =
                $schema->hasColumn(
                    'billing_payments',
                    'refund_reference_key'
                ) &&

                collect(
                    $schema->getIndexes('billing_payments')
                )->contains(fn ($index) =>
                    $index['name'] === 'bp_refund_receipt_uq' &&
                    $index['unique'] &&
                    $index['columns'] === ['refund_reference_key']
                );
        }

        abort_unless(
            $valid,
            503,
            'Proteção de unicidade dos reembolsos indisponível.'
        );
    }

    private function cancelRefund(
        Request $request,
        string $id
    ): JsonResponse {
        $rules = [
            'action' => [
                'required',
                Rule::in(['cancel_refund']),
            ],
            'confirmation' => ['required', 'string', 'max:50'],
            'notes' => ['required', 'string', 'min:20', 'max:2000'],
            'refund_request_id' => ['required', 'uuid'],
            'no_transfer_started' => ['required', 'boolean'],
        ];

        if (array_diff(
            array_keys($request->all()),
            array_keys($rules)
        )) {
            $this->rejectRefund('Parâmetros não permitidos.');
        }

        $input = $request->validate($rules);
        $notes = trim($input['notes']);

        if (
            $input['no_transfer_started'] !== true ||
            mb_strlen($notes) < 20
        ) {
            $this->rejectRefund(
                'Confirme que nenhuma devolução foi iniciada ou executada.'
            );
        }

        $payment = DB::transaction(function () use (
            $id,
            $input,
            $notes,
            $request
        ) {
            [$p, $c, $identity] = $this->refundContext(
                $id,
                'refund_requested',
                $input['confirmation']
            );

            $meta = $p->metadata;
            $review = $meta['late_payment_review'];
            $refund = $review['refund_request'] ?? null;

            $storedIdentity = data_get($refund, 'identity');

            if (is_array($storedIdentity)) {
                ksort($storedIdentity);
            }

            ksort($identity);

            $events = $review['events'] ?? [];
            $archive = $review['cancelled_refund_requests'] ?? [];

            if (
                !is_array($refund) ||

                ($refund['id'] ?? null) !==
                    $input['refund_request_id'] ||

                ($refund['amount_cents'] ?? null) !==
                    $identity['amount_cents'] ||

                ($refund['currency'] ?? null) !== 'EUR' ||

                $storedIdentity !== $identity ||

                data_get($refund, 'receipt_evidence.source') !==
                    'ifthenpay_payments_read' ||

                !is_array($events) ||
                !array_is_list($events) ||

                !is_array($archive) ||
                !array_is_list($archive) ||

                collect($archive)->contains(
                    fn ($item) =>
                        data_get($item, 'id') === $refund['id']
                )
            ) {
                $this->rejectRefund(
                    'Pedido de reembolso incompatível.'
                );
            }

            $at = now()->toIso8601String();
            $actor = (string) $request->user()->id;

            // Preserve the original request and receipt evidence.
            // Cancellation is an administrative declaration.

            $refund['cancellation'] = [
                'at' => $at,
                'by_user_id' => $actor,
                'notes' => $notes,
                'no_transfer_started_declared' => true,
                'provider_refund_verified' => false,
            ];

            $archive[] = $refund;

            $events[] = [
                'action' => 'cancel_refund',
                'from_state' => 'refund_requested',
                'to_state' => 'under_review',
                'at' => $at,
                'by_user_id' => $actor,
                'notes' => $notes,
                'refund_request_id' => $refund['id'],
                'amount_cents' => $identity['amount_cents'],
                'no_transfer_started_declared' => true,
            ];

            unset($review['refund_request']);

            $review['cancelled_refund_requests'] = $archive;
            $review['events'] = $events;
            $review['state'] = 'under_review';
            $review['updated_at'] = $at;

            $meta['late_payment_review'] = $review;

            // No payment, charge, subscription or credit changes.

            $p->metadata = $meta;
            $p->save();

            return $p->load('charge.tenant');

        }, 1);

        return response()->json([
            'message' =>
                'Pedido cancelado por declaração administrativa. A análise foi reaberta.',

            'data' => $this->serialize($payment),

        ])->header('Cache-Control', 'private, no-store');
    }

    private function refundContext(
        string $id,
        string $state,
        string $confirmation
    ): array {
        // Preserve the established lock order:
        // subscription -> charge -> payment.

        [$p, $c] =
            \App\Services\Billing\BillingService::lockPaymentContext(
                $id,
                true
            );

        $this->assertEligible($p);

        $cents = $this->advanceAmountCents(
            (string) $p->amount
        );

        $review = data_get(
            $p->metadata,
            'late_payment_review'
        );

        $key = hash(
            'sha256',
            'ifthenpay:'.strtolower((string) $p->external_id)
        );

        if (
            !$c->tenant_id ||
            $c->number !== $confirmation ||
            $p->paid_at ||
            $c->paid_at ||
            $p->currency !== 'EUR' ||
            $c->currency !== 'EUR' ||
            $cents === null ||
            $cents <= 0 ||
            data_get($p->metadata, 'mock') !== false ||
            data_get($p->metadata, 'sandbox') !== false ||

            !preg_match(
                '/\A[A-Za-z0-9_-]{1,255}\z/',
                (string) $p->external_id
            ) ||

            !preg_match(
                '/\A[A-Za-z0-9-]{1,25}\z/',
                (string) $p->provider_reference
            ) ||

            !preg_match(
                '/\A[0-9]{5}\z/',
                (string) $p->entity
            ) ||

            !preg_match(
                '/\A[0-9]{9}\z/',
                (string) $p->reference
            ) ||

            data_get($p->metadata, 'order_id') !==
                $p->provider_reference ||

            data_get($p->metadata, 'request_id') !==
                $p->external_id ||

            !is_array($review) ||
            ($review['state'] ?? null) !== $state ||
            ($review['resolution'] ?? null) !== null ||

            ($review['verification_source'] ?? null) !==
                'ifthenpay_payments_read' ||

            !filled($review['verified_at'] ?? null) ||

            !\App\Models\SaasSubscription::query()
                ->whereKey($c->source_id)
                ->where('tenant_id', $c->tenant_id)
                ->lockForUpdate()
                ->first() ||

            $c->payments()
                ->lockForUpdate()
                ->get()
                ->count() !== 1 ||

            !\Illuminate\Support\Facades\Schema::hasTable(
                'saas_credit_grants'
            ) ||

            !\Illuminate\Support\Facades\Schema::hasTable(
                'saas_credit_allocations'
            )
        ) {
            $this->rejectRefund(
                'Pagamento não elegível para reembolso documentado.'
            );
        }

        if (
            BillingPayment::query()
                ->where('provider', 'ifthenpay')
                ->where('id', '<>', $p->id)
                ->where(fn ($q) => $q
                    ->where('external_id', $p->external_id)
                    ->orWhere(
                        'provider_reference',
                        $p->provider_reference
                    )
                )
                ->lockForUpdate()
                ->first() ||

            DB::table('saas_credit_grants')
                ->where('billing_payment_id', $p->id)
                ->orWhere('billing_charge_id', $c->id)
                ->orWhere('provider_request_key', $key)
                ->lockForUpdate()
                ->first()
        ) {
            $this->rejectRefund(
                'Identidade duplicada ou crédito já atribuído.'
            );
        }

        $allocations = DB::table('saas_credit_allocations')
            ->where('billing_charge_id', $c->id)
            ->lockForUpdate()
            ->get();

        if (
            data_get(
                $c->metadata,
                'credit_settlement.kind'
            ) === 'partial_credit'
        ) {

            \App\Services\Billing\IfthenpayReconciliationService::assertClosedMixed(
                $p,
                $c
            );

            if (
                $allocations->isEmpty() ||

                !$allocations->every(fn ($a) =>
                    $a->tenant_id === $c->tenant_id &&
                    $a->state === 'released' &&
                    $a->released_at !== null &&
                    $a->consumed_at === null &&
                    (int) $a->amount_cents > 0
                ) ||

                (int) $allocations->sum('amount_cents') !==
                    data_get(
                        $c->metadata,
                        'credit_settlement.amount_cents'
                    )
            ) {
                $this->rejectRefund(
                    'Reserva mista original incompatível.'
                );
            }

        } elseif (
            $allocations->isNotEmpty() ||

            data_get($c->metadata, 'credit_settlement') !== null ||

            data_get($c->metadata, 'credit_issuance') !== null ||

            data_get($p->metadata, 'payment_kind') ===
                'partial_credit_external' ||

            (string) $p->amount !== (string) $c->total
        ) {
            $this->rejectRefund(
                'Composição monetária incompatível.'
            );
        }

        return [
            $p,
            $c,
            [
                'payment_id' => $p->id,
                'charge_id' => $c->id,
                'tenant_id' => $c->tenant_id,
                'source_id' => $c->source_id,
                'order_id' => $p->provider_reference,
                'request_id' => $p->external_id,
                'entity' => $p->entity,
                'reference' => $p->reference,
                'amount_cents' => $cents,
                'currency' => 'EUR',
            ],
        ];
    }

    private function refundAccountHash(): string
    {
        $mb = trim((string) config(
            'billing.providers.ifthenpay.mb_key',
            ''
        ));

        $appKey = (string) config('app.key');

        if (
            $mb === '' ||
            $appKey === '' ||
            !config('billing.providers.ifthenpay.enabled') ||
            config(
                'billing.providers.ifthenpay.sandbox',
                true
            ) !== false
        ) {
            $this->rejectRefund(
                'Conta Multibanco indisponível.'
            );
        }

        return hash_hmac('sha256', $mb, $appKey);
    }

    private function readRefundReceipt(
        BillingPayment $p,
        BillingCharge $c,
        array $identity
    ): array {
        $hash = $this->refundAccountHash();

        $mb = trim((string) config(
            'billing.providers.ifthenpay.mb_key',
            ''
        ));

        $bo = trim((string) config(
            'billing.providers.ifthenpay.backoffice_key',
            ''
        ));

        $originalHash = data_get(
            $c->metadata,
            'credit_issuance.mb_key_hash'
        ) ?? data_get(
            $c->metadata,
            'advance_issuance.mb_key_hash'
        );

        if (
            $bo === '' ||
            ($originalHash !== null && $originalHash !== $hash)
        ) {
            $this->rejectRefund(
                'Conta de origem incompatível.'
            );
        }

        try {

            // Query incoming payments only.
            // Never invoke a refund or transfer endpoint.

            $response =
                \Illuminate\Support\Facades\Http::acceptJson()
                    ->asJson()
                    ->timeout(15)
                    ->post(
                        (string) config(
                            'billing.providers.ifthenpay.reconciliation_url',
                            'https://api.ifthenpay.com/v2/payments/read'
                        ),
                        [
                            'boKey' => $bo,
                            'orderId' => $p->provider_reference,
                        ]
                    );

            $body = $response->json();

        } catch (\Throwable) {

            $this->rejectRefund(
                'Consulta externa indisponível.'
            );
        }

        if (
            !$response->successful() ||
            !is_array($body) ||
            (string) ($body['status'] ?? '') !== '200' ||
            !is_array($body['payments'] ?? null) ||
            count($body['payments']) !== 1
        ) {
            $this->rejectRefund(
                'Não existe um único pagamento externo confirmado.'
            );
        }

        $r = array_values($body['payments'])[0];

        if (!is_array($r)) {
            $this->rejectRefund('Registo externo inválido.');
        }

        $raw = $r['amount'] ?? null;
        $date = $r['paymentDate'] ?? null;

        if (
            !is_string($r['subEntity'] ?? null) ||

            !hash_equals($mb, $r['subEntity']) ||

            ($r['orderId'] ?? null) !==
                $identity['order_id'] ||

            ($r['requestId'] ?? null) !==
                $identity['request_id'] ||

            ($r['reference'] ?? null) !==
                $identity['reference'] ||

            !in_array(
                $r['entity'] ?? null,
                ['MB', $identity['entity']],
                true
            ) ||

            (
                array_key_exists('currency', $r) &&
                $r['currency'] !== 'EUR'
            ) ||

            (
                !is_string($raw) &&
                !is_int($raw) &&
                !is_float($raw)
            ) ||

            $this->advanceAmountCents((string) $raw) !==
                $identity['amount_cents'] ||

            !is_string($date) ||

            !preg_match(
                '/\A\d{2}-\d{2}-\d{4} \d{2}:\d{2}:\d{2}\z/',
                $date
            )
        ) {
            $this->rejectRefund(
                'Identidade, montante ou data externa incompatível.'
            );
        }

        foreach (['status', 'paymentStatus'] as $field) {

            if (
                array_key_exists($field, $r) &&
                (
                    !is_string($r[$field]) ||
                    !in_array(
                        strtolower(trim($r[$field])),
                        [
                            'paid',
                            'completed',
                            'confirmed',
                            'settled',
                            'success',
                        ],
                        true
                    )
                )
            ) {
                $this->rejectRefund(
                    'Pagamento externo não concluído.'
                );
            }
        }

        $at = \DateTimeImmutable::createFromFormat(
            '!d-m-Y H:i:s',
            $date,
            new \DateTimeZone('Europe/Lisbon')
        );

        if (
            !$at ||
            $at->format('d-m-Y H:i:s') !== $date ||
            !$p->created_at ||
            $at->getTimestamp() < $p->created_at->timestamp ||
            $at->getTimestamp() > now()->timestamp
        ) {
            $this->rejectRefund(
                'Data do pagamento fora do intervalo permitido.'
            );
        }

        // Persist only necessary evidence, never credentials.

        return [
            'source' => 'ifthenpay_payments_read',
            'account_hash' => $hash,
            'checked_at' => now()->toIso8601String(),
            'payment_datetime' => $date,
            'provider_entity' => $r['entity'],
            'amount_cents' => $identity['amount_cents'],
        ];
    }

    private function rejectRefund(string $message): never
    {
        throw ValidationException::withMessages([
            'refund' => $message,
        ]);
    }

    private function assertEligible(
        BillingPayment $payment
    ): void {
        $charge = $payment->charge;

        abort_unless(
            $charge &&
            $payment->provider === 'ifthenpay' &&
            $payment->method ===
                BillingPayment::METHOD_MULTIBANCO &&
            $payment->status ===
                BillingPayment::STATUS_EXPIRED &&
            $charge->status ===
                BillingCharge::STATUS_EXPIRED &&
            $charge->source_type ===
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION &&
            in_array(
                data_get(
                    $payment->metadata,
                    'late_payment_review.state'
                ),
                self::STATES,
                true
            ),
            404
        );
    }

    private function serialize(
        BillingPayment $payment
    ): array {
        $charge = $payment->charge;

        return [
            'id' => $payment->id,
            'provider' => $payment->provider,
            'payment_status' => $payment->status,

            'credit_grant_eligible' =>
                app(\App\Services\Billing\SaasCreditGrantService::class)
                    ->canGrant($payment, $charge),
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'reference' => $payment->reference,
            'entity' => $payment->entity,
            'external_id' => $payment->external_id,
            'provider_reference' =>
                $payment->provider_reference,
            'expires_at' => $payment->expires_at,
            'tenant' => $charge?->tenant ? [
                'id' => $charge->tenant->id,
                'nome' => $charge->tenant->nome,
                'nif' => $charge->tenant->nif,
            ] : null,
            'charge' => $charge ? [
                'id' => $charge->id,
                'number' => $charge->number,
                'status' => $charge->status,
                'source_id' => $charge->source_id,

                'advance_payment' =>
                    data_get(
                        $charge->metadata,
                        'advance_payment'
                    ) === true,

                'period_start' =>
                    $charge->period_start?->toIso8601String(),

                'period_end' =>
                    $charge->period_end?->toIso8601String(),
            ] : null,
            'review' => data_get(
                $payment->metadata,
                'late_payment_review',
                []
            ),
        ];
    }
}
