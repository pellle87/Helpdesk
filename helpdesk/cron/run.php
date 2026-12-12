<?php
/**
 * Bakgrundsjobb från kommandoraden (cron eller worker-containern), varje minut:
 *   * * * * * php /var/www/helpdesk/cron/run.php >> /var/log/helpdesk-cron.log 2>&1
 *
 * Utan cron körs samma jobb via sidvisningar (se BackgroundJobs).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Endast från kommandoraden.');
}

require __DIR__ . '/../src/bootstrap.php';

$stamp = date('Y-m-d H:i:s');

foreach (BackgroundJobs::run('cron') as $line) {
    echo "[{$stamp}] {$line}\n";
}
