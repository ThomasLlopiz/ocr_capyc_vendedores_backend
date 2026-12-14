<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

/** Small, formula-free OOXML workbook. Uses PHP ZIP; no remote spreadsheet service. */
class OrdersReportWorkbook
{
    private function xml(string $value): string
    {
        return htmlspecialchars(preg_replace('/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function cell(string $ref, mixed $value, string $type = 'text', int $style = 0): string
    {
        if ($value === null || $value === '') {
            return '<c r="'.$ref.'"/>';
        }
        if ($type === 'date') {
            $value = (new DateTimeImmutable('1899-12-30'))->diff(new DateTimeImmutable($value))->days;
            $style = 1;
        }
        if ($type !== 'text') {
            return '<c r="'.$ref.'" s="'.$style.'"><v>'.$this->xml((string) $value).'</v></c>';
        }

        return '<c r="'.$ref.'" t="inlineStr" s="'.$style.'"><is><t xml:space="preserve">'.$this->xml((string) $value).'</t></is></c>';
    }

    public function create(Collection $rows, array $totals): string
    {
        $path = tempnam(storage_path('framework/cache'), 'orders-report-');
        if ($path === false) {
            throw new RuntimeException('No se pudo crear el archivo Excel.');
        }
        $zip = new ZipArchive;
        try {
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('No se pudo abrir el archivo Excel.');
            }
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Pedidos ingresados" sheetId="1" r:id="rId1"/><sheet name="Resumen y observaciones" sheetId="2" r:id="rId3"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>');
            $zip->addFromString('xl/styles.xml', '<?xml version="1.0"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="2"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/><numFmt numFmtId="165" formatCode="#,##0.00"/></numFmts><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF233B64"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
            $sheet = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="8" width="24" customWidth="1"/></cols><sheetData><row r="1">';
            foreach (EnteredOrdersReport::COLUMNS as $i => $title) {
                $sheet .= $this->cell(chr(65 + $i).'1', $title, 'text', 3);
            }
            $sheet .= '</row>';
            foreach ($rows->values() as $i => $row) {
                $n = $i + 2;
                $values = [$row['number'], $row['modality'], $row['seller'], $row['entered_at'], trim($row['client'].' ('.$row['client_code'].')'), $row['customer_order'], $row['estimated_delivery'], $row['quantity']];
                $sheet .= '<row r="'.$n.'">';
                foreach ($values as $column => $value) {
                    $sheet .= $this->cell(chr(65 + $column).$n, $value, in_array($column, [3, 6]) ? 'date' : ($column === 7 ? 'number' : 'text'), $column === 7 ? 2 : 0);
                }
                $sheet .= '</row>';
            }
            $sheet .= '</sheetData><autoFilter ref="A1:H'.($rows->count() + 1).'"/></worksheet>';
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
            $summary = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols><col min="1" max="1" width="28" customWidth="1"/><col min="2" max="3" width="32" customWidth="1"/><col min="4" max="4" width="100" customWidth="1"/></cols><sheetData>';
            $summary .= '<row r="1">'.$this->cell('A1', 'Unidades Envases').$this->cell('B1', $totals['envases'], 'number', 2).'</row>';
            $summary .= '<row r="2">'.$this->cell('A2', 'Kilogramos Flexo').$this->cell('B2', $totals['flexo'], 'number', 2).'</row>';
            $summary .= '<row r="3">'.$this->cell('A3', 'Fecha ingreso').$this->cell('B3', 'TOTVS SC5010.c5_emissao: emisión del pedido, no fecha de importación a TOTVS.').'</row>';
            $summary .= '<row r="4">'.$this->cell('A4', 'Entrega estimada').$this->cell('B4', 'Mayor TOTVS SC6010.c6_entreg válida de artículos activos.').'</row>';
            $summary .= '<row r="7">'.$this->cell('A7', 'Filial', 'text', 3).$this->cell('B7', 'OC INTERNA', 'text', 3).$this->cell('C7', 'tienda', 'text', 3).$this->cell('D7', 'Observación', 'text', 3).'</row>';
            $n = 8;
            foreach ($rows as $row) {
                foreach ($row['warnings'] as $warning) {
                    $summary .= '<row r="'.$n.'">'.$this->cell('A'.$n, $row['filial']).$this->cell('B'.$n, $row['number']).$this->cell('C'.$n, $row['modality']).$this->cell('D'.$n, $warning).'</row>';
                    $n++;
                }
            }
            $zip->addFromString('xl/worksheets/sheet2.xml', $summary.'</sheetData></worksheet>');
            if (! $zip->close()) {
                throw new RuntimeException('No se pudo finalizar el archivo Excel.');
            }

            return $path;
        } catch (\Throwable $e) {
            if (is_file($path)) {
                @unlink($path);
            }
            throw $e;
        }
    }
}
