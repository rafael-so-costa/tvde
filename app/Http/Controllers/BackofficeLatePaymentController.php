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
        'resolution_recorded',
    ];

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'state' => [
                'nullable',
                Rule::in(self::STATES),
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

    public function action(
        Request $request,
        string $id
    ): JsonResponse {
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
                    'external_refund_declared',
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
                $payment = BillingPayment::query()
                    ->lockForUpdate()
                    ->findOrFail($id);

                $charge = BillingCharge::query()
                    ->lockForUpdate()
                    ->findOrFail(
                        $payment->billing_charge_id
                    );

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
            ] : null,
            'review' => data_get(
                $payment->metadata,
                'late_payment_review',
                []
            ),
        ];
    }
}