<?php
/**
 * Läser första bladet i en Excel-fil (.xlsx) eller en CSV-fil till rader med text.
 * Tal från Excel lämnas som tal (t.ex. datum som serienummer), så att den som
 * läser kan tolka dem.
 */

class SpreadsheetReader
{
    /** Högsta antal rader som läses */
    public const MAX_ROWS = 5000;

    /**
     * @return array<int, array<int, string>>
     */
    public static function read(string $path, string $originalName): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        return match ($extension) {
            'xlsx'        => self::readXlsx($path),
            'csv', 'txt'  => self::readCsv($path),
            default       => throw new InvalidArgumentException(t('Filen måste vara en Excel-fil (.xlsx) eller CSV.')),
        };
    }

    private static function readXlsx(string $path): array
    {
        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException(t('Filen kunde inte läsas som en Excel-fil.'));
        }

        try {
            // Skydd mot zip-bomber: små filer som blir enorma uppackade
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if ((int) ($zip->statIndex($i)['size'] ?? 0) > 50 * 1024 * 1024) {
                    throw new InvalidArgumentException(t('Filen är för stor (högst 5 MB).'));
                }
            }

            $shared = self::sharedStrings($zip);
            $sheet  = self::firstSheetPath($zip);
            $xml    = $zip->getFromName($sheet);

            if ($xml === false) {
                throw new InvalidArgumentException(t('Filen kunde inte läsas som en Excel-fil.'));
            }
        } finally {
            $zip->close();
        }

        $doc = self::loadXml($xml);
        $doc->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $rows = [];

        foreach ($doc->xpath('//m:sheetData/m:row') ?: [] as $rowNode) {
            $row = [];

            // Tomma rader finns inte i filen: fyll ut så att radnumren stämmer med Excel
            $rowNumber = (int) ($rowNode->attributes()['r'] ?? 0);

            while ($rowNumber > 0 && count($rows) < min($rowNumber - 1, self::MAX_ROWS)) {
                $rows[] = [];
            }

            foreach ($rowNode->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->c as $cell) {
                // Attribut utan prefix läses med attributes() på element i en namnrymd
                $attrs = $cell->attributes();
                $ref   = (string) ($attrs['r'] ?? '');
                $index = $ref !== '' ? self::columnIndex($ref) : count($row);
                $type  = (string) ($attrs['t'] ?? '');
                $ns    = $cell->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');

                if ($type === 's') {
                    $value = $shared[(int) $ns->v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $value = self::richText($ns->is);
                } else {
                    $value = (string) $ns->v;
                }

                $row[$index] = trim($value);
            }

            if ($row) {
                $max    = max(array_keys($row));
                $filled = [];

                for ($i = 0; $i <= $max; $i++) {
                    $filled[] = $row[$i] ?? '';
                }

                $rows[] = $filled;
            }

            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
        }

        return $rows;
    }

    private static function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');

        if ($xml === false) {
            return [];
        }

        $doc     = self::loadXml($xml);
        $strings = [];

        foreach ($doc->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->si as $si) {
            $strings[] = self::richText($si);
        }

        return $strings;
    }

    /**
     * Text i en <si> eller <is>: antingen <t> direkt eller flera <r><t>.
     */
    private static function richText(?SimpleXMLElement $node): string
    {
        if ($node === null) {
            return '';
        }

        $ns   = $node->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $text = (string) $ns->t;

        foreach ($ns->r as $run) {
            $text .= (string) $run->children('http://schemas.openxmlformats.org/spreadsheetml/2006/main')->t;
        }

        return $text;
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels     = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbook !== false && $rels !== false) {
            $wb = self::loadXml($workbook);
            $wb->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $sheet = ($wb->xpath('//m:sheets/m:sheet') ?: [])[0] ?? null;

            if ($sheet) {
                $id = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $rl = self::loadXml($rels);

                foreach ($rl->children() as $rel) {
                    $relAttrs = $rel->attributes();

                    if ((string) $relAttrs['Id'] === $id) {
                        $target = ltrim((string) $relAttrs['Target'], '/');
                        $target = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;

                        // Bara filer i arkivet, inga sökvägar uppåt
                        if (!str_contains($target, '..')) {
                            return $target;
                        }
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * Läs XML utan externa entiteter eller nätverk (skydd mot XXE).
     */
    private static function loadXml(string $xml): SimpleXMLElement
    {
        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new InvalidArgumentException(t('Filen kunde inte läsas som en Excel-fil.'));
        }

        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);

        if ($doc === false) {
            throw new InvalidArgumentException(t('Filen kunde inte läsas som en Excel-fil.'));
        }

        return $doc;
    }

    /**
     * "C12" => 2
     */
    private static function columnIndex(string $ref): int
    {
        preg_match('/^[A-Z]+/', $ref, $m);

        $index = 0;

        foreach (str_split($m[0] ?? 'A') as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private static function readCsv(string $path): array
    {
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        // Excel på svenska sparar CSV med semikolon
        $firstLine = strtok($content, "\n") ?: '';
        $delimiter = substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',';

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $rows = [];

        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }

            $rows[] = array_map(fn ($value) => trim((string) $value), $row);

            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
        }

        fclose($handle);

        return $rows;
    }
}
