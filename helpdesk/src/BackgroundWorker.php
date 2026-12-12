<?php
/**
 * Egen bakgrundsprocess som kör bakgrundsjobben dygnet runt, utan cron eller
 * tjänster i operativsystemet.
 *
 * Helpdesken startar själv processen (php cron/worker.php) när någon använder
 * den och ingen process lever. Processen skriver ett hjärtslag var 5:e sekund,
 * kör jobben varje minut och reagerar inom några sekunder på push från
 * Microsoft 365. Efter en omstart av servern startas den vid nästa sidvisning.
 *
 * Bara en process åt gången: den som startade senast tar över, och en äldre
 * process avslutar sig själv när den märker det.
 */

class BackgroundWorker
{
    /** Utan hjärtslag på så här länge räknas processen som död */
    public const STALE = 60;

    /** Sekunder mellan varven i processen */
    private const TICK = 5;

    /** Minsta tid mellan två startförsök */
    private const SPAWN_INTERVAL = 60;

    public static function alive(?int $now = null): bool
    {
        $now = $now ?? time();

        return $now - (int) DB::getSetting('jobs_worker_beat') < self::STALE;
    }

    public static function status(): array
    {
        return [
            'alive'   => self::alive(),
            'pid'     => (int) DB::getSetting('jobs_worker_pid'),
            'host'    => (string) DB::getSetting('jobs_worker_host'),
            'started' => (int) DB::getSetting('jobs_worker_started'),
            'beat'    => (int) DB::getSetting('jobs_worker_beat'),
            'error'   => (string) DB::getSetting('jobs_worker_error'),
            'php'     => self::phpBinary(),
            'blocked' => self::cannotSpawn(),
        ];
    }

    // ---------------------------------------------------------
    // Starta processen
    // ---------------------------------------------------------

    /**
     * Sökväg till PHP för kommandoraden. php-fpm kan inte köra skript själv.
     */
    public static function phpBinary(): ?string
    {
        $configured = trim((string) DB::getSetting('jobs_php_binary'));
        $windows    = PHP_OS_FAMILY === 'Windows';
        $candidates = $configured !== '' ? [$configured] : [];

        if ($windows) {
            $candidates[] = PHP_BINDIR . '\\php.exe';
            $candidates[] = dirname(PHP_BINARY) . '\\php.exe';
        } else {
            $candidates[] = PHP_BINDIR . '/php';
            $candidates[] = '/usr/local/bin/php';
            $candidates[] = '/usr/bin/php';
            $candidates[] = '/usr/bin/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        }

        // I kommandoraden är PHP_BINARY rätt program
        if (PHP_SAPI === 'cli') {
            array_unshift($candidates, PHP_BINARY);
        }

        foreach ($candidates as $path) {
            if ($path !== '' && @is_file($path) && @is_executable($path) && !preg_match('/(fpm|cgi)/i', basename($path))) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Varför processen inte kan startas härifrån, eller null om det går.
     */
    public static function cannotSpawn(): ?string
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $function = PHP_OS_FAMILY === 'Windows' ? 'popen' : 'proc_open';

        if (!function_exists($function) || in_array($function, $disabled, true)) {
            return t('PHP får inte starta program ({function} är avstängd i php.ini).', ['function' => $function]);
        }

        if (self::phpBinary() === null) {
            return t('Hittar inte PHP för kommandoraden. Ange sökvägen nedan.');
        }

        return null;
    }

    /**
     * Starta processen i bakgrunden. Returnerar true om ett försök gjordes.
     */
    public static function spawn(bool $force = false): bool
    {
        $now = time();

        if (!$force && $now - (int) DB::getSetting('jobs_worker_spawned') < self::SPAWN_INTERVAL) {
            return false;
        }

        if (self::cannotSpawn() !== null) {
            return false;
        }

        DB::setSetting('jobs_worker_spawned', (string) $now);

        $php    = self::phpBinary();
        $script = APP_ROOT . '/cron/worker.php';

        try {
            if (PHP_OS_FAMILY === 'Windows') {
                pclose(popen('start "helpdesk-worker" /B "' . $php . '" "' . $script . '"', 'r'));
            } else {
                // setsid kopplar loss processen från webbservern så att den lever vidare
                $command = 'cd ' . escapeshellarg(APP_ROOT) . ' && '
                    . '(command -v setsid >/dev/null 2>&1 && exec setsid ' . escapeshellarg($php) . ' ' . escapeshellarg($script)
                    . ' || exec ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ')'
                    . ' >/dev/null 2>&1 &';

                $process = proc_open(['/bin/sh', '-c', $command], [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', '/dev/null', 'w'],
                    2 => ['file', '/dev/null', 'w'],
                ], $pipes);

                if (is_resource($process)) {
                    proc_close($process);
                }
            }
        } catch (Throwable $e) {
            DB::setSetting('jobs_worker_error', mb_substr($e->getMessage(), 0, 500));

            return false;
        }

        return true;
    }

    /**
     * Be processen att avsluta (den gör det inom några sekunder).
     */
    public static function stop(): void
    {
        DB::setSetting('jobs_worker_id', 'stopped-' . bin2hex(random_bytes(4)));
        DB::setSetting('jobs_worker_beat', '0');
    }

    // ---------------------------------------------------------
    // Själva processen (cron/worker.php)
    // ---------------------------------------------------------

    public static function loop(): void
    {
        $id      = bin2hex(random_bytes(8));
        $started = time();
        $mtime   = self::codeVersion();

        DB::setSetting('jobs_worker_id', $id);
        DB::setSetting('jobs_worker_pid', (string) getmypid());
        DB::setSetting('jobs_worker_host', mb_substr((string) gethostname(), 0, 100));
        DB::setSetting('jobs_worker_started', (string) $started);
        DB::setSetting('jobs_worker_error', null);

        while (true) {
            // En nyare process har tagit över, eller processen har stoppats
            if (DB::getSetting('jobs_worker_id') !== $id) {
                return;
            }

            // Läget ändrat så att processen inte ska köra
            if (BackgroundJobs::mode() !== 'auto') {
                self::stop();
                return;
            }

            DB::setSetting('jobs_worker_beat', (string) time());

            // Ny version installerad: starta en ny process med den nya koden
            if (self::codeVersion() !== $mtime) {
                self::spawn(true);
                return;
            }

            $lastRun = (int) DB::getSetting('jobs_last_run');

            if (time() - $lastRun >= 60 || MailSources::pushPending()) {
                BackgroundJobs::run('worker');
            }

            gc_collect_cycles();
            sleep(self::TICK);
        }
    }

    /**
     * Ändras när en ny version installeras.
     */
    private static function codeVersion(): string
    {
        clearstatcache(true, APP_ROOT . '/src/bootstrap.php');

        return (string) @filemtime(APP_ROOT . '/src/bootstrap.php');
    }
}
