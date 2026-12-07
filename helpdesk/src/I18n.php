<?php
/**
 * Översättning. Svenska är grundspråket och står direkt i koden:
 *
 *     t('Nytt ärende')                       -> "New ticket" på engelska
 *     t('Ärende #{id} skapat', ['id' => 5])  -> platshållare i {klamrar}
 *
 * Ordlistor ligger i lang/<kod>.php och mappar svensk text till översättning.
 * Saknas en översättning visas den svenska texten.
 *
 * Språket väljs i ordningen: användarens val på profilen, standardspråket
 * under Administration -> System, svenska.
 */

class I18n
{
    public const LANGUAGES = [
        'sv' => 'Svenska',
        'en' => 'English',
    ];

    private static ?string $locale = null;

    /** @var array<string, array<string, string>> */
    private static array $dictionaries = [];

    /**
     * Standardspråk för hela installationen.
     */
    public static function defaultLanguage(): string
    {
        try {
            $language = (string) DB::getSetting('language');
        } catch (Throwable $e) {
            $language = '';
        }

        if ($language === '') {
            $language = (string) config('app.language', 'sv');
        }

        return isset(self::LANGUAGES[$language]) ? $language : 'sv';
    }

    /**
     * Språket för en viss användare (t.ex. mottagaren av ett mail).
     */
    public static function forUser(?array $user): string
    {
        $language = (string) ($user['language'] ?? '');

        return isset(self::LANGUAGES[$language]) ? $language : self::defaultLanguage();
    }

    /**
     * Språket för den här förfrågan.
     */
    public static function locale(): string
    {
        if (self::$locale === null) {
            $user = null;

            try {
                $user = session_status() === PHP_SESSION_ACTIVE ? Auth::user() : null;
            } catch (Throwable $e) {
                $user = null;
            }

            self::$locale = self::forUser($user);
        }

        return self::$locale;
    }

    public static function setLocale(string $language): void
    {
        self::$locale = isset(self::LANGUAGES[$language]) ? $language : 'sv';
    }

    /**
     * Kör kod på ett annat språk, t.ex. när ett mail byggs för en mottagare.
     */
    public static function with(string $language, callable $callback): mixed
    {
        $previous = self::$locale;
        self::setLocale($language);

        try {
            return $callback();
        } finally {
            self::$locale = $previous;
        }
    }

    public static function translate(string $text, array $vars = []): string
    {
        $language = self::locale();

        if ($language !== 'sv') {
            $text = self::dictionary($language)[$text] ?? $text;
        }

        if ($vars) {
            $replace = [];

            foreach ($vars as $key => $value) {
                $replace['{' . $key . '}'] = (string) $value;
            }

            $text = strtr($text, $replace);
        }

        return $text;
    }

    /**
     * Översättningar som JavaScript behöver (lang/<kod>.js.php).
     */
    public static function jsDictionary(): array
    {
        $language = self::locale();

        if ($language === 'sv') {
            return [];
        }

        $file = APP_ROOT . '/lang/' . $language . '.js.php';

        if (!is_file($file)) {
            return [];
        }

        $keys = require $file;
        $all  = self::dictionary($language);

        return array_intersect_key($all, array_flip($keys));
    }

    private static function dictionary(string $language): array
    {
        if (!isset(self::$dictionaries[$language])) {
            $file = APP_ROOT . '/lang/' . $language . '.php';
            self::$dictionaries[$language] = is_file($file) ? (array) require $file : [];
        }

        return self::$dictionaries[$language];
    }
}

/**
 * Översätt en text. Svenska texten är nyckeln.
 */
function t(string $text, array $vars = []): string
{
    return I18n::translate($text, $vars);
}
