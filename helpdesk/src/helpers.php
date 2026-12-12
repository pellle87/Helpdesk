<?php
/**
 * Små hjälpfunktioner som används överallt.
 */

/**
 * Hämta ett konfigurationsvärde med punktnotation, t.ex. config('db.host').
 */
function config(string $key, mixed $default = null): mixed
{
    // Inställningar som gjorts i webbgränssnittet går före config.php
    if (class_exists('AppSettings', false) && isset(AppSettings::FIELDS[$key]) && AppSettings::has($key)) {
        return AppSettings::get($key);
    }

    $value = $GLOBALS['APP_CONFIG'];

    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }

    return $value;
}

/**
 * HTML-escapa text för utskrift.
 */
function h(?string $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Räkna ut adressen till public/ utifrån det aktuella anropet.
 * Fungerar både när webbroten pekar på public/ och när systemet ligger
 * i en undermapp, t.ex. https://server/helpdesk/public.
 * Returnerar null från kommandoraden.
 */
function detect_base_url(): ?string
{
    static $detected = false;

    if ($detected !== false) {
        return $detected;
    }

    if (PHP_SAPI === 'cli' || empty($_SERVER['HTTP_HOST'])) {
        return $detected = null;
    }

    $publicDir  = str_replace('\\', '/', (string) realpath(APP_ROOT . '/public'));
    $scriptFile = str_replace('\\', '/', (string) realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')));
    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');

    if ($publicDir === '' || !str_starts_with($scriptFile, $publicDir . '/')) {
        return $detected = null;
    }

    // Skriptets sökväg inom public/, t.ex. "admin/users.php"
    $relative = substr($scriptFile, strlen($publicDir));

    if (!str_ends_with($scriptName, $relative)) {
        return $detected = null;
    }

    $basePath = substr($scriptName, 0, -strlen($relative));

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

    return $detected = ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $basePath;
}

/**
 * Adressen till public/ utan avslutande snedstreck.
 * Värdet i config.php gäller. Är det tomt räknas adressen ut automatiskt.
 */
function base_url(): string
{
    $configured = trim((string) config('app.base_url', ''));

    if ($configured !== '') {
        return rtrim($configured, '/');
    }

    // Utan base_url används adressen från anropet, men bara om värdnamnet är det betrodda.
    // Annars kan en falsk Host-header styra länkar i mail (t.ex. återställning av lösenord).
    $detected = detect_base_url();
    $trusted  = trusted_base_url();

    if ($trusted !== null && ($detected === null || parse_url($detected, PHP_URL_HOST) !== parse_url($trusted, PHP_URL_HOST))) {
        return rtrim($trusted, '/');
    }

    return rtrim((string) ($detected ?? $trusted ?? ''), '/');
}

/**
 * Adressen som senast användes av en administratör (sparas när base_url är tom).
 */
function trusted_base_url(): ?string
{
    static $value = false;

    if ($value !== false) {
        return $value;
    }

    try {
        $value = class_exists('DB', false) ? DB::getSetting('trusted_base_url') : null;
    } catch (Throwable $e) {
        $value = null;
    }

    return $value = ($value !== null && $value !== '') ? $value : null;
}

/**
 * Spara den aktuella adressen som betrodd (anropas när en administratör är inloggad).
 */
function remember_trusted_base_url(): void
{
    if (trim((string) config('app.base_url', '')) !== '') {
        return;
    }

    $detected = detect_base_url();

    if ($detected !== null && DB::getSetting('trusted_base_url') !== $detected) {
        DB::setSetting('trusted_base_url', $detected);
    }
}

/**
 * Är base_url i config.php fel jämfört med adressen sidan faktiskt nås på?
 * Returnerar den upptäckta adressen om de skiljer sig, annars null.
 */
function base_url_mismatch(): ?string
{
    $configured = rtrim(trim((string) config('app.base_url', '')), '/');
    $detected   = detect_base_url();

    if ($configured === '' || $detected === null) {
        return null;
    }

    // Jämför utan protokoll, eftersom en proxy kan terminera HTTPS
    $strip = fn (string $u) => strtolower(preg_replace('~^https?://~i', '', $u));

    return $strip($configured) === $strip($detected) ? null : $detected;
}

/**
 * Bygg en absolut URL till en sida i public/.
 */
function url(string $path = '', array $query = []): string
{
    $url = base_url() . '/' . ltrim($path, '/');

    if ($query) {
        $url .= '?' . http_build_query($query);
    }

    return $url;
}

/**
 * Returnera $path om den är en säker lokal sökväg, annars $fallback.
 * Stoppar öppna omdirigeringar som "//evil.se", "/\\evil.se" och "https://evil.se".
 */
function safe_local_path(mixed $path, string $fallback = '/'): string
{
    if (!is_string($path) || $path === '' || strlen($path) > 2000) {
        return $fallback;
    }

    // Måste börja med exakt ett snedstreck, och inga styrtecken eller bakåtsnedstreck
    if (
        $path[0] !== '/'
        || (isset($path[1]) && ($path[1] === '/' || $path[1] === '\\'))
        || preg_match('/[\x00-\x1F\x7F\\\\]/', $path)
    ) {
        return $fallback;
    }

    return $path;
}

function redirect(string $path, array $query = []): never
{
    header('Location: ' . url($path, $query));
    exit;
}

/**
 * Flash-meddelanden som visas en gång på nästa sida.
 */
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flash(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);

    return $messages;
}

// -------------------------------------------------------------
// CSRF-skydd
// -------------------------------------------------------------

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

/**
 * Kontrollera CSRF-token från formulär eller X-CSRF-Token-header.
 */
function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        exit(t('Ogiltig säkerhetstoken. Ladda om sidan och försök igen.'));
    }
}

