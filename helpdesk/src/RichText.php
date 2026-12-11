<?php
/**
 * Formaterad text i ärenden och kommentarer.
 *
 * HTML från redigeraren rensas mot en strikt vitlista innan den sparas, och
 * igen innan den visas. Bilder sparas som <img data-attachment="id"> och får
 * sin adress först när de visas, så att bara bilagor på ärendet kan visas.
 */

class RichText
{
    /** Taggar som får finnas kvar, med tillåtna attribut */
    private const TAGS = [
        'p' => [], 'br' => [], 'span' => [], 'strong' => [], 'em' => [], 'u' => [], 's' => [],
        'h2' => [], 'h3' => [], 'h4' => [], 'ul' => [], 'ol' => [], 'li' => [], 'blockquote' => [],
        'pre' => [], 'code' => [], 'hr' => [], 'a' => ['href'], 'img' => ['data-attachment'],
        'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => ['colspan', 'rowspan'],
        'td' => ['colspan', 'rowspan'],
    ];

    /** Taggar som byts mot en tillåten motsvarighet */
    private const RENAME = [
        'b' => 'strong', 'i' => 'em', 'strike' => 's', 'del' => 's', 'div' => 'p', 'h1' => 'h2',
        'h5' => 'h4', 'h6' => 'h4', 'font' => 'span', 'section' => 'p', 'article' => 'p',
    ];

    /** Taggar som tas bort tillsammans med allt innehåll */
    private const DROP = [
        'script', 'style', 'iframe', 'object', 'embed', 'noscript', 'template', 'svg', 'math', 'head',
        'title', 'meta', 'link', 'form', 'input', 'button', 'select', 'textarea', 'video', 'audio', 'canvas',
    ];

    /** Stilar som får finnas kvar */
    private const STYLES = ['color', 'background-color', 'text-align'];

    /**
     * Rensa HTML. $allowedImages begränsar vilka bilage-id som får visas (null = alla).
     */
    public static function sanitize(string $html, ?array $allowedImages = null): string
    {
        $html = trim($html);

        if ($html === '') {
            return '';
        }

        $source = new DOMDocument();
        $target = new DOMDocument();
        $root   = $target->createElement('div');
        $target->appendChild($root);

        libxml_use_internal_errors(true);
        $source->loadHTML(
            '<?xml encoding="utf-8"?><!DOCTYPE html><html><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();

        $body = $source->getElementsByTagName('body')->item(0);

        if ($body) {
            $allowed = $allowedImages !== null ? array_map('intval', $allowedImages) : null;

            foreach (iterator_to_array($body->childNodes) as $child) {
                self::copyNode($child, $root, $target, $allowed);
            }

            self::wrapLooseText($root, $target);
        }

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $target->saveHTML($child);
        }

        // DOMDocument skriver å, ä, ö som &#xF6; o.s.v. Gör om till vanliga tecken
        // (bara tecken utanför ASCII, så &lt; &gt; &amp; och &quot; ligger kvar)
        $out = preg_replace_callback('/&#x([0-9a-f]+);|&#(\d+);/i', function ($m) {
            $code = $m[1] !== '' ? hexdec($m[1]) : (int) $m[2];

            return $code >= 0x80 && $code <= 0x10FFFF ? mb_chr($code, 'UTF-8') : $m[0];
        }, $out);

        // Tomma stycken i slutet tas bort
        $out = preg_replace('~(<p>(\s|&nbsp;|<br>)*</p>\s*)+$~u', '', $out);

        return trim((string) $out);
    }

