<?php
/**
 * Tar emot push från Microsoft 365 när nytt mail kommer (Graph change notifications).
 * Kräver ingen inloggning; varje meddelande kontrolleras mot prenumerationens hemlighet.
 */
require __DIR__ . '/../src/bootstrap.php';

session_write_close();

// Microsoft kontrollerar adressen när prenumerationen skapas: svara med samma token som text
if (isset($_GET['validationToken'])) {
    $token = (string) $_GET['validationToken'];

    if (strlen($token) > 2000) {
        http_response_code(400);
        exit;
    }

    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo $token;
    exit;
}

if (!is_post()) {
    http_response_code(405);
    exit;
}

$body    = (string) file_get_contents('php://input', false, null, 0, 1024 * 1024);
$payload = json_decode($body, true);
$fresh   = is_array($payload) && GraphPush::receive($payload);

// Microsoft vill ha svar inom några sekunder
http_response_code(202);

if (!$fresh) {
    exit;
}

// Lever bakgrundsprocessen hämtar den mailet inom några sekunder.
// Annars hämtas det här, efter att svaret har skickats.
if (!BackgroundWorker::alive() && !BackgroundJobs::cronActive() && function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
    ignore_user_abort(true);
    @set_time_limit(120);

    try {
        BackgroundJobs::run('push');
    } catch (Throwable $e) {
        error_log('Helpdesk: push-hämtning misslyckades: ' . $e->getMessage());
    }
}
