<?php
/**
 * Tolkar ett rått mail (RFC 5322/MIME) från IMAP eller POP3.
 *
 * Ger ämne, avsändare, kopiemottagare, Message-ID, text och bilagor i UTF-8.
 * Föredrar text/plain. Finns bara HTML görs den om till text.
 */

class MimeParser
{
    /** Högsta nivå av nästlade delar som följs */
    private const MAX_DEPTH = 10;

    /**
     * @return array{message_id:string, subject:string, from_email:string, from_name:string,
     *               cc:array<int, array{email:string, name:string}>, body:string,
     *               attachments:array<int, array{name:string, content:string, inline:bool, size:int}>,
     *               auto_submitted:bool}
     */
    public static function parse(string $raw): array
    {
        [$headers, $body] = self::split($raw);

        $from  = self::addresses($headers['from'] ?? '');
        $state = ['plain' => null, 'html' => null, 'attachments' => []];

        self::walk($headers, $body, $state, 0);

        $text = $state['plain'] ?? ($state['html'] !== null ? self::htmlToText($state['html']) : '');

        return [
            'message_id'     => trim((string) ($headers['message-id'] ?? '')),
            'subject'        => self::decodeHeader($headers['subject'] ?? ''),
            'from_email'     => $from[0]['email'] ?? '',
            'from_name'      => $from[0]['name'] ?? '',
            'cc'             => self::addresses($headers['cc'] ?? ''),
            'body'           => $text,
            'attachments'    => $state['attachments'],
            'auto_submitted' => self::isAutomatic($headers),
            'references'     => self::messageIds(($headers['in-reply-to'] ?? '') . ' ' . ($headers['references'] ?? '')),
        ];
    }

    /**
     * Message-ID:n i In-Reply-To och References, senaste först.
     */
    public static function messageIds(string $value): array
    {
        preg_match_all('/<[^<>\s]{1,250}>/', $value, $m);

        return array_slice(array_reverse(array_values(array_unique($m[0]))), 0, 50);
    }

    /**
     * Dela i rubriker (gemener, ihopvikta) och innehåll.
     */
    private static function split(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        $pos = strpos($raw, "\n\n");

        $head = $pos === false ? $raw : substr($raw, 0, $pos);
        $body = $pos === false ? '' : substr($raw, $pos + 2);

        // Fortsättningsrader börjar med blanksteg
        $head    = preg_replace("/\n[ \t]+/", ' ', $head);
        $headers = [];

        foreach (explode("\n", $head) as $line) {
            $colon = strpos($line, ':');

            if ($colon === false) {
                continue;
            }

            $name  = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));

