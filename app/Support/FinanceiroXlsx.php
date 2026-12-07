<?php

namespace App\Support;

final class FinanceiroXlsx
{
    public static function numero(string $valor): array
    {
        if (!preg_match('/^-?\d{1,13}\.\d{2}$/D', $valor)) {
            throw new \RuntimeException(
                'Montante inválido na exportação.'
            );
        }

        return ['n' => $valor];
    }

    public static function texto(string $valor): string
    {
        return preg_replace(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            '',
            $valor
        ) ?? '';
    }

    public static function xml(string $valor): string
    {
        return htmlspecialchars(
            self::texto($valor),
            ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }

    public static function gerar(array $folhas): string
    {
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkg = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $decl = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

        $types = $decl.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';

        $book = $decl.'<workbook xmlns="'.$ns.'" xmlns:r="'.$rel.'"><sheets>';
        $rels = $decl.'<Relationships xmlns="'.$pkg.'">';

        $files = [
            '_rels/.rels' => $decl.'<Relationships xmlns="'.$pkg.'"><Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        ];

        $i = 0;

        foreach ($folhas as $nome => $linhas) {

            ++$i;

            $book .= '<sheet name="'.self::xml($nome).'" sheetId="'.$i.'" r:id="rId'.$i.'"/>';

            $rels .= '<Relationship Id="rId'.$i.'" Type="'.$rel.'/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';

            $types .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';

            $sheet = $decl.'<worksheet xmlns="'.$ns.'">'
                .'<sheetViews><sheetView workbookViewId="0">'
                .'<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                .'</sheetView></sheetViews>'
                .'<cols><col min="1" max="1" width="30" customWidth="1"/>'
                .'<col min="2" max="16" width="24" customWidth="1"/></cols>'
                .'<sheetData>';

            foreach (array_values($linhas) as $r => $linha) {

                $n = $r + 1;
                $sheet .= '<row r="'.$n.'">';

                foreach (array_values($linha) as $c => $valor) {

                    if ($c > 25) {
                        throw new \RuntimeException(
                            'Colunas em excesso.'
                        );
                    }

                    $ref = chr(65+$c).$n;

                    if (is_array($valor)) {

                        $v = self::numero(
                            (string)$valor['n']
                        )['n'];

                        $sheet .= '<c r="'.$ref.'" s="2"><v>'.$v.'</v></c>';

                    } else {

                        // Texto explicito: nunca interpretar
                        // entradas do utilizador como formulas.

                        $sheet .= '<c r="'.$ref.'" s="'.($r===0?1:0).'" t="inlineStr">'
                            .'<is><t xml:space="preserve">'
                            .self::xml((string)$valor)
                            .'</t></is></c>';
                    }
                }

                $sheet .= '</row>';
            }

            $files['xl/worksheets/sheet'.$i.'.xml'] =
                $sheet.'</sheetData></worksheet>';
        }

        $files['xl/workbook.xml'] =
            $book.'</sheets></workbook>';

        $files['xl/_rels/workbook.xml.rels'] =
            $rels.'<Relationship Id="rId'.($i+1).'" Type="'.$rel.'/styles" Target="styles.xml"/></Relationships>';

        $files['[Content_Types].xml'] = $types.'</Types>';

        $files['xl/styles.xml'] = $decl.'<styleSheet xmlns="'.$ns.'">'
            .'<fonts count="2">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="3">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="2" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';

        return self::zip($files);
    }

    private static function zip(array $files): string
    {
        $body = $central = '';

        foreach ($files as $name => $bytes) {

            $offset = strlen($body);
            $size = strlen($bytes);
            $crc = crc32($bytes);
            $n = strlen($name);

            $body .= pack(
                'VvvvvvVVVvv',
                0x04034b50,20,2048,0,0,33,
                $crc,$size,$size,$n,0
            ).$name.$bytes;

            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,20,20,2048,0,0,33,
                $crc,$size,$size,$n,0,0,0,0,0,$offset
            ).$name;
        }

        return $body.$central.pack(
            'VvvvvVVv',
            0x06054b50,0,0,
            count($files),count($files),
            strlen($central),strlen($body),0
        );
    }
}