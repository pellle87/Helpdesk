<?php
/**
 * Minimal Excel-skrivare (.xlsx) utan externa bibliotek.
 *
 * Stöd: flera blad, fet rubrikrad, låst rubrikrad, autofilter, kolumnbredder,
 * tal som tal och text som text. Datum skrivs som text (ÅÅÅÅ-MM-DD TT:MM) så att de
 * ser likadana ut i alla språkversioner av Excel.
 */

class Xlsx
{
    private array $sheets = [];

    /**
     * Lägg till ett blad. Första raden i $rows är rubriker.
     *
     * @param array $widths kolumnbredder i tecken, t.ex. [8, 40, 12]
     */
    public function addSheet(string $name, array $rows, array $widths = []): void
    {
        // Excel tillåter max 31 tecken och inte vissa tecken i bladnamn
        $name = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '', $name), 0, 31);

        $this->sheets[] = [
            'name'   => $name !== '' ? $name : 'Blad' . (count($this->sheets) + 1),
            'rows'   => $rows,
            'widths' => $widths,
        ];
    }

    /**
     * Skicka filen till webbläsaren.
     */
    public function download(string $filename): never
    {
        $file = $this->save();

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^\w.\-]/', '_', $filename) . '"');
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: private, no-store');

        readfile($file);
        @unlink($file);
        exit;
    }

    /**
     * Skapa filen och returnera sökvägen (temporär fil).
     */
    public function save(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip  = new ZipArchive();

        if ($zip->open($file, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Kunde inte skapa Excel-filen.');
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes());
        $zip->addFromString('_rels/.rels', $this->rootRels());
        $zip->addFromString('xl/workbook.xml', $this->workbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels());
        $zip->addFromString('xl/styles.xml', $this->styles());

        foreach ($this->sheets as $i => $sheet) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $this->sheetXml($sheet));
        }

        $zip->close();

        return $file;
    }

    // ---------------------------------------------------------
    // XML-delar
    // ---------------------------------------------------------

    private function contentTypes(): string
    {
        $sheets = '';

        foreach ($this->sheets as $i => $sheet) {
            $sheets .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml" '
                . 'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $sheets
            . '</Types>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function workbook(): string
    {
        $sheets = '';

        foreach ($this->sheets as $i => $sheet) {
            $sheets .= '<sheet name="' . $this->esc($sheet['name']) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheets . '</sheets>'
            . '</workbook>';
    }

    private function workbookRels(): string
    {
        $rels = '';

        foreach ($this->sheets as $i => $sheet) {
            $rels .= '<Relationship Id="rId' . ($i + 1) . '" '
                . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
                . 'Target="worksheets/sheet' . ($i + 1) . '.xml"/>';
        }

        $styles = count($this->sheets) + 1;
        $rels  .= '<Relationship Id="rId' . $styles . '" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>';
    }

    /**
     * Stilar: 0 = vanlig, 1 = fet rubrik med bakgrund, 2 = tal med en decimal, 3 = radbruten text.
     */
    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="0.0"/></numFmts>'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="3">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF2563EB"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="4">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>'
            . '</cellXfs>'
            . '</styleSheet>';
    }

    private function sheetXml(array $sheet): string
    {
        $rows    = $sheet['rows'];
        $colCount = $rows ? max(array_map('count', $rows)) : 1;
        $lastCol = $this->col($colCount - 1);
        $lastRow = max(1, count($rows));

        $cols = '';

        foreach ($sheet['widths'] as $i => $width) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float) $width . '" customWidth="1"/>';
        }

        $data = '';

        foreach (array_values($rows) as $r => $row) {
            $data .= '<row r="' . ($r + 1) . '">';

            foreach (array_values($row) as $c => $value) {
                $ref   = $this->col($c) . ($r + 1);
                $style = $r === 0 ? 1 : 0;

                if ($value === null || $value === '') {
                    $data .= '<c r="' . $ref . '" s="' . $style . '"/>';
                } elseif ($r > 0 && (is_int($value) || is_float($value))) {
                    $data .= '<c r="' . $ref . '" s="' . (is_float($value) ? 2 : 0) . '"><v>' . $value . '</v></c>';
                } else {
                    $text = (string) $value;

                    // Text som börjar med = + - @ skulle kunna tolkas som formel vid kopiering
                    if ($r > 0 && preg_match('/^[=+\-@\t\r]/', $text)) {
                        $text = "'" . $text;
                    }

                    $wrap   = $r > 0 && str_contains($text, "\n") ? 3 : $style;
                    $data  .= '<c r="' . $ref . '" s="' . $wrap . '" t="inlineStr"><is><t xml:space="preserve">'
                        . $this->esc($text) . '</t></is></c>';
                }
            }

            $data .= '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . ($cols !== '' ? '<cols>' . $cols . '</cols>' : '')
            . '<sheetData>' . $data . '</sheetData>'
            . ($lastRow > 1 ? '<autoFilter ref="A1:' . $lastCol . $lastRow . '"/>' : '')
            . '</worksheet>';
    }

    /**
     * Kolumnbokstav: 0 = A, 25 = Z, 26 = AA.
     */
    private function col(int $index): string
    {
        $name = '';

        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + ($n - 1) % 26) . $name;
        }

        return $name;
    }

    private function esc(string $text): string
    {
        // Ta bort tecken som inte är tillåtna i XML
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