/**
 * Teman: nyckel => namn. Mörka teman delar grundfärgerna (data-scheme="dark").
 */
function themes(): array
{
    return [
        'auto'    => t('Följ systemet'),
        'light'   => t('Ljust'),
        'dark'    => t('Mörkt'),
        'black'   => t('Extra mörkt'),
        'monokai'      => 'Monokai',
        'monokai-dark' => t('Monokai mörkt'),
        'nord'         => 'Nord',
        'nord-dark'    => t('Nord mörkt'),
    ];
}

/**
 * Ljust eller mörkt för ett tema, eller null för "följ systemet".
 */
function theme_scheme(string $theme): ?string
{
    return match ($theme) {
        'auto'  => null,
        'light' => 'light',
        default => 'dark',
    };
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// -------------------------------------------------------------
// Formatering
// -------------------------------------------------------------

function format_datetime(?string $value): string
{
    if (!$value) {
        return '';
    }

    return date('Y-m-d H:i', strtotime($value));
}

/**
 * "för 5 min sedan" och liknande.
 */
function time_ago(?string $value): string
{
    if (!$value) {
        return '';
    }

    $diff = time() - strtotime($value);

    if ($diff < 60) {
        return t('nyss');
    }
    if ($diff < 3600) {
        return t('för {count} min sedan', ['count' => (int) floor($diff / 60)]);
    }
    if ($diff < 86400) {
        return t('för {count} tim sedan', ['count' => (int) floor($diff / 3600)]);
    }
    if ($diff < 86400 * 7) {
        $days = (int) floor($diff / 86400);

        return $days === 1 ? t('för 1 dag sedan') : t('för {count} dagar sedan', ['count' => $days]);
    }

    return format_datetime($value);
}

function format_bytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1, ',', ' ') . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 0, ',', ' ') . ' kB';
    }

    return $bytes . ' B';
}

/**
 * Gör om text till säker HTML: escapar, gör länkar klickbara och radbryter.
 */
function format_body(string $text, array $mentions = []): string
{
    $html = h($text);

    $html = preg_replace(
        '~(https?://[^\s<]+)~i',
        '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>',
        $html
    );

    // @Namn för personer som taggats i kommentaren
    $html = Mentions::highlight($html, $mentions);

    return nl2br($html);
}

// -------------------------------------------------------------
// Etiketter för status, prioritet m.m.
// -------------------------------------------------------------

function status_labels(): array
{
    return [
        'new'      => t('Ny'),
        'open'     => t('Pågående'),
        'pending'  => t('Väntar på svar'),
        'resolved' => t('Löst'),
        'closed'   => t('Stängd'),
    ];
}

function priority_labels(): array
{
    return [
        'low'    => t('Låg'),
        'normal' => t('Normal'),
        'high'   => t('Hög'),
        'urgent' => t('Akut'),
    ];
}

