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
        if (
            $charge->status !== BillingCharge::STATUS_PAID ||
            !$charge->paid_at
        ) {
            return null;
        }

        $paid = $charge->payments->where(
            'status',
            BillingPayment::STATUS_PAID
        );

        $payment = $paid->count() === 1
            ? $paid->first()
            : null;

        if (
            !$payment ||
            !$payment->paid_at ||
            (bool) data_get($payment->metadata, 'mock', false) ||
            (bool) data_get($payment->metadata, 'sandbox', false) ||
            (string) $payment->amount !== (string) $charge->total ||
            $payment->currency !== $charge->currency
        ) {
            return null;
        }

        $free =
            $payment->provider === 'internal_coupon' &&
            $payment->method === 'coupon' &&
            (string) $charge->total === '0.00' &&
            data_get(
                $charge->metadata,
                'settlement_kind'
            ) === 'free_coupon' &&
            data_get(
                $payment->metadata,
                'settlement_kind'
            ) === 'free_coupon';

        $monetary =
            $payment->provider === 'ifthenpay' &&
            $payment->method === BillingPayment::METHOD_MULTIBANCO &&
            (float) $charge->total > 0;

        return $free || $monetary
            ? $payment
            : null;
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
            ], ';', '"', '');

            foreach ($charges as $charge) {

                $proof = self::receiptPayment($charge);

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

        $free = $payment->provider === 'internal_coupon';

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
                $free ? 'Cupão integral' : 'Multibanco',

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