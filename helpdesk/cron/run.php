<?php
/**
 * Körs av cron varje minut:
 *   * * * * * php /var/www/helpdesk/cron/run.php >> /var/log/helpdesk-cron.log 2>&1
 *
 * 1. Hämtar nya mail från M365-brevlådan och skapar ärenden/kommentarer.
 * 2. Skickar väntande mail i mailkön.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Endast från kommandoraden.');
}

require __DIR__ . '/../src/bootstrap.php';

$stamp = date('Y-m-d H:i:s');

// Förhindra att två körningar överlappar
$lock = fopen(sys_get_temp_dir() . '/helpdesk-cron.lock', 'c');

if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "[{$stamp}] En annan körning pågår, avbryter.\n";
    exit(0);
}

if (config('mail_fetch.enabled', false) && (MailSources::method() !== 'graph' || MailSources::graphAvailable()) && MailSources::due()) {
    MailSources::markRun();

    try {
        foreach ((new MailFetcher())->run() as $line) {
            echo "[{$stamp}] Mail: {$line}\n";
        }
    } catch (Throwable $e) {
        echo "[{$stamp}] FEL vid mailhämtning: " . $e->getMessage() . "\n";
    }
}

// Ge användare som bara har e-postadressen som namn ett riktigt namn
try {
    $renamed = (int) date('i') % 15 === 0 ? Users::refreshPlaceholderNames() : 0;

    if ($renamed > 0) {
        echo "[{$stamp}] Uppdaterade namn på {$renamed} användare.\n";
    }
} catch (Throwable $e) {
    echo "[{$stamp}] FEL vid namnuppdatering: " . $e->getMessage() . "\n";
}

// Kryptera e-postadresser som ligger i klartext (efter uppgradering)
try {
    $encrypted = Users::encryptEmails();

    if ($encrypted > 0) {
        echo "[{$stamp}] Krypterade e-postadressen för {$encrypted} användare.\n";
    }
} catch (Throwable $e) {
    echo "[{$stamp}] FEL vid kryptering av e-post: " . $e->getMessage() . "\n";
}

// Svarstider: räkna fram deadlines för befintliga ärenden en gång efter uppgradering
try {
    $backfilled = Sla::backfill();

    if ($backfilled > 0) {
        echo "[{$stamp}] Räknade fram svarstider för {$backfilled} ärenden.\n";
    }
} catch (Throwable $e) {
    echo "[{$stamp}] FEL vid svarstider: " . $e->getMessage() . "\n";
}

// Påminnelser om planerade tider
try {
    $reminded = Schedules::sendDueReminders();

    if ($reminded > 0) {
        echo "[{$stamp}] Skickade {$reminded} påminnelser.\n";
    }
} catch (Throwable $e) {
    echo "[{$stamp}] FEL vid påminnelser: " . $e->getMessage() . "\n";
}

// Stäng lösta ärenden som inte fått svar
try {
    $closed = Tickets::autoClose();

    if ($closed > 0) {
        echo "[{$stamp}] Stängde {$closed} lösta ärenden automatiskt.\n";
    }
} catch (Throwable $e) {
    echo "[{$stamp}] FEL vid automatisk stängning: " . $e->getMessage() . "\n";
}

// Väntar på svar: påminnelser och stängning, en gång per dag från kl. 08:00
try {
    $pending = Tickets::processPending();

    if ($pending['reminded'] > 0 || $pending['closed'] > 0) {
        echo "[{$stamp}] Väntar på svar: {$pending['reminded']} påminnelser, {$pending['closed']} stängda.\n";
    }
} catch (Throwable $e) {
    echo "[{$stamp}] FEL vid påminnelser om svar: " . $e->getMessage() . "\n";
}

// Rensa lästa notiser äldre än 90 dagar och inklistrade bilder som aldrig sparades, en gång per natt
if (date('H:i') === '03:20') {
    try {
        Notifications::cleanup(90);
        Attachments::cleanupPending(24);
    } catch (Throwable $e) {
        echo "[{$stamp}] FEL vid rensning av notiser: " . $e->getMessage() . "\n";
    }
}

// Sök efter ny version på GitHub (högst två gånger per dygn)
try {
    $release = Updater::autoCheck();

    if ($release && version_compare($release['version'], APP_VERSION, '>')) {
        echo "[{$stamp}] Ny version finns: {$release['version']}\n";
    }
} catch (Throwable $e) {
    echo "[{$stamp}] FEL vid versionskontroll: " . $e->getMessage() . "\n";
}

try {
    $sent = Mailer::processQueue(100);

    if ($sent > 0) {
        echo "[{$stamp}] Skickade {$sent} mail.\n";
    }
} catch (Throwable $e) {
    echo "[{$stamp}] FEL vid utskick: " . $e->getMessage() . "\n";
}

flock($lock, LOCK_UN);
