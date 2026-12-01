<?php

namespace App\Http\Controllers;

use App\Models\BillingCharge;
use App\Models\BillingPayment;
use App\Models\SaasSubscription;
use App\Services\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class TenantSubscriptionDocumentsController extends Controller
{
    private const EXPORT_LIMIT = 5000;

    private function authorizedTenant(
        Request $request,
        TenantContext $context
    ): string {
        $tenantId = $context->id();
        $user = $request->user();

        abort_unless($tenantId && $user && (
            $user->isSuperAdmin() ||
            $user->hasRole('admin_empresa', $tenantId)
        ), 403);

        $input = $request->validate([
            'expected_tenant' => ['required', 'uuid'],
            'tenant_id' => ['prohibited'],
            'subscription_id' => ['prohibited'],
        ]);

        abort_unless(
            $input['expected_tenant'] === $tenantId,
            403
        );

        return $tenantId;
    }

    private function charges(string $tenantId): Builder
    {
        return BillingCharge::query()->useWritePdo()
            ->where('tenant_id', $tenantId)
            ->where(
                'source_type',
                BillingCharge::SOURCE_SAAS_SUBSCRIPTION
            )
            ->whereIn(
                'source_id',
                SaasSubscription::query()
                    ->where('tenant_id', $tenantId)
                    ->select('id')
            );
    }

    public static function receiptPayment(
        BillingCharge $charge
    ): ?BillingPayment {
        if ($charge->status !== BillingCharge::STATUS_PAID || !$charge->paid_at) {
            return null;
        }

        $paid = $charge->payments->where('status', BillingPayment::STATUS_PAID);
        $p = $paid->count() === 1 ? $paid->first() : null;

        if (!$p || !$p->paid_at || $p->billing_charge_id !== $charge->id ||
            $p->currency !== $charge->currency ||
            (bool) data_get($p->metadata, 'mock', false) ||
            (bool) data_get($p->metadata, 'sandbox', false) ||
            $charge->payments->contains('status', BillingPayment::STATUS_PENDING) ||
            filled(data_get($p->metadata, 'late_payment_review.state'))) {
            return null;
        }

        $kind = data_get($charge->metadata, 'settlement_kind');
        $credit = data_get($charge->metadata, 'credit_settlement');
        $total = self::cents((string) $charge->total);

        if ($total === null) {
            return null;
        }

        // No fallback to a conventional receipt for a malformed credit record.
        if ($credit !== null || data_get($charge->metadata, 'credit_issuance') !== null ||
            in_array($kind, ['full_credit', 'partial_credit'], true) ||
            $p->provider === 'internal_credit' || $p->method === 'credit' ||
            data_get($p->metadata, 'settlement_kind') === 'full_credit' ||
            data_get($p->metadata, 'payment_kind') === 'partial_credit_external') {
            return self::validCreditReceipt($charge, $p, $kind, $total) ? $p : null;
        }

        if ((string) $p->amount !== (string) $charge->total) {
            return null;
        }

        $free = $p->provider === 'internal_coupon' && $p->method === 'coupon' &&
            $total === 0 && $kind === 'free_coupon' &&
            data_get($p->metadata, 'settlement_kind') === 'free_coupon';

        $monetary = $p->provider === 'ifthenpay' &&
            $p->method === BillingPayment::METHOD_MULTIBANCO && $total > 0 &&
            $kind !== 'free_coupon' &&
            data_get($p->metadata, 'settlement_kind') !== 'free_coupon';

        return $free || $monetary ? $p : null;
    }

    private static function validCreditReceipt(
        BillingCharge $c, BillingPayment $p, mixed $kind, int $total
    ): bool {
        $credit = data_get($c->metadata, 'credit_settlement.amount_cents');
        if (!in_array($kind, ['full_credit', 'partial_credit'], true) ||
            !$c->tenant_id || $c->source_type !== BillingCharge::SOURCE_SAAS_SUBSCRIPTION ||
            $c->currency !== 'EUR' || $total <= 0 ||
            (string) $c->subtotal !== (string) $c->total || (string) $c->discount !== '0.00' ||
            data_get($c->metadata, 'renewal') !== true ||
            data_get($c->metadata, 'credit_settlement.version') !== 1 ||
            !is_int($credit) || $credit <= 0 || $credit > $total ||
            $c->payments->count() !== 1 || !$p->paid_at->equalTo($c->paid_at) ||
            !$c->period_start || !$c->period_end || !$c->period_end->gt($c->period_start) ||
            data_get($p->metadata, 'mock') !== false ||
            data_get($p->metadata, 'sandbox') !== false) {
            return false;
        }

        if ($kind === 'full_credit') {
            if ($credit !== $total || $p->provider !== 'internal_credit' ||
                $p->method !== 'credit' || (string) $p->amount !== (string) $c->total ||
                data_get($p->metadata, 'settlement_kind') !== 'full_credit' ||
                data_get($p->metadata, 'credit_amount_cents') !== $credit ||
                data_get($c->metadata, 'credit_issuance') !== null ||
                $p->entity !== null || $p->reference !== null || $p->external_id !== null ||
                $p->provider_reference !== null || $p->expires_at !== null) {
                return false;
            }
        } else {
            $external = data_get($c->metadata, 'credit_settlement.external_cents');
            if ($credit >= $total || $external !== $total - $credit ||
                data_get($c->metadata, 'credit_settlement.total_cents') !== $total ||
                data_get($c->metadata, 'credit_settlement.kind') !== 'partial_credit' ||
                data_get($c->metadata, 'credit_issuance.state') !== 'settled' ||
                $p->provider !== 'ifthenpay' || $p->method !== BillingPayment::METHOD_MULTIBANCO ||
                self::cents((string) $p->amount) !== $external ||
                $p->provider_reference !== $c->number || !filled($p->external_id) ||
                !preg_match('/\A[0-9]{9}\z/', (string) $p->reference) ||
                ($p->entity !== null && !preg_match('/\A[0-9]{5}\z/', (string) $p->entity)) ||
                data_get($p->metadata, 'payment_kind') !== 'partial_credit_external' ||
                data_get($p->metadata, 'order_id') !== $p->provider_reference ||
                data_get($p->metadata, 'request_id') !== $p->external_id ||
                !self::validMixedEvidence($p, $external)) {
                return false;
            }
        }

        // Historical evidence is independent of the current spending flags.
        // Only credit records require the optional ledger tables.
        if (!\Illuminate\Support\Facades\Schema::hasTable('saas_credit_allocations') ||
            !\Illuminate\Support\Facades\Schema::hasTable('saas_credit_grants')) {
            return false;
        }

        $rows = \Illuminate\Support\Facades\DB::table('saas_credit_allocations as a')
            ->useWritePdo()
            ->leftJoin('saas_credit_grants as g', 'g.id', '=', 'a.credit_grant_id')
            ->where('a.billing_charge_id', $c->id)
            ->get(['a.tenant_id', 'a.amount_cents', 'a.state', 'a.reserved_at',
                'a.consumed_at', 'a.released_at', 'g.tenant_id as grant_tenant',
                'g.currency as grant_currency', 'g.amount_cents as grant_amount']);

        $sum = 0;
        foreach ($rows as $row) {
            $value = (string) $row->amount_cents;
            if ($row->tenant_id !== $c->tenant_id || $row->grant_tenant !== $c->tenant_id ||
                $row->grant_currency !== 'EUR' || $row->state !== 'consumed' ||
                !$row->reserved_at || !$row->consumed_at || $row->released_at !== null ||
                !preg_match('/\A[1-9][0-9]{0,11}\z/', $value) ||
                !preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $row->grant_amount) ||
                (int) $value > (int) $row->grant_amount || (int) $value > $credit - $sum) {
                return false;
            }

            // Compare database timestamps in the same storage timezone as the charge.
            if ((string) $row->consumed_at !== (string) $c->getRawOriginal('paid_at')) {
                return false;
            }
            $sum += (int) $value;
        }

        return $rows->isNotEmpty() && $sum === $credit;
    }

    private static function validMixedEvidence(BillingPayment $p, int $external): bool
    {
        foreach (['ifthenpay_callback', 'ifthenpay_reconciliation'] as $source) {
            $e = data_get($p->metadata, $source);
            if (!is_array($e) || ($e['source'] ?? null) !== $source ||
                ($e['order_id'] ?? null) !== $p->provider_reference ||
                ($e['request_id'] ?? null) !== $p->external_id ||
                ($e['reference'] ?? null) !== $p->reference ||
                !is_string($e['amount'] ?? null) ||
                !preg_match('/\A(0|[1-9][0-9]{0,9})(?:[.,]([0-9]{1,2}))?\z/', $e['amount'], $m) ||
                (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0') !== $external ||
                !filled($e['payment_datetime'] ?? null) || !array_key_exists('entity', $e)) {
                continue;
            }

            if ($p->entity !== null && $e['entity'] === $p->entity) {
                return true;
            }

            if ($p->entity === null && $source === 'ifthenpay_reconciliation' &&
                $e['entity'] === null && ($e['provider_entity'] ?? null) === 'MB' &&
                data_get($p->metadata, 'mixed_recovery.source') === 'backoffice_mixed_missing_reference' &&
                data_get($p->metadata, 'mixed_recovery.provider_entity') === 'MB' &&
                filled(data_get($p->metadata, 'mixed_recovery.verified_by_user_id'))) {
                return true;
            }
        }

        return false;
    }

    public static function settlement(BillingCharge $charge): ?array
    {
        $p = self::receiptPayment($charge);
        return $p ? self::breakdown($charge, $p) : null;
    }

    private static function breakdown(BillingCharge $c, BillingPayment $p): array
    {
        $kind = match (true) {
            $p->provider === 'internal_coupon' => 'free_coupon',
            $p->provider === 'internal_credit' => 'full_credit',
            data_get($c->metadata, 'settlement_kind') === 'partial_credit' => 'partial_credit',
            default => 'monetary',
        };

        return [
            'kind' => $kind,
            'credit_cents' => in_array($kind, ['full_credit', 'partial_credit'], true)
                ? data_get($c->metadata, 'credit_settlement.amount_cents') : 0,
            'external_cents' => in_array($kind, ['monetary', 'partial_credit'], true)
                ? self::cents((string) $p->amount) : 0,
        ];
    }

    private static function cents(string $value): ?int
    {
        return preg_match('/\A(0|[1-9][0-9]{0,9})\.([0-9]{2})\z/', $value, $m)
            ? (int) $m[1] * 100 + (int) $m[2] : null;
    }

    public static function decimalCents(int $value): string
    {
        return intdiv($value, 100).'.'.str_pad((string) ($value % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function settlementLabel(string $kind): string
    {
        return match ($kind) {
            'free_coupon' => 'Cupão integral',
            'full_credit' => 'Crédito comercial integral',
            'partial_credit' => 'Crédito comercial + Multibanco',
            default => 'Multibanco',
        };
    }

    public function statement(
        Request $request,
        TenantContext $context
    ): Response {
        $tenantId = $this->authorizedTenant(
            $request,
            $context
        );

        $input = $request->validate([
            'status' => [
                'nullable',
                'in:pending,paid,canceled,expired,refunded',
            ],
        ]);

        $charges = $this->charges($tenantId)
            ->when(
                !empty($input['status']),
                fn ($q) => $q->where(
                    'status',
                    $input['status']
                )
            )
            ->with('payments')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::EXPORT_LIMIT + 1)
            ->get();

        if ($charges->count() > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages([
                'status' =>
                    'O extrato excede 5000 cobranças. Restrinja o filtro.',
            ]);
        }

        $stream = fopen('php://temp', 'w+');

        if ($stream === false) {
            throw new \RuntimeException(
                'Não foi possível preparar o extrato.'
            );
        }

        try {

            fwrite($stream, "\xEF\xBB\xBF");

            fputcsv($stream, [
                'Cobrança',
                'Descrição',
                'Tipo',
                'Estado',
                'Criada em',
                'Início do período',
                'Fim do período',
                'Subtotal',
                'Desconto',
                'Total',
                'Moeda',
                'Liquidada em',
                'Situação do comprovativo',
                'Situação financeira',
                'Meio de liquidação',
                'Crédito utilizado',
                'Pagamento monetário nesta cobrança',
            ], ';', '"', '');

            foreach ($charges as $charge) {

                $proof = self::receiptPayment($charge);
                $parts = $proof ? self::breakdown($charge, $proof) : null;

                $test = $charge->payments->contains(
                    fn ($p) =>
                        $p->status === BillingPayment::STATUS_PAID &&
                        (
                            (bool) data_get(
                                $p->metadata,
                                'mock',
                                false
                            ) ||
                            (bool) data_get(
                                $p->metadata,
                                'sandbox',
                                false
                            )
                        )
                );

                $row = [
                    $charge->number,
                    $charge->description,

                    data_get(
                        $charge->metadata,
                        'advance_payment'
                    ) === true
                        ? 'Antecipação'
                        : 'Subscrição',

                    $charge->status,
                    $this->date($charge->created_at),
                    $this->date($charge->period_start),
                    $this->date($charge->period_end),
                    $charge->subtotal,
                    $charge->discount,
                    $charge->total,
                    $charge->currency,
                    $this->date($charge->paid_at),

                    $proof
                        ? 'Disponível'
                        : (
                            $test
                                ? 'Teste/simulação'
                                : 'Indisponível'
                        ),
                ];

                $situation =
                    \App\Support\BillingChargeSituation::describe(
                        $charge
                    );

                $row[] =
                    $situation['payment_situation_label'];

                $row[] = $parts ? self::settlementLabel($parts['kind']) : '';
                $row[] = $parts ? self::decimalCents($parts['credit_cents']) : '';
                $row[] = $parts ? self::decimalCents($parts['external_cents']) : '';

                fputcsv(
                    $stream,
                    array_map([$this, 'csvCell'], $row),
                    ';',
                    '"',
                    ''
                );
            }

            rewind($stream);

            $csv = stream_get_contents($stream);

            if ($csv === false) {
                throw new \RuntimeException(
                    'Falha na leitura do extrato.'
                );
            }

        } finally {
            fclose($stream);
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' =>
                'attachment; filename="frotapro-extrato.csv"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function receipt(
        Request $request,
        TenantContext $context,
        string $charge
    ): Response {
        $tenantId = $this->authorizedTenant(
            $request,
            $context
        );

        $record = $this->charges($tenantId)
            ->with(['payments', 'tenant'])
            ->findOrFail($charge);

        $payment = self::receiptPayment($record);

        abort_unless(
            $payment,
            409,
            'Comprovativo indisponível para esta cobrança.'
        );

        $parts = self::breakdown($record, $payment);
        $free = $parts['kind'] === 'free_coupon';

        $rows = [
            'Organização (dados atuais)' =>
                $record->tenant?->nome,

            'NIF (dados atuais)' =>
                $record->tenant?->nif,

            'Cobrança' =>
                $record->number,

            'Descrição' =>
                $record->description,

            'Início do período registado' =>
                $this->date($record->period_start),

            'Fim do período registado' =>
                $this->date($record->period_end),

            'Subtotal' =>
                $record->subtotal.' '.$record->currency,

            'Desconto' =>
                $record->discount.' '.$record->currency,

            'Montante liquidado' =>
                $record->total.' '.$record->currency,

            'Meio de liquidação' =>
                self::settlementLabel($parts['kind']),

            'Crédito comercial utilizado' =>
                self::decimalCents($parts['credit_cents']).' '.$record->currency,

            'Pagamento monetário nesta cobrança' =>
                self::decimalCents($parts['external_cents']).' '.$record->currency,

            'Data de liquidação registada' =>
                $this->date($record->paid_at),
        ];

        $html =
            '<!doctype html><html lang="pt"><head>'
            .'<meta charset="UTF-8">'
            .'<style>'
            .'body{font-family:DejaVu Sans,sans-serif;'
            .'font-size:11pt;color:#182338}'
            .'h1{font-size:20pt}'
            .'table{width:100%;border-collapse:collapse}'
            .'th,td{padding:9px;border-bottom:1px solid #ddd;'
            .'text-align:left;word-wrap:break-word}'
            .'th{width:42%;font-weight:normal;color:#475569}'
            .'p{line-height:1.5}'
            .'</style></head><body>'
            .'<h1>FrotaPro</h1>'
            .'<h2>Comprovativo interno de liquidação</h2>'
            .'<p>Documento não fiscal. Não substitui fatura, '
            .'recibo fiscal ou comprovativo bancário.</p>';

        if ($free) {
            $html .=
                '<p>Período atribuído por cupão integral. '
                .'Não houve pagamento monetário.</p>';
        }

        if ($parts['kind'] === 'full_credit') {
            $html .= '<p>Liquidação por crédito comercial integral. '
                .'Não houve pagamento monetário nesta cobrança.</p>';
        } elseif ($parts['kind'] === 'partial_credit') {
            $html .= '<p>Liquidação mista. Apenas a componente Multibanco '
                .'corresponde ao pagamento monetário desta cobrança.</p>';
        }

        $html .= '<table>';

        foreach ($rows as $label => $value) {
            $html .=
                '<tr><th>'.e($label).'</th><td>'
                .e((string) ($value ?? '—'))
                .'</td></tr>';
        }

        $html .=
            '</table><p>Emitido em '
            .e($this->date(now()))
            .'</p></body></html>';

        return Pdf::loadHTML($html)
            ->setPaper('a4')
            ->setOption([
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'isJavascriptEnabled' => false,
            ])
            ->download(
                'frotapro-comprovativo-'.$record->id.'.pdf'
            )
            ->header(
                'Cache-Control',
                'private, no-store'
            )
            ->header(
                'X-Content-Type-Options',
                'nosniff'
            );
    }

    private function date($value): string
    {
        return $value
            ? $value->copy()
                ->timezone('Europe/Lisbon')
                ->format('d/m/Y H:i:s')
            : '';
    }

    private function csvCell($value): string
    {
        $value = (string) ($value ?? '');

        // Prevent spreadsheet formula injection.
        return preg_match(
            '/\A(?:[\x00-\x20]*[=+\-@]|[\x00-\x1F])/u',
            $value
        )
            ? "'".$value
            : $value;
    }
}
