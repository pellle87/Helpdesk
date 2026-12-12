<?php
/**
 * Inställningar som görs i webbgränssnittet (Administration).
 *
 * Värdena sparas i tabellen settings med nyckeln "cfg:<namn>" och går före
 * motsvarande värde i config.php. Hemligheter krypteras med Secrets.
 * config() i helpers.php läser härifrån automatiskt, så övrig kod behöver inte ändras.
 */

class AppSettings
{
    /**
     * Inställningar som får ändras i webbgränssnittet: namn => typ.
     * Typer: string, secret, bool, int
     */
    public const FIELDS = [
        'app.name'                      => 'string',

        'm365.tenant_id'                => 'string',
        'm365.client_id'                => 'string',
        'm365.client_secret'            => 'secret',
        'm365.login_enabled'            => 'bool',

        'mail_fetch.enabled'            => 'bool',
        'mail_fetch.method'             => 'string',
        'mail_fetch.interval'           => 'int',
        'mail_fetch.push'               => 'bool',
        'mail_fetch.host'               => 'string',
        'mail_fetch.port'               => 'int',
        'mail_fetch.encryption'         => 'string',
        'mail_fetch.username'           => 'string',
        'mail_fetch.password'           => 'secret',
        'mail_fetch.folder'             => 'string',
        'mail_fetch.pop3_delete'        => 'bool',
        'mail_fetch.mailbox'            => 'string',
        'mail_fetch.processed_folder'   => 'string',
        'mail_fetch.create_unknown_users' => 'bool',
        'mail_fetch.batch_size'         => 'int',

        'mail.driver'                   => 'string',
        'mail.from_email'               => 'string',
        'mail.from_name'                => 'string',
        'mail.send_on_request'          => 'bool',
        'mail.smtp.host'                => 'string',
        'mail.smtp.port'                => 'int',
        'mail.smtp.encryption'          => 'string',
        'mail.smtp.username'            => 'string',
        'mail.smtp.password'            => 'secret',
    ];

    private static ?array $values = null;

    /**
     * Har webbgränssnittet ett värde för nyckeln? Används av config().
     */
    public static function has(string $key): bool
    {
        return isset(self::FIELDS[$key]) && array_key_exists($key, self::load());
    }

    public static function get(string $key): mixed
    {
        return self::load()[$key] ?? null;
    }

    /**
     * Läs alla sparade värden en gång per anrop.
     */
    private static function load(): array
    {
        if (self::$values !== null) {
            return self::$values;
        }

        self::$values = [];

        try {
            $rows = DB::all("SELECT k, v FROM settings WHERE k LIKE 'cfg:%'");
        } catch (Throwable $e) {
            // Databasen finns inte än (installation) eller svarar inte: använd config.php
            return self::$values;
        }

        foreach ($rows as $row) {
            $key = substr($row['k'], 4);

            if (!isset(self::FIELDS[$key]) || $row['v'] === null) {
                continue;
            }

            try {
                self::$values[$key] = self::cast(self::FIELDS[$key], (string) $row['v']);
            } catch (Throwable $e) {
                error_log('Helpdesk: kunde inte läsa inställningen ' . $key . ': ' . $e->getMessage());
            }
        }

        return self::$values;
    }

    private static function cast(string $type, string $raw): mixed
    {
        return match ($type) {
            'secret' => Secrets::decrypt($raw),
            'bool'   => $raw === '1',
            'int'    => (int) $raw,
            default  => $raw,
        };
    }

    /**
     * Spara flera värden. Tomma hemligheter betyder "behåll nuvarande".
     */
    public static function save(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!isset(self::FIELDS[$key])) {
                continue;
            }

            $type = self::FIELDS[$key];

            if ($type === 'secret') {
                if ($value === null || $value === '') {
                    continue;
                }

                DB::setSetting('cfg:' . $key, Secrets::encrypt((string) $value));
                continue;
            }

            $stored = match ($type) {
                'bool'  => $value ? '1' : '0',
                'int'   => (string) (int) $value,
                default => trim((string) $value),
            };

            DB::setSetting('cfg:' . $key, $stored);
        }

        self::$values = null;
    }

    public static function clear(string $key): void
    {
        DB::query('DELETE FROM settings WHERE k = ?', ['cfg:' . $key]);
        self::$values = null;
    }

    /**
     * Finns en hemlighet sparad (i webbgränssnittet eller config.php)?
     */
    public static function secretIsSet(string $key): bool
    {
        return (string) config($key, '') !== '';
    }

    /**
     * Kommer värdet från config.php i stället för webbgränssnittet?
     */
    public static function fromConfigFile(string $key): bool
    {
        return !self::has($key) && config($key) !== null && config($key) !== '';
    }
}
