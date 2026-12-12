<?php
/**
 * Bakgrundsprocessen. Startas av helpdesken själv (se BackgroundWorker) och
 * kör bakgrundsjobben tills den stoppas, en nyare process tar över eller en
 * ny version installeras.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Endast från kommandoraden.');
}

require __DIR__ . '/../src/bootstrap.php';

@set_time_limit(0);
ignore_user_abort(true);

try {
    BackgroundWorker::loop();
} catch (Throwable $e) {
    // Sparas så att det syns under Administration → System. Nästa sidvisning startar en ny process.
    try {
        DB::setSetting('jobs_worker_error', mb_substr(date('Y-m-d H:i:s') . ' ' . $e->getMessage(), 0, 500));
        DB::setSetting('jobs_worker_beat', '0');
    } catch (Throwable $ignored) {
        // Databasen nås inte
    }

    exit(1);
}
