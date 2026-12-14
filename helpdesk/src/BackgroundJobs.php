<?php
/**
 * Bakgrundsjobb: mailhämtning, mailkö, påminnelser, automatisk stängning m.m.
 *
 * Körs på tre sätt:
 *   worker    helpdeskens egen bakgrundsprocess (BackgroundWorker), som den startar själv
 *   cron      cron/run.php från operativsystemets cron eller worker-containern
 *   web       via vanliga sidvisningar: sidan skickar ett eget anrop till jobs.php
 *             i bakgrunden (som Nextclouds AJAX-läge), som reserv när varken
 *             processen eller cron kör.
 *
 * Ett databaslås ser till att bara en körning pågår åt gången, även när
 * webbservern och worker-containern är olika maskiner.
 */

class BackgroundJobs
{
    /** Minsta tid mellan två körningar via sidvisningar */
    public const WEB_INTERVAL = 60;

    /** Har cron kört inom denna tid räknas cron som aktivt */
    public const CRON_ACTIVE = 180;

    private const LOCK = 'helpdesk_background_jobs';

    /**
     * Läge:
     *   auto       egen bakgrundsprocess, med sidvisningar som reserv
     *   pageviews  bara sidvisningar
     *   cron       bara cron eller worker-containern
     */
    public static function mode(): string
    {
        $mode = (string) DB::getSetting('jobs_mode');

        return in_array($mode, ['pageviews', 'cron'], true) ? $mode : 'auto';
    }

    public static function cronActive(?int $now = null): bool
    {
        $now = $now ?? time();

        return $now - (int) DB::getSetting('jobs_last_cron') < self::CRON_ACTIVE;
    }

    /**
     * Ska sidan be om en körning? Billig kontroll som görs vid varje sidvisning.
     */
    public static function webEnabled(): bool
    {
        if (self::mode() === 'cron' || self::cronActive()) {
            return false;
        }

        return self::mode() === 'pageviews' || !BackgroundWorker::alive();
    }

    public static function webDue(?int $now = null): bool
    {
        $now = $now ?? time();

        return self::webEnabled() && $now - (int) DB::getSetting('jobs_last_run') >= self::WEB_INTERVAL;
    }

