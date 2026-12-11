<?php
/**
 * Minimal PDF-skrivare utan externa bibliotek.
 *
 * Liggande A4, typsnitten Helvetica och Helvetica-Bold (finns i alla PDF-läsare)
 * med WinAnsi-kodning, så å, ä, ö och de flesta västeuropeiska tecken fungerar.
 * Stöd för text, rektanglar, linjer och tabeller med automatisk sidbrytning.
 */

class Pdf
{
    public const WIDTH  = 842;
    public const HEIGHT = 595;
    public const MARGIN = 36;

    private array $pages = [];
    private string $current = '';
    private float $y = 0;
    private string $title;
    private string $subtitle;

    // Teckenbredder för Helvetica (tusendelar av teckenstorleken), tecken 32-126
    private const WIDTHS = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    public function __construct(string $title, string $subtitle = '')
    {
        $this->title    = $title;
        $this->subtitle = $subtitle;
        $this->addPage();
    }

    // ---------------------------------------------------------
    // Sidor och position
    // ---------------------------------------------------------

    public function addPage(): void
    {
        if ($this->current !== '') {
            $this->pages[] = $this->current;
        }

        $this->current = '';
        $this->y       = self::HEIGHT - self::MARGIN;

        // Sidhuvud på varje sida
        $this->text(self::MARGIN, $this->y - 14, $this->title, 16, true, [15, 23, 42]);

        if ($this->subtitle !== '') {
            $this->text(self::MARGIN, $this->y - 30, $this->subtitle, 9, false, [100, 116, 139]);
        }

        $this->line(self::MARGIN, $this->y - 38, self::WIDTH - self::MARGIN, $this->y - 38, [226, 232, 240]);
        $this->y -= 54;
    }

    public function y(): float
    {
        return $this->y;
    }

    public function moveDown(float $points): void
    {
        $this->y -= $points;
    }

    /**
     * Ny sida om det inte finns $needed punkter kvar.
     */
    public function ensureSpace(float $needed): void
    {
        if ($this->y - $needed < self::MARGIN + 20) {
            $this->addPage();
        }
    }

