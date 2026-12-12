<?php
/**
 * Allmänt REST-API. Se API.md för alla adresser och fält.
 *
 * Anrop: rest.php/<sökväg> eller rest.php?path=<sökväg>, t.ex.
 *   GET  rest.php?path=tickets&status=active
 *   GET  rest.php?path=inbox/count
 *   POST rest.php?path=tickets/12/comments   {"body": "..."}
 *
 * Inloggning med rubriken "Authorization: Bearer <token>". Token skapas under
 * Administration → API, och vad den får göra styrs av dess behörigheter.
 */
require __DIR__ . '/../src/bootstrap.php';

// Inget i detta API använder sessionen
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

/**
 * Bromsa gissning av tokens: samma adress får högst 20 felaktiga försök per 10 minuter.
 */
function rest_auth_throttle(bool $failed): bool
{
    $file = sys_get_temp_dir() . '/helpdesk-api-' . md5((string) ($_SERVER['REMOTE_ADDR'] ?? '')) . '.json';
    $data = @json_decode((string) @file_get_contents($file), true);
    $now  = time();
    $list = array_values(array_filter(
        is_array($data) ? $data : [],
        fn ($t) => is_int($t) && $t > $now - 600
    ));

    if ($failed) {
        $list[] = $now;
        @file_put_contents($file, json_encode($list), LOCK_EX);
    }

    return count($list) >= 20;
}

if (rest_auth_throttle(false)) {
    RestApi::error(t('För många felaktiga försök. Vänta en stund.'), 429);
}

$token = ApiTokens::authenticate(ApiTokens::fromRequest());

if (!$token) {
    rest_auth_throttle(true);
    usleep(300000);
    header('WWW-Authenticate: Bearer');
    RestApi::error(t('Ogiltig token.'), 401);
}

$path = (string) ($_SERVER['PATH_INFO'] ?? '');

if ($path === '') {
    $path = (string) ($_GET['path'] ?? '');
}

try {
    (new RestApi($token, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')))->handle(mb_substr($path, 0, 300));
} catch (Throwable $e) {
    error_log('Helpdesk REST-API: ' . $e->getMessage() . ' i ' . $e->getFile() . ':' . $e->getLine());
    RestApi::error(t('Serverfel.'), 500);
}
