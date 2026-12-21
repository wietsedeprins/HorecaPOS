<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

/**
 * Sprint 24: kleine .xlsx-schrijver (Office Open XML), zonder extra afhankelijkheid.
 * Tekst als inline string, bedragen (int, eurocent) als getal in euro met twee decimalen.
 * Gebruikt de ZipWriter van het archief (ongecomprimeerd: Excel en LibreOffice lezen dat).
 */
final class XlsxWriter
{
    /**
     * @param list<array{0: string, 1: list<list<string|int>>}> $sheets
     */
    public function write(string $path, array $sheets): string
    {
        $zip = new ZipWriter($path);
        $names = [];
        foreach ($sheets as $i => [$name]) {
            $clean = mb_substr(trim(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $name)), 0, 31);
            $base = $clean !== '' ? $clean : 'Blad' . ($i + 1);
            $n = $base;
            for ($k = 2; in_array(mb_strtolower($n), array_map('mb_strtolower', $names), true); $k++) {
                $n = mb_substr($base, 0, 28) . ' ' . $k;
            }
            $names[] = $n;
        }
        $count = count($sheets);
        $types = '';
        $rels = '';
        $list = '';
        for ($i = 1; $i <= $count; $i++) {
            $types .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
            $list .= '<sheet name="' . self::x($names[$i - 1]) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        }
        $zip->addString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $types . '</Types>');
        $zip->addString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $list . '</sheets></workbook>');
        $zip->addString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels
            . '<Relationship Id="rId' . ($count + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        // Stijl 0 = standaard, 1 = bedrag (#.##0,00), 2 = vet (eerste rij).
        $zip->addString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');
        foreach ($sheets as $i => [, $rows]) {
            $zip->addString('xl/worksheets/sheet' . ($i + 1) . '.xml', self::sheet($rows));
        }

        return $zip->close();
    }

    /** @param list<list<string|int>> $rows */
    private static function sheet(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols><col min="1" max="1" width="48" customWidth="1"/>'
            . '<col min="2" max="8" width="18" customWidth="1"/></cols><sheetData>';
        foreach ($rows as $r => $row) {
            $xml .= '<row r="' . ($r + 1) . '">';
            foreach (array_values($row) as $c => $v) {
                $ref = self::col($c) . ($r + 1);
                if (is_int($v)) {
                    $xml .= '<c r="' . $ref . '" s="1"><v>' . number_format($v / 100, 2, '.', '') . '</v></c>';
                } elseif ($v !== '') {
                    // Geen formules: tekst die met = + - @ begint, blijft tekst (inline string).
                    $xml .= '<c r="' . $ref . '" t="inlineStr"' . ($r === 0 ? ' s="2"' : '') . '><is><t xml:space="preserve">' . self::x($v) . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        }

        return $xml . '</sheetData></worksheet>';
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }

        return $s;
    }

    private static function x(string $s): string
    {
        // Ongeldige XML-tekens (stuurtekens) weg; de rest escapen.
        return htmlspecialchars((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