    // ---------------------------------------------------------
    // Ritfunktioner
    // ---------------------------------------------------------

    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, array $rgb = [15, 23, 42]): void
    {
        $this->current .= sprintf(
            "BT %s rg /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n",
            $this->rgb($rgb),
            $bold ? 'F2' : 'F1',
            $size,
            $x,
            $y,
            $this->escape($this->encode($text))
        );
    }

    public function rect(float $x, float $y, float $w, float $h, array $rgb): void
    {
        $this->current .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", $this->rgb($rgb), $x, $y, $w, $h);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, array $rgb, float $width = 0.5): void
    {
        $this->current .= sprintf(
            "%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n",
            $this->rgb($rgb),
            $width,
            $x1,
            $y1,
            $x2,
            $y2
        );
    }

    /**
     * Rubrik för ett avsnitt.
     */
    public function heading(string $text): void
    {
        $this->ensureSpace(40);
        $this->text(self::MARGIN, $this->y - 12, $text, 12, true);
        $this->y -= 24;
    }

    /**
     * Rad med nyckeltal i rutor.
     *
     * @param array<int, array{0:string, 1:string}> $tiles [etikett, värde]
     */
    public function tiles(array $tiles): void
    {
        $this->ensureSpace(60);

        $gap   = 10;
        $count = max(1, count($tiles));
        $w     = (self::WIDTH - 2 * self::MARGIN - ($count - 1) * $gap) / $count;
        $x     = self::MARGIN;

        foreach ($tiles as [$label, $value]) {
            $this->rect($x, $this->y - 50, $w, 50, [241, 245, 249]);
            $this->text($x + 10, $this->y - 26, $value, 16, true, [37, 99, 235]);
            $this->text($x + 10, $this->y - 42, $this->fit($label, $w - 20, 8), 8, false, [100, 116, 139]);
            $x += $w + $gap;
        }

        $this->y -= 64;
    }

    /**
     * Liggande stapeldiagram: en rad per post.
     *
     * @param array<int, array{0:string, 1:int|float}> $items [namn, värde]
     */
    public function bars(array $items, float $width = 360, float $x = self::MARGIN): float
    {
        $max      = max(1, ...array_map(fn ($i) => (float) $i[1], $items ?: [['', 1]]));
        $labelW   = 130;
        $barSpace = $width - $labelW - 40;
        $startY   = $this->y;

        foreach ($items as [$label, $value]) {
            $barW = max(1, $barSpace * ((float) $value / $max));

            $this->text($x, $this->y - 10, $this->fit((string) $label, $labelW - 6, 8), 8);
            $this->rect($x + $labelW, $this->y - 12, $barW, 9, [37, 99, 235]);
            $this->text($x + $labelW + $barW + 4, $this->y - 10, (string) $value, 8, true);

            $this->y -= 14;
        }

        return $startY - $this->y;
    }

    /**
     * Tabell med rubrikrad, randiga rader och automatisk sidbrytning.
     * Text som inte får plats kortas med "…".
     *
     * @param array<int, string> $headers
     * @param array<int, float>  $widths  kolumnbredder i punkter
     */
    /**
     * Tabell. Kolumner i $wrap bryts på flera rader i stället för att kortas av.
     */
    public function table(array $headers, array $rows, array $widths, float $size = 8, array $wrap = []): void
    {
        $rowH  = $size + 7;
        $lineH = $size + 3;

        $drawHeader = function () use ($headers, $widths, $size, $rowH) {
            $x = self::MARGIN;
            $this->rect(self::MARGIN, $this->y - $rowH, array_sum($widths), $rowH, [37, 99, 235]);

            foreach ($headers as $i => $header) {
                $this->text($x + 4, $this->y - $rowH + 5, $this->fit($header, $widths[$i] - 8, $size), $size, true, [255, 255, 255]);
                $x += $widths[$i];
            }

            $this->y -= $rowH;
        };

        $this->ensureSpace($rowH * 3);
        $drawHeader();

        foreach (array_values($rows) as $n => $row) {
            $cells = array_values($row);
            $lines = [];

            foreach ($cells as $i => $cell) {
                $lines[$i] = in_array($i, $wrap, true)
                    ? $this->wrap((string) $cell, $widths[$i] - 8, $size)
                    : [$this->fit((string) $cell, $widths[$i] - 8, $size)];
            }

            $height = $rowH + (max(array_map('count', $lines)) - 1) * $lineH;

            if ($this->y - $height < self::MARGIN + 20) {
                $this->addPage();
                $drawHeader();
            }

            if ($n % 2 === 1) {
                $this->rect(self::MARGIN, $this->y - $height, array_sum($widths), $height, [248, 250, 252]);
            }

            $x = self::MARGIN;

            foreach ($lines as $i => $cellLines) {
                foreach ($cellLines as $l => $line) {
                    $this->text($x + 4, $this->y - $rowH + 5 - $l * $lineH, $line, $size);
                }

                $x += $widths[$i];
            }

            $this->y -= $height;
        }

        $this->y -= 10;
    }

    /**
     * Dela text i rader som får plats i bredden (ord som är för långa kortas av).
     */
    public function wrap(string $text, float $max, float $size): array
    {
        $text  = trim(preg_replace('/\s+/u', ' ', $text));
        $lines = [];
        $line  = '';

        foreach ($text === '' ? [] : explode(' ', $text) as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;

            if ($this->width($candidate, $size) <= $max) {
                $line = $candidate;
                continue;
            }

            if ($line !== '') {
                $lines[] = $line;
            }

            $line = $this->fit($word, $max, $size);
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines ?: [''];
    }

    // ---------------------------------------------------------
    // Text
    // ---------------------------------------------------------

    /**
     * Ungefärlig textbredd i punkter.
     */
    public function width(string $text, float $size): float
    {
        $total = 0;

        foreach (mb_str_split($text) as $char) {
            $code   = mb_ord($char);
            $total += ($code >= 32 && $code <= 126) ? self::WIDTHS[$code - 32] : 556;
        }

        return $total * $size / 1000;
    }

    /**
     * Korta text så att den får plats i $max punkter.
     */
    public function fit(string $text, float $max, float $size): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));

        if ($this->width($text, $size) <= $max) {
            return $text;
        }

        while ($text !== '' && $this->width($text . '…', $size) > $max) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text) . '…';
    }

    private function encode(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);

        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) : $converted;
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $text);
    }

    private function rgb(array $rgb): string
    {
        return sprintf('%.3F %.3F %.3F', $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255);
    }

    // ---------------------------------------------------------
    // Utdata
    // ---------------------------------------------------------

    public function output(): string
    {
        $pages   = array_merge($this->pages, [$this->current]);
        $total   = count($pages);
        $objects = [];

        // 1: katalog, 2: sidlista, 3-4: typsnitt, sedan sida + innehåll per sida
        $kids = [];

        foreach ($pages as $i => $content) {
            // Sidnummer längst ner
            $content .= sprintf(
                "BT 0.392 0.455 0.545 rg /F1 8 Tf %.2F %.2F Td (%s) Tj ET\n",
                self::WIDTH - self::MARGIN - 60,
                self::MARGIN - 14,
                $this->escape($this->encode(t('Sida {page} av {total}', ['page' => $i + 1, 'total' => $total])))
            );

            $pageId    = 5 + $i * 2;
            $contentId = $pageId + 1;
            $kids[]    = $pageId . ' 0 R';

            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::WIDTH . ' ' . self::HEIGHT . '] '
                . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $contentId . ' 0 R >>';

            $stream                = gzcompress($content);
            $objects[$contentId]   = '<< /Length ' . strlen($stream) . ' /Filter /FlateDecode >>' . "\nstream\n" . $stream . "\nendstream";
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        ksort($objects);

        $pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf         .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . ' /Root 1 0 R >>' . "\nstartxref\n" . $xref . "\n%%EOF";

        return $pdf;
    }

    public function download(string $filename): never
    {
        $data = $this->output();

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^\w.\-]/', '_', $filename) . '"');
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: private, no-store');

        echo $data;
        exit;
    }
}
