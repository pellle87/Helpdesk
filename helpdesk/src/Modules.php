<?php
/**
 * Moduler som kan slås på och av under Administration → Moduler.
 * En avstängd modul syns inte någonstans i helpdesken.
 */

class Modules
{
    /** Nyckel => inställning i settings (värdet '0' = av, allt annat = på) */
    private const SETTINGS = [
        'time'    => 'time_tracking_enabled',
        'sla'     => 'sla_enabled',
        'fortnox' => 'fortnox_enabled',
        'catalog' => 'catalog_enabled',
        'm365'    => 'm365_module_enabled',
    ];

    /** Moduler som kräver en annan modul */
    private const REQUIRES = [
        'fortnox' => 'time',
    ];

    public static function exists(string $key): bool
    {
        return isset(self::SETTINGS[$key]);
    }

    /**
     * Påslagen, och påslagen även för modulen den bygger på.
     */
    public static function enabled(string $key): bool
    {
        if (!self::exists($key) || DB::getSetting(self::SETTINGS[$key]) === '0') {
            return false;
        }

        $required = self::REQUIRES[$key] ?? null;

        return $required === null || self::enabled($required);
    }

    /**
     * Modulens egen inställning, oavsett om modulen den bygger på är av.
     */
    public static function switchedOn(string $key): bool
    {
        return self::exists($key) && DB::getSetting(self::SETTINGS[$key]) !== '0';
    }

    public static function set(string $key, bool $on): void
    {
        if (!self::exists($key)) {
            throw new InvalidArgumentException('Okänd modul.');
        }

        DB::setSetting(self::SETTINGS[$key], $on ? '1' : '0');

        // Svarstiderna räknas om när modulen slås på igen
        if ($key === 'sla' && $on) {
            Sla::refreshOpen();
        }
    }

    /**
     * Skäl att inte få stänga av modulen, eller null.
     * Microsoft 365 får inte stängas av av en admin som själv bara kan logga in den vägen.
     */
    public static function blockedOff(string $key, array $user): ?string
    {
        if ($key === 'm365' && $user['auth_source'] === 'm365' && empty($user['password_hash'])) {
            return t('Du loggar in med Microsoft 365 och skulle låsa ute dig själv. Logga in med ett lokalt administratörskonto för att avaktivera modulen.');
        }

        return null;
    }

    /**
     * Varningar som visas innan modulen stängs av.
     */
    public static function warnings(string $key): array
    {
        if ($key !== 'm365') {
            return [];
        }

        $warnings = [];
        $users    = (int) DB::value("SELECT COUNT(*) FROM users WHERE auth_source = 'm365' AND is_active = 1 AND password_hash IS NULL");

        if ($users > 0) {
            $warnings[] = t('{count} aktiva användare loggar bara in med Microsoft 365 och kan inte logga in när modulen är avaktiverad.', ['count' => $users]);
        }

        if (config('mail.driver', 'none') === 'graph') {
            $warnings[] = t('Mail skickas via Microsoft 365 (Graph). Byt till SMTP under Administration → E-post, annars skickas inga mail.');
        }

        if (config('mail_fetch.enabled', false)) {
            $warnings[] = t('Mailhämtningen från brevlådan stannar.');
        }

        return $warnings;
    }

    public static function requires(string $key): ?string
    {
        return self::REQUIRES[$key] ?? null;
    }

    /**
     * Alla moduler med namn, beskrivning och inställningssida.
     */
    public static function all(): array
    {
        return [
            'time' => [
                'name'        => t('Tidrapportering'),
                'description' => t('Operatörer anger tid och en anteckning på ärenden. Tidrapporten visar tid per bolag och operatör och kan exporteras som debiteringsunderlag.'),
                'path'        => 'admin/module_time.php',
            ],
            'sla' => [
                'name'        => t('Svarstider (SLA)'),
                'description' => t('Mål för första svar och lösning per prioritet. Tid kvar visas i ärendelistan och utfallet i rapporterna.'),
                'path'        => 'admin/module_sla.php',
            ],
            'fortnox' => [
                'name'        => 'Fortnox',
                'description' => t('Skapar fakturautkast i Fortnox av den rapporterade tiden, ett per bolag.'),
                'path'        => 'admin/fortnox.php',
            ],
            'm365' => [
                'name'        => t('Microsoft 365'),
                'description' => t('Inloggning med Microsoft 365, mailhämtning och utskick via Graph, roller och grupper från Entra ID.'),
                'path'        => 'admin/m365.php',
            ],
            'catalog' => [
                'name'        => t('Beställningskatalog'),
                'description' => t('Användare beställer artiklar, till exempel hårdvara och licenser, från en katalog. Beställningen blir ett ärende.'),
                'path'        => 'admin/catalog.php',
            ],
        ];
    }
}