    /**
     * Chrome lägger första raden som lös text och resten i stycken
     * ("Rad 1<div>Rad 2</div>"). Lös text bredvid stycken läggs i egna
     * stycken, så att varje rad blir en egen rad även som ren text.
     */
    private static function wrapLooseText(DOMElement $root, DOMDocument $doc): void
    {
        $blocks   = ['p', 'h2', 'h3', 'h4', 'ul', 'ol', 'table', 'blockquote', 'pre', 'hr'];
        $hasBlock = false;

        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && in_array($child->tagName, $blocks, true)) {
                $hasBlock = true;
                break;
            }
        }

        if (!$hasBlock) {
            return;
        }

        $paragraph = null;

        foreach (iterator_to_array($root->childNodes) as $child) {
            if ($child instanceof DOMElement && in_array($child->tagName, $blocks, true)) {
                $paragraph = null;
                continue;
            }

            // En <br> direkt före ett stycke avslutar bara raden
            if ($child instanceof DOMElement && $child->tagName === 'br' && $paragraph !== null) {
                $root->removeChild($child);
                $paragraph = null;
                continue;
            }

            if ($paragraph === null) {
                if ($child instanceof DOMText && trim($child->data) === '') {
                    continue;
                }

                $paragraph = $doc->createElement('p');
                $root->insertBefore($paragraph, $child);
            }

            $paragraph->appendChild($child);
        }
    }

    private static function copyNode(DOMNode $node, DOMNode $parent, DOMDocument $doc, ?array $allowedImages): void
    {
        if ($node instanceof DOMText) {
            // Osynliga tecken som redigeraren använder för att lämna en färg
            $text = str_replace("\u{200B}", '', $node->data);

            if ($text !== '') {
                $parent->appendChild($doc->createTextNode($text));
            }

            return;
        }

        if (!$node instanceof DOMElement) {
            return;
        }

        $tag = strtolower($node->tagName);

        if (in_array($tag, self::DROP, true)) {
            return;
        }

        $tag = self::RENAME[$tag] ?? $tag;

        // Okända taggar: behåll bara innehållet
        if (!array_key_exists($tag, self::TAGS)) {
            foreach (iterator_to_array($node->childNodes) as $child) {
                self::copyNode($child, $parent, $doc, $allowedImages);
            }

            return;
        }

        $element = $doc->createElement($tag);

        foreach (self::TAGS[$tag] as $attribute) {
            if (!$node->hasAttribute($attribute)) {
                continue;
            }

            $value = trim($node->getAttribute($attribute));

            if ($attribute === 'href') {
                if (!preg_match('~^(https?://|mailto:)~i', $value)) {
                    continue;
                }

                $element->setAttribute('href', $value);
                $element->setAttribute('target', '_blank');
                $element->setAttribute('rel', 'noopener noreferrer');
            } elseif ($attribute === 'data-attachment') {
                if (ctype_digit($value)) {
                    $element->setAttribute($attribute, $value);
                }
            } elseif (in_array($attribute, ['colspan', 'rowspan'], true)) {
                if (ctype_digit($value) && (int) $value > 1 && (int) $value <= 20) {
                    $element->setAttribute($attribute, $value);
                }
            }
        }

        // Bild utan giltig bilaga tas bort
        if ($tag === 'img') {
            $imageId = (int) $element->getAttribute('data-attachment');

            if ($imageId <= 0 || ($allowedImages !== null && !in_array($imageId, $allowedImages, true))) {
                return;
            }

            $parent->appendChild($element);
            return;
        }

        // Färger och justering bara på taggar där det är meningsfullt.
        // Fet eller kursiv text som också färgats har färgen på samma tagg (<b style="color: ...">).
        $style = in_array($tag, ['span', 'p', 'td', 'th', 'h2', 'h3', 'h4', 'li', 'strong', 'em', 'u', 's'], true)
            ? self::cleanStyle($node->getAttribute('style'), $node)
            : '';

        if ($style !== '') {
            $element->setAttribute('style', $style);
        }

        // Fetstil, kursiv o.s.v. som webbläsaren skrivit som stil blir riktiga taggar
        $wrappers = self::formatTags($node->getAttribute('style'), $tag);

        // <span> utan stil tillför inget utöver eventuell formatering
        if ($tag === 'span' && $style === '') {
            $container = self::wrap($parent, $wrappers, $doc);

            foreach (iterator_to_array($node->childNodes) as $child) {
                self::copyNode($child, $container, $doc, $allowedImages);
            }

            return;
        }

        $container = self::wrap($element, $wrappers, $doc);

        foreach (iterator_to_array($node->childNodes) as $child) {
            self::copyNode($child, $container, $doc, $allowedImages);
        }

        $parent->appendChild($element);
    }

    /**
     * Formateringstaggar som motsvarar stilen, t.ex. font-weight: bold => strong.
     * Taggar som elementet redan är räknas inte två gånger.
     */
    private static function formatTags(string $style, string $tag): array
    {
        $style = strtolower($style);
        $tags  = [];

        if (preg_match('/font-weight\s*:\s*(bold|bolder|[6-9]00)\b/', $style)) {
            $tags[] = 'strong';
        }

        if (preg_match('/font-style\s*:\s*(italic|oblique)\b/', $style)) {
            $tags[] = 'em';
        }

        if (preg_match('/text-decoration(-line)?\s*:[^;]*underline/', $style)) {
            $tags[] = 'u';
        }

        if (preg_match('/text-decoration(-line)?\s*:[^;]*line-through/', $style)) {
            $tags[] = 's';
        }

        // Rubriker och tabellrubriker är redan feta
        $skip = in_array($tag, ['h2', 'h3', 'h4', 'th'], true) ? [$tag, 'strong'] : [$tag];

        return array_values(array_diff($tags, $skip));
    }

    /**
     * Lägg formateringstaggarna i varandra och returnera den innersta.
     */
    private static function wrap(DOMNode $parent, array $tags, DOMDocument $doc): DOMNode
    {
        foreach ($tags as $tag) {
            $wrapper = $doc->createElement($tag);
            $parent->appendChild($wrapper);
            $parent = $wrapper;
        }

        return $parent;
    }

    /**
     * Behåll bara färg, bakgrundsfärg och justering med säkra värden.
     */
    private static function cleanStyle(string $style, DOMElement $node): string
    {
        $rules = [];

        // <font color="..."> från äldre webbläsare
        if (strtolower($node->tagName) === 'font' && $node->hasAttribute('color')) {
            $style = 'color:' . $node->getAttribute('color') . ';' . $style;
        }

        foreach (explode(';', $style) as $declaration) {
            if (!str_contains($declaration, ':')) {
                continue;
            }

            [$property, $value] = array_map('trim', explode(':', $declaration, 2));
            $property = strtolower($property);
            $value    = strtolower($value);

            if (!in_array($property, self::STYLES, true)) {
                continue;
            }

            if ($property === 'text-align') {
                if (in_array($value, ['left', 'center', 'right'], true)) {
                    $rules[$property] = $value;
                }

                continue;
            }

            if (preg_match('/^#[0-9a-f]{3}([0-9a-f]{3})?$/', $value)
                || preg_match('/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(0|1|0?\.\d+)\s*)?\)$/', $value)) {
                $rules[$property] = $value;
            }
        }

        $out = [];

        foreach ($rules as $property => $value) {
            $out[] = $property . ': ' . $value;
        }

        return implode('; ', $out);
    }

    /**
     * Läs texten från ett formulär: ['text' => ren text, 'html' => rensad HTML eller null].
     * Den rena texten räknas fram på servern, webbläsarens version används bara
     * när det inte finns någon formaterad text (t.ex. utan JavaScript).
     */
    public static function fromRequest(string $field = 'body'): array
    {
        $html = self::sanitize((string) ($_POST[$field . '_html'] ?? ''));

        if ($html !== '') {
            $text = self::toPlainText($html);

            if ($text === '' && !self::imageIds($html)) {
                $html = '';
            }
        }

        if ($html === '') {
            return ['text' => trim((string) ($_POST[$field] ?? '')), 'html' => null];
        }

        // Bara text utan formatering behöver ingen HTML
        $plain = self::toPlainText($html);

        return ['text' => $plain, 'html' => self::isPlain($html) ? null : $html];
    }

    /**
     * Är det bara stycken och radbrytningar, utan formatering eller bilder?
     */
    private static function isPlain(string $html): bool
    {
        return !preg_match('~<(?!/?(p|br)\b)[a-z]~i', $html);
    }

    /**
     * Sparad HTML till redigeraren: bilderna behöver en adress för att synas.
     */
    public static function forEditor(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        return (string) preg_replace_callback('~<img data-attachment="(\d+)">~', function ($m) {
            $src = url('attachment.php', ['id' => (int) $m[1], 'inline' => 1]);

            return '<img data-attachment="' . (int) $m[1] . '" src="' . h($src) . '">';
        }, $html);
    }

    /**
     * Id:n för bilder i texten.
     *
     * @return int[]
     */
    public static function imageIds(string $html): array
    {
        preg_match_all('/data-attachment="(\d+)"/', $html, $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }

    /**
     * Ren text: för sökning, notiser, rapporter och mail utan HTML.
     */
    public static function toPlainText(string $html): string
    {
        $text = preg_replace([
            '~<img[^>]*>~i',
            '~<br\s*/?>~i',
            '~</(p|h2|h3|h4|blockquote|pre|tr|table|ul|ol)>~i',
            '~<li[^>]*>~i',
            '~</t[dh]>~i',
            '~<hr[^>]*>~i',
        ], [
            '[' . t('bild') . ']',
            "\n",
            "\n",
            "\n- ",
            "\t",
            "\n----\n",
        ], $html);

        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        return trim((string) $text);
    }

    /**
     * HTML för visning i webben: bilder får adress och länk till full storlek,
     * tabeller kan scrollas och @-taggningar markeras.
     */
    public static function render(string $html, int $ticketId, array $mentions = []): string
    {
        $allowed = array_map('intval', array_column(
            DB::all('SELECT id FROM attachments WHERE ticket_id = ?', [$ticketId]),
            'id'
        ));

        $html = self::sanitize($html, $allowed);

        $html = preg_replace_callback('~<img data-attachment="(\d+)">~', function ($m) {
            $src  = h(url('attachment.php', ['id' => (int) $m[1], 'inline' => 1]));

            return '<a href="' . $src . '" class="rich-image lightbox"><img src="' . $src . '" alt="" loading="lazy"></a>';
        }, $html);

        $html = preg_replace('~<table>~', '<div class="table-scroll"><table>', $html);
        $html = preg_replace('~</table>~', '</table></div>', $html);

        // @-taggningar bara i text, aldrig inne i taggar
        if ($mentions) {
            $parts = preg_split('~(<[^>]+>)~', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

            foreach ($parts as $index => $part) {
                if ($part !== '' && $part[0] !== '<') {
                    $parts[$index] = Mentions::highlight($part, $mentions);
                }
            }

            $html = implode('', $parts);
        }

        return '<div class="rich-body">' . $html . '</div>';
    }

    /**
     * HTML för mail. Bilder kräver inloggning, så de blir länkar.
     */
    public static function forMail(string $html): string
    {
        $html = self::sanitize($html);

        $html = preg_replace_callback('~<img data-attachment="(\d+)">~', function ($m) {
            $src = h(url('attachment.php', ['id' => (int) $m[1], 'inline' => 1]));

            return '<a href="' . $src . '">[' . h(t('bild')) . ']</a>';
        }, $html);

        // Enkla ramar på tabeller, eftersom mailprogram inte läser sidans CSS
        $html = str_replace('<table>', '<table style="border-collapse:collapse;margin:8px 0;">', $html);
        $html = preg_replace('~<(td|th)( [^>]*)?>~', '<$1$2 style="border:1px solid #cbd5e1;padding:4px 8px;">', $html);

        return $html;
    }
}