    /**
     * Kör alla jobb. Returnerar loggrader (tom lista om en annan körning pågår).
     */
    public static function run(string $trigger): array
    {
        if ((int) DB::value('SELECT GET_LOCK(?, 0)', [self::LOCK]) !== 1) {
            return [t('En annan körning pågår, avbryter.')];
        }

        $started = microtime(true);
        $now     = time();
        $log     = [];
        $errors  = [];

        // Spara direkt, så att samtidiga sidvisningar inte startar fler körningar
        DB::setSetting('jobs_last_run', (string) $now);

        if ($trigger === 'cron') {
            DB::setSetting('jobs_last_cron', (string) $now);
        }

        try {
            foreach (self::jobs() as $name => $job) {
                try {
                    $line = $job($now);

                    if ($line !== null && $line !== '' && $line !== []) {
                        foreach ((array) $line as $text) {
                            $log[] = $text;
                        }
                    }
                } catch (Throwable $e) {
                    $errors[] = $name . ': ' . $e->getMessage();
                    $log[]    = t('FEL vid {job}: {error}', ['job' => $name, 'error' => $e->getMessage()]);
                }
            }
        } finally {
            DB::setSetting('jobs_last_trigger', $trigger);
            DB::setSetting('jobs_last_duration', (string) round(microtime(true) - $started, 1));
            DB::setSetting('jobs_last_errors', $errors ? mb_substr(implode("\n", $errors), 0, 2000) : null);
            DB::value('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }

        return $log;
    }

    /**
     * Status för Administration → System.
     */
    public static function status(): array
    {
        return [
            'mode'     => self::mode(),
            'last_run' => (int) DB::getSetting('jobs_last_run'),
            'last_cron' => (int) DB::getSetting('jobs_last_cron'),
            'trigger'  => (string) DB::getSetting('jobs_last_trigger'),
            'duration' => (string) DB::getSetting('jobs_last_duration'),
            'errors'   => (string) DB::getSetting('jobs_last_errors'),
            'cron'     => self::cronActive(),
            'worker'   => BackgroundWorker::status(),
        ];
    }

    /**
     * Har det gått minst $seconds sedan jobbet $key senast kördes? Markerar i så fall.
     */
    private static function every(string $key, int $seconds, int $now): bool
    {
        if ($now - (int) DB::getSetting('jobs_at_' . $key) < $seconds) {
            return false;
        }

        DB::setSetting('jobs_at_' . $key, (string) $now);

        return true;
    }

    /**
     * Jobben i den ordning de körs. Varje jobb returnerar loggrader eller null.
     */
    private static function jobs(): array
    {
        return [
            t('integritetskontroll') => function (int $now) {
                return Integrity::runScheduled($now);
            },

            t('mailhämtning') => function (int $now) {
                if (!config('mail_fetch.enabled', false)
                    || (MailSources::method() === 'graph' && !MailSources::graphAvailable())
                    || !MailSources::due($now)) {
                    return null;
                }

                MailSources::markRun($now);

                return array_map(fn ($line) => t('Mail') . ': ' . $line, (new MailFetcher())->run());
            },

            t('push från Microsoft 365') => function (int $now) {
                if (!self::every('graph_push', 15 * 60, $now)) {
                    return null;
                }

                return GraphPush::ensure();
            },

            t('namnuppdatering') => function (int $now) {
                if (!self::every('placeholder_names', 15 * 60, $now)) {
                    return null;
                }

                $renamed = Users::refreshPlaceholderNames();

                return $renamed > 0 ? t('Uppdaterade namn på {count} användare.', ['count' => $renamed]) : null;
            },

            t('kryptering av e-post') => function () {
                $encrypted = Users::encryptEmails();

                return $encrypted > 0 ? t('Krypterade e-postadressen för {count} användare.', ['count' => $encrypted]) : null;
            },

            t('svarstider') => function () {
                $backfilled = Sla::backfill();

                return $backfilled > 0 ? t('Räknade fram svarstider för {count} ärenden.', ['count' => $backfilled]) : null;
            },

            t('kalenderpåminnelser') => function (int $now) {
                $sent = CalendarEvents::sendDueReminders($now);

                return $sent > 0 ? t('Skickade påminnelser om {count} kalenderhändelser.', ['count' => $sent]) : null;
            },

            t('påminnelser') => function () {
                $reminded = Schedules::sendDueReminders();

                return $reminded > 0 ? t('Skickade {count} påminnelser.', ['count' => $reminded]) : null;
            },

            t('automatisk stängning') => function () {
                $closed = Tickets::autoClose();

                return $closed > 0 ? t('Stängde {count} lösta ärenden automatiskt.', ['count' => $closed]) : null;
            },

            t('väntar på svar') => function () {
                $pending = Tickets::processPending();

                if ($pending['reminded'] === 0 && $pending['closed'] === 0) {
                    return null;
                }

                return t('Väntar på svar: {reminded} påminnelser, {closed} stängda.', $pending);
            },

            // En gång per natt, efter 03:00
            t('rensning') => function (int $now) {
                if ((int) date('G', $now) < 3 || DB::getSetting('jobs_cleanup_day') === date('Y-m-d', $now)) {
                    return null;
                }

                DB::setSetting('jobs_cleanup_day', date('Y-m-d', $now));
                Notifications::cleanup(90);
                Attachments::cleanupPending(24);

                return null;
            },

            t('versionskontroll') => function () {
                $release = Updater::autoCheck();

                if ($release && version_compare($release['version'], APP_VERSION, '>')) {
                    return t('Ny version finns: {version}', ['version' => $release['version']]);
                }

                return null;
            },

            t('utskick') => function () {
                $sent = Mailer::processQueue(100);

                return $sent > 0 ? t('Skickade {count} mail.', ['count' => $sent]) : null;
            },
        ];
    }
}