            // Första förekomsten gäller (t.ex. Subject), men Received kan finnas flera gånger
            if (!isset($headers[$name])) {
                $headers[$name] = $value;
            }
        }

        return [$headers, $body];
    }

    private static function walk(array $headers, string $body, array &$state, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }

        [$type, $params] = self::contentType($headers['content-type'] ?? 'text/plain');

        $disposition = strtolower(trim(explode(';', (string) ($headers['content-disposition'] ?? ''))[0]));
        $filename    = self::filename($headers);

        if (str_starts_with($type, 'multipart/')) {
            $boundary = $params['boundary'] ?? '';

            if ($boundary === '') {
                return;
            }

            foreach (self::parts($body, $boundary) as $part) {
                [$partHeaders, $partBody] = self::split($part);
                self::walk($partHeaders, $partBody, $state, $depth + 1);
            }

            return;
        }

        $content = self::decodeBody($body, strtolower(trim((string) ($headers['content-transfer-encoding'] ?? ''))));

        $isAttachment = $disposition === 'attachment'
            || ($filename !== '' && !in_array($type, ['text/plain', 'text/html'], true))
            || ($disposition === 'inline' && $filename !== '' && !str_starts_with($type, 'text/'));

        // Ett bifogat mail sparas som .eml
        if ($type === 'message/rfc822') {
            $isAttachment = true;
            $filename     = $filename !== '' ? $filename : 'bifogat-mail.eml';
        }

        if ($isAttachment || ($filename === '' && !str_starts_with($type, 'text/'))) {
            if ($content === '') {
                return;
            }

            $state['attachments'][] = [
                'name'    => $filename !== '' ? $filename : 'bilaga' . self::extension($type),
                'content' => $content,
                'inline'  => $disposition !== 'attachment' && isset($headers['content-id']),
                'size'    => strlen($content),
            ];

            return;
        }

        $text = self::toUtf8($content, $params['charset'] ?? '');

        if ($type === 'text/html') {
            $state['html'] ??= $text;
        } elseif ($type === 'text/plain') {
            $state['plain'] ??= $text;
        }
    }

    /**
     * Delar i en multipart-kropp.
     */
    private static function parts(string $body, string $boundary): array
    {
        $parts   = [];
        $current = null;

        foreach (explode("\n", $body) as $line) {
            $trimmed = rtrim($line);

            if ($trimmed === '--' . $boundary . '--') {
                break;
            }

            if ($trimmed === '--' . $boundary) {
                if ($current !== null) {
                    $parts[] = $current;
                }

                $current = '';
                continue;
            }

            if ($current !== null) {
                $current .= $line . "\n";
            }
        }

        if ($current !== null) {
            $parts[] = $current;
        }

        // Sista radbrytningen före en gräns hör till gränsen
        return array_map(fn ($part) => preg_replace("/\n$/", '', $part), $parts);
    }

    /**
     * "text/plain; charset=utf-8" => ['text/plain', ['charset' => 'utf-8']]
     */
    private static function contentType(string $value): array
    {
        $segments = self::paramSegments($value);
        $type     = strtolower(trim(array_shift($segments) ?? 'text/plain'));

        return [$type !== '' ? $type : 'text/plain', self::params($segments)];
    }

    /**
     * Dela på semikolon utanför citattecken.
     */
    private static function paramSegments(string $value): array
    {
        preg_match_all('/(?:[^;"]|"(?:[^"\\\\]|\\\\.)*")+/', $value, $m);

        return $m[0];
    }

    /**
     * Parametrar, inklusive RFC 2231 (name*=utf-8''..., name*0=..., name*1=...).
     */
    private static function params(array $segments): array
    {
        $params = [];
        $pieces = [];

        foreach ($segments as $segment) {
            $eq = strpos($segment, '=');

            if ($eq === false) {
                continue;
            }

            $key   = strtolower(trim(substr($segment, 0, $eq)));
            $value = trim(substr($segment, $eq + 1));

            if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
                $value = stripcslashes(substr($value, 1, -1));
            }

            if (preg_match('/^([a-z0-9_-]+)\*(\d+)?(\*)?$/', $key, $m)) {
                $pieces[$m[1]][(int) ($m[2] ?? 0)] = [$value, ($m[3] ?? '') === '*' || ($m[2] ?? '') === ''];
                continue;
            }

            $params[$key] = $value;
        }

        foreach ($pieces as $key => $list) {
            ksort($list);

            $charset = 'utf-8';
            $joined  = '';

            foreach ($list as $index => [$value, $encoded]) {
                if ($index === 0 && $encoded && preg_match("/^([^']*)'[^']*'(.*)$/", $value, $m)) {
                    $charset = $m[1] !== '' ? $m[1] : 'utf-8';
                    $value   = $m[2];
                }

                $joined .= $encoded ? rawurldecode($value) : $value;
            }

            $params[$key] = self::toUtf8($joined, $charset);
        }

        return $params;
    }

    private static function filename(array $headers): string
    {
        $disposition = self::params(array_slice(self::paramSegments((string) ($headers['content-disposition'] ?? '')), 1));
        $type        = self::params(array_slice(self::paramSegments((string) ($headers['content-type'] ?? '')), 1));

        $name = $disposition['filename'] ?? ($type['name'] ?? '');
        $name = self::decodeHeader($name);

        // Bara själva filnamnet, aldrig en sökväg
        $name = basename(str_replace('\\', '/', $name));

        return trim(preg_replace('/[\x00-\x1f]/', '', $name));
    }

    private static function decodeBody(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64'           => (string) base64_decode(preg_replace('/\s+/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default            => $body,
        };
    }

    /**
     * Rubrik med kodade ord (=?utf-8?B?...?=) till UTF-8.
     */
    public static function decodeHeader(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        if (str_contains($value, '=?')) {
            // Blanksteg mellan två kodade ord ska försvinna
            $value   = preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value);
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

            if ($decoded !== false) {
                return trim($decoded);
            }

            return trim(mb_decode_mimeheader($value));
        }

        return mb_check_encoding($value, 'UTF-8') ? $value : self::toUtf8($value, 'iso-8859-1');
    }

    /**
     * "Anna Lind <anna@example.se>, bo@example.se" => lista med e-post och namn.
     */
    public static function addresses(string $value): array
    {
        $value  = self::decodeHeader($value);
        $result = [];

        // Dela på kommatecken utanför citattecken och vinkelparenteser
        preg_match_all('/(?:[^,"<]|"(?:[^"\\\\]|\\\\.)*"|<[^>]*>)+/u', $value, $m);

        foreach ($m[0] as $entry) {
            $entry = trim($entry);

            if (preg_match('/^(.*)<([^>]+)>$/u', $entry, $parts)) {
                $email = trim($parts[2]);
                $name  = trim(trim($parts[1]), '" ');
            } else {
                $email = $entry;
                $name  = '';
            }

            $email = mb_strtolower($email);

            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $result[] = ['email' => $email, 'name' => $name];
            }
        }

        return $result;
    }

    private static function toUtf8(string $text, string $charset): string
    {
        $charset = strtolower(trim($charset));

        if ($charset === '' || $charset === 'utf-8' || $charset === 'utf8' || $charset === 'us-ascii') {
            return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
        }

        // Windows-1252 är vanligare än äkta ISO-8859-1 i praktiken
        if ($charset === 'iso-8859-1') {
            $charset = 'windows-1252';
        }

        $converted = @iconv($charset, 'UTF-8//IGNORE', $text);

        if ($converted === false) {
            $converted = @mb_convert_encoding($text, 'UTF-8', $charset);
        }

        return is_string($converted) ? $converted : $text;
    }

    /**
     * Enkel omvandling av HTML till läsbar text.
     */
    public static function htmlToText(string $html): string
    {
        $html = preg_replace('~<(script|style|head)\b[^>]*>.*?</\1>~is', '', $html);
        $html = preg_replace('~<br\s*/?>~i', "\n", $html);
        $html = preg_replace('~</(p|div|tr|li|h[1-6]|blockquote|table)>~i', "\n", $html);
        $html = preg_replace('~<li\b[^>]*>~i', '- ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00a0}]+/u", ' ', $text);
        $text = preg_replace("/ *\n */", "\n", $text);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }

    private static function isAutomatic(array $headers): bool
    {
        $auto = strtolower((string) ($headers['auto-submitted'] ?? 'no'));

        if ($auto !== '' && $auto !== 'no') {
            return true;
        }

        if (isset($headers['x-autoreply']) || isset($headers['x-autorespond'])) {
            return true;
        }

        return in_array(strtolower((string) ($headers['precedence'] ?? '')), ['bulk', 'auto_reply', 'junk'], true);
    }

    private static function extension(string $type): string
    {
        return match ($type) {
            'image/png'       => '.png',
            'image/jpeg'      => '.jpg',
            'image/gif'       => '.gif',
            'application/pdf' => '.pdf',
            default           => '',
        };
    }
}