/**
 * Största bild som går att ladda upp: 15 MB, eller mindre om PHP:s
 * upload_max_filesize eller post_max_size är lägre (fristående installation).
 */
function image_upload_limit(): int
{
    $limit = 15 * 1024 * 1024;

    foreach (['upload_max_filesize', 'post_max_size'] as $key) {
        $value = ini_bytes((string) ini_get($key));

        if ($value > 0) {
            $limit = min($limit, $value);
        }
    }

    return $limit;
}

/**
 * PHP-storlek som "20M" i byte.
 */
function ini_bytes(string $value): int
{
    $value  = trim($value);
    $number = (int) $value;

    return match (strtolower(substr($value, -1))) {
        'g'     => $number * 1024 * 1024 * 1024,
        'm'     => $number * 1024 * 1024,
        'k'     => $number * 1024,
        default => $number,
    };
}

function format_megabytes(int $bytes): string
{
    return rtrim(rtrim(number_format($bytes / 1024 / 1024, 1, ',', ''), '0'), ',') . ' MB';
}

/**
 * Länk till fjärrsupport (TeamViewer QuickSupport). Kan ändras med inställningen remote_support_url.
 */
const REMOTE_SUPPORT_DEFAULT_URL  = 'https://download.teamviewer.com/download/TeamViewerQS_x64.exe';
const REMOTE_SUPPORT_DEFAULT_NAME = 'TeamViewer';

/**
 * Länk till fjärrsupport. Namn och adress ställs in under Administration > System.
 * En tom adress (sparad som "-") döljer länken.
 */
function remote_support_url(): string
{
    $url = DB::getSetting('remote_support_url');

    if ($url === null || $url === '') {
        return REMOTE_SUPPORT_DEFAULT_URL;
    }

    return $url === '-' ? '' : $url;
}

function remote_support_name(): string
{
    $name = trim((string) DB::getSetting('remote_support_name'));

    return $name !== '' ? $name : REMOTE_SUPPORT_DEFAULT_NAME;
}

function remote_support_link(string $class): string
{
    $url = remote_support_url();

    if ($url === '') {
        return '';
    }

    return '<a href="' . h($url) . '" class="' . h($class) . '" rel="noopener" title="'
        . h(t('Ladda ner {name} så att supporten kan hjälpa dig på din dator', ['name' => remote_support_name()])) . '">'
        . '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">'
        . '<path fill="currentColor" d="M12 3v10.17l3.59-3.58L17 11l-5 5-5-5 1.41-1.41L11 13.17V3h1ZM5 18h14v2H5v-2Z"/>'
        . '</svg> ' . h(remote_support_name()) . '</a>';
}

function role_labels(): array
{
    return [
        'user'     => t('Användare'),
        'manager'  => t('Chef'),
        'operator' => t('Operatör'),
        'admin'    => t('Administratör'),
    ];
}

function type_labels(): array
{
    return [
        'incident' => t('Ärende'),
        'order'    => t('Beställning'),
    ];
}

/**
 * Orsaker när ett ärende markeras som löst eller stängs.
 */
function resolution_labels(): array
{
    return [
        'solved'      => t('Åtgärdat'),
        'workaround'  => t('Tillfällig lösning'),
        'user_solved' => t('Användaren löste själv'),
        'duplicate'   => t('Dubblett'),
        'wont_fix'    => t('Åtgärdas inte'),
        'no_response' => t('Inget svar från användaren'),
        'not_it'      => t('Inte ett IT-ärende'),
        'not_approved' => t('Ej godkänd av chef'),
    ];
}

function resolution_label(?string $code): string
{
    return $code === null ? '' : (resolution_labels()[$code] ?? $code);
}

function status_label(string $status): string
{
    return status_labels()[$status] ?? $status;
}

function priority_label(string $priority): string
{
    return priority_labels()[$priority] ?? $priority;
}

function status_badge(string $status): string
{
    return '<span class="badge status-' . h($status) . '">' . h(status_label($status)) . '</span>';
}

function priority_badge(string $priority): string
{
    return '<span class="badge prio-' . h($priority) . '">' . h(priority_label($priority)) . '</span>';
}

/**
 * Taggen i ämnesraden som kopplar mailsvar till rätt ärende.
 */
