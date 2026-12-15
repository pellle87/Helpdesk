<?php
/**
 * Laddas först av alla sidor och cron-skript.
 */

declare(strict_types=1);

define('APP_VERSION', '1.02');
define('APP_ROOT', dirname(__DIR__));

$configFile = APP_ROOT . '/config.php';

if (!is_file($configFile)) {
    http_response_code(500);
    exit('config.php saknas. Kopiera config.sample.php till config.php och fyll i värdena.');
}

$GLOBALS['APP_CONFIG'] = require $configFile;

require APP_ROOT . '/src/helpers.php';
require APP_ROOT . '/src/I18n.php';
require APP_ROOT . '/src/Database.php';
require APP_ROOT . '/src/Secrets.php';
require APP_ROOT . '/src/AppSettings.php';
require APP_ROOT . '/src/Auth.php';
require APP_ROOT . '/src/Checklist.php';
require APP_ROOT . '/src/Inbox.php';
require APP_ROOT . '/src/ProductImage.php';
require APP_ROOT . '/src/Groups.php';
require APP_ROOT . '/src/Access.php';
require APP_ROOT . '/src/Approvals.php';
require APP_ROOT . '/src/user_select.php';
require APP_ROOT . '/src/ReleaseSignature.php';
require APP_ROOT . '/src/Integrity.php';
require APP_ROOT . '/src/Totp.php';
require APP_ROOT . '/src/Mfa.php';
require APP_ROOT . '/src/Sessions.php';
require APP_ROOT . '/src/EntraGroupRules.php';
require APP_ROOT . '/src/TimeEntries.php';
require APP_ROOT . '/src/Sla.php';
require APP_ROOT . '/src/Fortnox.php';
require APP_ROOT . '/src/Modules.php';
require APP_ROOT . '/src/MimeParser.php';
require APP_ROOT . '/src/MailboxClients.php';
require APP_ROOT . '/src/MailSources.php';
require APP_ROOT . '/src/BackgroundJobs.php';
require APP_ROOT . '/src/BackgroundWorker.php';
require APP_ROOT . '/src/GraphPush.php';
require APP_ROOT . '/src/SpreadsheetReader.php';
require APP_ROOT . '/src/CalendarEvents.php';
require APP_ROOT . '/src/LoginThrottle.php';
require APP_ROOT . '/src/Http.php';
require APP_ROOT . '/src/Graph.php';
require APP_ROOT . '/src/SmtpClient.php';
require APP_ROOT . '/src/Mailer.php';
require APP_ROOT . '/src/Users.php';
require APP_ROOT . '/src/Attachments.php';
require APP_ROOT . '/src/Tickets.php';
require APP_ROOT . '/src/Categories.php';
require APP_ROOT . '/src/Catalog.php';
require APP_ROOT . '/src/Todos.php';
require APP_ROOT . '/src/Kb.php';
require APP_ROOT . '/src/Reports.php';
require APP_ROOT . '/src/Xlsx.php';
require APP_ROOT . '/src/Pdf.php';
require APP_ROOT . '/src/Notifier.php';
require APP_ROOT . '/src/MailFetcher.php';
require APP_ROOT . '/src/M365Login.php';
require APP_ROOT . '/src/M365Roles.php';
require APP_ROOT . '/src/Passkeys.php';
require APP_ROOT . '/src/Saml.php';
require APP_ROOT . '/src/PasswordTokens.php';
require APP_ROOT . '/src/Registration.php';
require APP_ROOT . '/src/Mentions.php';
require APP_ROOT . '/src/Notifications.php';
require APP_ROOT . '/src/TicketColumns.php';
require APP_ROOT . '/src/RichText.php';
require APP_ROOT . '/src/Branding.php';
require APP_ROOT . '/src/Schedules.php';
require APP_ROOT . '/src/ApiTokens.php';
require APP_ROOT . '/src/RestApi.php';
require APP_ROOT . '/src/Backup.php';
require APP_ROOT . '/src/Updater.php';
require APP_ROOT . '/src/layout.php';

