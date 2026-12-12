<?php
/**
 * Bakgrundsjobb via sidvisningar. Sidan anropar hit i bakgrunden när det är
 * dags (som Nextclouds AJAX-läge), så att ingen behöver vänta på jobben.
 * Gör ingenting om cron kör, om läget är avstängt eller om det är för tidigt.
 */
require __DIR__ . '/../src/bootstrap.php';

if (!is_post()) {
    http_response_code(405);
    exit;
}

csrf_check();

// Släpp sessionen direkt så att användarens andra sidor inte väntar på den här
session_write_close();

// Egen bakgrundsprocess: starta den om ingen lever (högst ett försök i minuten)
$spawned = false;

if (BackgroundJobs::mode() === 'auto' && !BackgroundWorker::alive()) {
    $spawned = BackgroundWorker::spawn();
}

// Sidvisningen kör jobben själv så länge processen inte har kommit igång
if (!BackgroundJobs::webDue()) {
    json_response(['ran' => false, 'spawned' => $spawned]);
}

// Fortsätt även om användaren hinner lämna sidan
ignore_user_abort(true);
@set_time_limit(300);

$log = BackgroundJobs::run('web');

json_response(['ran' => true, 'lines' => count($log)]);