function ticket_tag(int $ticketId): string
{
    return '[Ärende #' . $ticketId . ']';
}


// -------------------------------------------------------------
// Klientens IP-adress och IP-nät
// -------------------------------------------------------------

/**
 * Privata nät, där en omvänd proxy oftast står.
 */
const PRIVATE_NETWORKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', 'fc00::/7', '::1'];

/**
 * [binär adress, antal bitar] för "1.2.3.4", "10.0.0.0/8" eller "2001:db8::/32". Null om ogiltig.
 */
function ip_parse_range(string $entry): ?array
{
    $parts = explode('/', trim($entry), 2);
    $addr  = @inet_pton($parts[0]);

    if ($addr === false) {
        return null;
    }

    $max  = strlen($addr) * 8;
    $bits = $max;

    if (isset($parts[1])) {
        if (!ctype_digit($parts[1]) || (int) $parts[1] > $max) {
            return null;
        }

        $bits = (int) $parts[1];
    }

    return [$addr, $bits];
}

/**
 * Lista med adresser och nät från text (rader, mellanslag, komma eller semikolon).
 */
function ip_range_list(string $text): array
{
    return preg_split('/[\s,;]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
}

/**
 * Kontrollera och städa en lista med adresser och nät. Ett per rad.
 *
 * @throws InvalidArgumentException för ogiltiga värden
 */
function ip_ranges_clean(string $text): string
{
    $clean = [];

    foreach (ip_range_list($text) as $entry) {
        if (ip_parse_range($entry) === null) {
            throw new InvalidArgumentException(t('Ogiltig adress: {value}', ['value' => mb_substr($entry, 0, 60)]));
        }

        $clean[] = $entry;
    }

    return implode("\n", array_unique($clean));
}

/**
 * Ligger $ip i något av näten?
 */
function ip_in_ranges(string $ip, array|string $ranges): bool
{
    $client = @inet_pton(trim($ip));

    if ($client === false) {
        return false;
    }

    foreach (is_array($ranges) ? $ranges : ip_range_list($ranges) as $entry) {
        $range = ip_parse_range($entry);

        if ($range === null || strlen($range[0]) !== strlen($client)) {
            continue;
        }

        [$net, $bits] = $range;
        $bytes        = intdiv($bits, 8);
        $rest         = $bits % 8;

        if (substr($net, 0, $bytes) !== substr($client, 0, $bytes)) {
            continue;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        if ((ord($net[$bytes]) & $mask) === (ord($client[$bytes]) & $mask)) {
            return true;
        }
    }

    return false;
}

/**
 * Betrodda proxyservrar (Administration → System).
 */
function trusted_proxies(): string
{
    try {
        return (string) DB::getSetting('trusted_proxies');
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Klientens riktiga IP-adress.
 *
 * Kommer anropet från en betrodd proxy läses X-Forwarded-For (eller X-Real-IP)
 * bakifrån: den första adressen som inte själv är en betrodd proxy är klienten.
 * Från alla andra adresser används anslutningens adress, så att ingen kan
 * förfalska sin adress med en egen rubrik.
 */
function client_ip(): string
{
    static $ip = null;

    if ($ip !== null) {
        return $ip;
    }

    $remote  = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $trusted = ip_range_list(trusted_proxies());
    $ip      = $remote;

    if (!$trusted || !ip_in_ranges($remote, $trusted)) {
        return $ip = substr($ip, 0, 45);
    }

    $chain = array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));

    if ($chain === [''] && !empty($_SERVER['HTTP_X_REAL_IP'])) {
        $chain = [trim((string) $_SERVER['HTTP_X_REAL_IP'])];
    }

    foreach (array_reverse($chain) as $hop) {
        // Port eller hakparenteser kan följa med: "1.2.3.4:5678", "[2001:db8::1]"
        $hop = preg_replace('/^\[(.+)\](:\d+)?$/', '$1', $hop);
        $hop = preg_replace('/^(\d+\.\d+\.\d+\.\d+):\d+$/', '$1', $hop);

        if (!filter_var($hop, FILTER_VALIDATE_IP)) {
            break;
        }

        $ip = $hop;

        if (!ip_in_ranges($hop, $trusted)) {
            break;
        }
    }

    return $ip = substr($ip, 0, 45);
}
