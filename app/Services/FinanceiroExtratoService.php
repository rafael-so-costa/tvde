<?php

namespace App\Services;

use App\Models\FinanceiroSemana;
use App\Models\Tenant;
use App\Models\User;
use App\Support\FinanceiroXlsx as X;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class FinanceiroExtratoService
{
    public function __construct(
        private FinanceiroSemanalOperacaoService $semanal,
        private FinanceiroLiquidacaoService $liquidacao
    ) {}

    public function dados(
        string $tenant,
        string $semana,
        User $actor,
        string $formato
    ): array {
        abort_unless(
            in_array($formato,['xlsx','pdf'],true),
            404
        );

        $limite = $formato === 'pdf' ? 600 : 5000;

        return DB::transaction(function () use (
            $tenant,$semana,$actor,$limite
        ) {
            // Ordem de bloqueio comum aos servicos financeiros.
            // A geracao binaria ocorre depois da transacao.

            $org = Tenant::query()
                ->lockForUpdate()->findOrFail($tenant);

            $s = FinanceiroSemana::query()
                ->doTenant($tenant)->findOrFail($semana);

            foreach ([
                'financeiro_item_imputacoes',
                'financeiro_obrigacoes',
            ] as $table) {
                abort_unless(
                    Schema::hasTable($table),
                    503,
                    'Estrutura financeira indisponível.'
                );
            }

            $apuramentos = DB::table('financeiro_apuramentos')
                ->where('tenant_id',$tenant)
                ->where('semana_id',$s->id);

            $ids = (clone $apuramentos)->select('id');

            $movimentos = DB::table('financeiro_itens')
                ->where('tenant_id',$tenant)
                ->whereIn('apuramento_id',clone $ids);

            $obrigacoes = DB::table('financeiro_obrigacoes')
                ->where('tenant_id',$tenant)
                ->whereIn('apuramento_id',clone $ids);

            $n = $apuramentos->count()
                + $movimentos->count()
                + $obrigacoes->count();

            $this->limite($n,$limite);

            // Reutilizar os calculos oficiais.
            // Nao recalcular saldos com floats.

            $r = $this->semanal->resumo(
                $tenant,$s->id
            );

            $itens = $this->semanal->itens(
                $tenant,$s->id,null,null
            );

            $empresas = DB::table('empresas')
                ->where('tenant_id',$tenant)
                ->pluck('nome_empresa','id');

            $contas = DB::table('financeiro_contas')
                ->where('tenant_id',$tenant)
                ->pluck('nome','id');

            $imputacoes = DB::table('financeiro_item_imputacoes')
                ->where('tenant_id',$tenant)
                ->whereIn(
                    'item_id',
                    (clone $movimentos)->select('id')
                )
                ->pluck('empresa_id','item_id');

            $numero = [X::class,'numero'];

            $meta = [
                ['Campo','Valor'],
                ['Organização',(string)$org->nome],
                ['Semana',$s->numero_semana.'/'.$s->ano_iso],
                [
                    'Período',
                    $s->data_inicio->toDateString()
                    .' a '.$s->data_fim->toDateString(),
                ],
                ['Estado',(string)$s->estado],
                [
                    'Apuramento',
                    $r['provisorio']
                        ? 'Provisório'
                        : 'Consolidado',
                ],
                ['Moeda','EUR'],
                [
                    'Emitido em',
                    now('Europe/Lisbon')->format('Y-m-d H:i:s T'),
                ],
                ['Identificador',(string)$s->id],
                [
                    'Nota',
                    'Movimentos anulados não integram os totais. Obrigações por empresa não se compensam entre si.',
                ],
                [
                    'Liquidações',
                    'Apenas pagamentos e recebimentos registados; não constitui recibo fiscal.',
                ],
            ];

            $resumo = [[
                'Motorista',
                'Créditos (EUR)',
                'Descontos (EUR)',
                'Saldo (EUR)',
            ]];

            $nomes = [];

            foreach ($r['motoristas'] as $m) {

                $nome = $m['motorista_nome']
                    ?? $m['motorista_id'];

                $nomes[$m['apuramento_id']] = $nome;

                $resumo[] = [
                    $nome,
                    $numero($m['creditos']),
                    $numero($m['descontos']),
                    $numero($m['saldo']),
                ];
            }

            $resumo[] = [
                'TOTAL',
                $numero($r['totais']['creditos']),
                $numero($r['totais']['descontos']),
                $numero($r['totais']['saldo']),
            ];

            $mov = [[
                'Motorista',
                'Rubrica',
                'Data',
                'Empresa',
                'Estado',
                'Valor (EUR)',
                'Descrição / regularização',
            ]];

            foreach ($itens['apuramentos'] as $a) {

                foreach ($a->itens as $i) {

                    $reg = $i->detalhes['regularizacao'] ?? null;
                    $desc = (string)$i->descricao;

                    if ($reg) {
                        $desc .= "\nRegularização: semana "
                            .$reg['numero_semana'].'/'
                            .$reg['ano_iso'].' — '.$reg['motivo'];
                    }

                    $empresa = $imputacoes[$i->id] ?? null;

                    $mov[] = [
                        $nomes[$a->id] ?? $a->motorista_id,
                        ($i->rubrica?->nome ?? $i->rubrica_id)
                            .' ('.($i->rubrica?->natureza ?? '?').')',
                        $i->data_referencia?->toDateString() ?? '',
                        $empresa
                            ? ($empresas[$empresa] ?? $empresa)
                            : 'Por imputar',
                        (string)$i->estado,
                        $numero((string)$i->valor),
                        $desc,
                    ];
                }
            }

            $ob = [[
                'Motorista',
                'Empresa',
                'Natureza',
                'Total (EUR)',
                'Liquidado (EUR)',
                'Pendente (EUR)',
                'Estado',
            ]];

            $liq = [[
                'Motorista',
                'Empresa',
                'Natureza',
                'Data',
                'Método / conta',
                'Valor (EUR)',
                'Referência',
            ]];

            foreach ($obrigacoes
                ->orderBy('apuramento_id')
                ->orderBy('empresa_id')
                ->orderBy('id')
                ->get() as $o) {

                // O motor oficial valida o saldo e o historico.
                // A consulta nao cria lancamentos nem pagamentos.

                $d = $this->liquidacao->consultar(
                    $tenant,$o->id,$actor
                );

                $nome = $nomes[$o->apuramento_id]
                    ?? $o->apuramento_id;

                $empresa = $empresas[$o->empresa_id]
                    ?? $o->empresa_id;

                $natureza = match($d['natureza']) {
                    'a_pagar','despesa'=>'A pagar',
                    'a_receber','receita'=>'A receber',
                    'saldo_zero'=>'Saldo zero',
                    default => (string)$d['natureza'],
                };

                $ob[] = [
                    $nome,
                    $empresa,
                    $natureza,
                    $numero($d['total']),
                    $numero($d['liquidado']),
                    $numero($d['pendente']),
                    (string)$d['estado'],
                ];

                foreach ($d['pagamentos'] as $p) {

                    $this->limite(++$n,$limite);

                    $liq[] = [
                        $nome,
                        $empresa,
                        $natureza,
                        (string)$p['data_pagamento'],
                        (string)$p['metodo'].' / '
                            .($contas[$p['conta_id']] ?? $p['conta_id']),
                        $numero((string)$p['valor']),
                        (string)($p['referencia'] ?? ''),
                    ];
                }
            }

            if (count($ob)===1) {
                $meta[] = [
                    'Obrigações',
                    'Não existem obrigações confirmadas para esta semana.',
                ];
            }

            return [
                'nome'=>sprintf(
                    'frotapro-semana-%04d-%02d',
                    $s->ano_iso,$s->numero_semana
                ),
                'folhas'=>[
                    'Identificação'=>$meta,
                    'Apuramentos'=>$resumo,
                    'Movimentos'=>$mov,
                    'Obrigações'=>$ob,
                    'Liquidações'=>$liq,
                ],
            ];
        });
    }

    private function limite(int $n,int $max): void
    {
        if ($n>$max) {
            throw ValidationException::withMessages([
                'formato'=>
                    'O extrato excede o limite deste formato ('
                    .$max.' registos).',
            ]);
        }
    }

    public function pdf(array $folhas): string
    {
        $esc = fn($v)=>htmlspecialchars(
            X::texto((string)$v),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );

        $html = '<!doctype html><html lang="pt"><meta charset="UTF-8">'
            .'<style>'
            .'@page{margin:24pt}'
            .'body{font-family:DejaVu Sans,sans-serif;font-size:9pt;color:#17233c}'
            .'h1{font-size:19pt}'
            .'h2{font-size:13pt;margin-top:16pt}'
            .'table{width:100%;border-collapse:collapse;table-layout:fixed}'
            .'thead{display:table-header-group}'
            .'td,th{border:1px solid #d5dce7;padding:4pt;vertical-align:top;word-wrap:break-word}'
            .'th{background:#e8eef6;text-align:left}'
            .'td.n{text-align:right}'
            .'tr{page-break-inside:avoid}'
            .'</style><body><h1>FrotaPro | Extrato financeiro semanal</h1>';

        foreach ($folhas as $nome=>$linhas) {

            $html .= '<h2>'.$esc($nome).'</h2><table>';

            if ($nome === 'Identificação') {
                $html .= '<colgroup><col style="width:25%"><col style="width:75%"></colgroup>';
            }

            foreach ($linhas as $i=>$linha) {

                $html .= ($i===0?'<thead>':'').'<tr>';

                foreach ($linha as $v) {

                    $tag = $i===0?'th':'td';
                    $num = is_array($v);

                    $html .= '<'.$tag
                        .($num?' class="n"':'').'>'
                        .nl2br($esc(
                            $num
                                ? str_replace('.',',',$v['n'])
                                : $v
                        ))
                        .'</'.$tag.'>';
                }

                $html .= '</tr>'.($i===0?'</thead><tbody>':'');
            }

            $html .= '</tbody></table>';
        }

        $options = new \Dompdf\Options();

        $options->set('isRemoteEnabled',false);
        $options->set('isPhpEnabled',false);
        $options->set('isJavascriptEnabled',false);

        $pdf = new \Dompdf\Dompdf($options);

        $pdf->loadHtml($html.'</body></html>','UTF-8');
        $pdf->setPaper('A4','landscape');
        $pdf->render();

        return $pdf->output();
    }
}