date_default_timezone_set(config('app.timezone', 'Europe/Stockholm'));

if (config('app.debug', false)) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    ini_set('display_errors', '0');
}

// Oväntade fel: logga och visa en begriplig sida i stället för en tom 500
if (PHP_SAPI !== 'cli') {
    set_exception_handler(function (Throwable $e) {
        error_log('Helpdesk: ' . $e->getMessage() . ' i ' . $e->getFile() . ':' . $e->getLine());

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }

        $detail = config('app.debug', false)
            ? '<pre style="text-align:left;white-space:pre-wrap;background:#f1f5f9;padding:12px;border-radius:6px;">'
                . htmlspecialchars($e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine(), ENT_QUOTES, 'UTF-8')
                . '</pre>'
            : '<p style="color:#64748b;">' . t('Detaljer finns i PHP:s fellogg. Sätt {setting} till true i config.php för att visa dem här.', ['setting' => '<code>app.debug</code>']) . '</p>';

        echo '<!DOCTYPE html><html lang="' . htmlspecialchars(I18n::locale(), ENT_QUOTES, 'UTF-8') . '"><head><meta charset="utf-8"><title>' . t('Fel') . '</title></head>'
            . '<body style="font-family:sans-serif;max-width:720px;margin:60px auto;text-align:center;">'
            . '<h1>' . t('Något gick fel') . '</h1>' . $detail . '</body></html>';
    });
}

// Underhållsläge under uppdatering: alla sidor utom uppdateringssidan svarar 503.
// En flagga som är äldre än 30 minuter anses vara kvar efter en krasch och tas bort.
$maintenanceFlag = APP_ROOT . '/storage/maintenance.flag';

if (PHP_SAPI !== 'cli' && is_file($maintenanceFlag)) {
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));

    if (time() - (int) @filemtime($maintenanceFlag) > 1800) {
        @unlink($maintenanceFlag);
    } elseif (!str_ends_with($script, '/admin/update.php')) {
        http_response_code(503);
        header('Retry-After: 60');
        echo '<!DOCTYPE html><html lang="sv"><head><meta charset="utf-8"><meta http-equiv="refresh" content="20">'
            . '<title>Underhåll</title></head><body style="font-family:sans-serif;text-align:center;padding:60px;">'
            . '<h1>Helpdesk uppdateras</h1><p>Sidan laddas om automatiskt om en liten stund.</p></body></html>';
        exit;
    }
}

if (PHP_SAPI !== 'cli') {
    $secure = str_starts_with(base_url(), 'https://');

    // Säkerhetshuvuden. CSP tillåter bara skript från den egna servern, och sidan får inte ramas in.
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header(
        "Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob:; connect-src 'self'; font-src 'self'; object-src 'none'; "
        . "base-uri 'self'; frame-ancestors 'self'"
    );

    if ($secure) {
        header('Strict-Transport-Security: max-age=31536000');
    }

    // Egen sessionsmapp: PHP:s standard slänger sessioner efter 24 minuter utan aktivitet,
    // och på Debian/Ubuntu städar systemet sin sessionsmapp oberoende av våra inställningar.
    // Cookien gäller tills webbläsaren stängs, sessionen på servern i X dagar utan aktivitet.
    $sessionDir  = APP_ROOT . '/storage/sessions';
    $sessionDays = max(1, (int) config('auth.session_idle_days', 7));

    if (!is_dir($sessionDir)) {
        @mkdir($sessionDir, 0700, true);
    }

    if (is_dir($sessionDir) && is_writable($sessionDir)) {
        session_save_path($sessionDir);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
    }

    ini_set('session.gc_maxlifetime', (string) ($sessionDays * 86400));
    ini_set('session.use_strict_mode', '1');

    session_name('helpdesk_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    // Skicka mailkön efter att svaret har levererats till webbläsaren
    if (config('mail.send_on_request', false)) {
        register_shutdown_function(function () {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                Mailer::processQueue(10);
            } catch (Throwable $e) {
                error_log('Helpdesk mailkö: ' . $e->getMessage());
            }
        });
    }
}
