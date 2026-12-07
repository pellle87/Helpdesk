<?php
/**
 * Varumärke: namn, logga, färg och bakgrundsbilder.
 *
 * Bilderna sparas i storage/branding (utanför webbroten) och visas via
 * branding.php, som inte kräver inloggning eftersom inloggningssidan använder dem.
 * SVG tillåts inte, eftersom en SVG kan innehålla skript.
 */

class Branding
{
    /** Bildtyper som kan laddas upp: nyckel => inställning */
    public const IMAGES = [
        'logo'     => 'brand_logo',
        'login_bg' => 'brand_login_bg',
        'app_bg'   => 'brand_app_bg',
    ];

    private const MIME = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    private const MAX_BYTES = 8 * 1024 * 1024;

    public static function dir(): string
    {
        return APP_ROOT . '/storage/branding';
    }

    /**
     * Filnamnet för en bild, eller null om ingen är uppladdad.
     */
    public static function image(string $key): ?string
    {
        if (!isset(self::IMAGES[$key])) {
            return null;
        }

        $file = (string) DB::getSetting(self::IMAGES[$key]);

        return $file !== '' && is_file(self::dir() . '/' . $file) ? $file : null;
    }

    /**
     * Adress till en bild. Filnamnet följer med så att webbläsaren hämtar nytt när bilden byts.
     */
    public static function imageUrl(string $key): ?string
    {
        $file = self::image($key);

        return $file ? url('branding.php', ['f' => $key, 'v' => substr(md5($file), 0, 8)]) : null;
    }

    /**
     * Spara en uppladdad bild. Den gamla tas bort.
     */
    public static function upload(string $key, array $file): void
    {
        if (!isset(self::IMAGES[$key])) {
            throw new InvalidArgumentException(t('Okänd bild.'));
        }

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException(t('Bilden kunde inte laddas upp.'));
        }

        if ($file['size'] > self::MAX_BYTES) {
            throw new InvalidArgumentException(t('Bilden är för stor (max 8 MB).'));
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';

        if (!isset(self::MIME[$mime]) || @getimagesize($file['tmp_name']) === false) {
            throw new InvalidArgumentException(t('Filen är inte en bild (PNG, JPG, GIF eller WebP).'));
        }

        if (!is_dir(self::dir()) && !mkdir(self::dir(), 0750, true) && !is_dir(self::dir())) {
            throw new RuntimeException(t('Kan inte skapa mappen') . ' storage/branding');
        }

        $name = $key . '-' . bin2hex(random_bytes(6)) . '.' . self::MIME[$mime];

        if (!move_uploaded_file($file['tmp_name'], self::dir() . '/' . $name)) {
            throw new RuntimeException(t('Bilden kunde inte sparas.'));
        }

        self::remove($key);
        DB::setSetting(self::IMAGES[$key], $name);
    }

    public static function remove(string $key): void
    {
        $old = self::image($key);

        if ($old) {
            @unlink(self::dir() . '/' . $old);
        }

        if (isset(self::IMAGES[$key])) {
            DB::setSetting(self::IMAGES[$key], '');
        }
    }

    /**
     * Huvudfärg (#rrggbb) eller null för standardfärgen.
     */
    public static function color(): ?string
    {
        $color = strtolower((string) DB::getSetting('brand_color'));

        return preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : null;
    }

    /**
     * Hur mycket bakgrundsbilden tonas ner (0-90 %), så att texten går att läsa.
     */
    public static function dim(): int
    {
        $dim = DB::getSetting('brand_dim');

        return $dim === null || $dim === '' ? 60 : max(0, min(90, (int) $dim));
    }

    public static function logoInMenu(): bool
    {
        return DB::getSetting('brand_logo_menu') === '1';
    }

    /**
     * Stilar för färg och bakgrund, läggs i <head>.
     */
    public static function style(bool $loggedIn): string
    {
        $css   = [];
        $color = self::color();

        if ($color) {
            $css[] = ':root, [data-theme="light"], [data-theme="dark"], [data-theme="auto"] {'
                . ' --primary: ' . $color . ';'
                . ' --staff-line: ' . $color . ';'
                . ' --primary-hover: color-mix(in srgb, ' . $color . ' 82%, #000); }';
            $css[] = '[data-theme="dark"] { --primary-hover: color-mix(in srgb, ' . $color . ' 75%, #fff); }';
        }

        $background = $loggedIn ? self::imageUrl('app_bg') : (self::imageUrl('login_bg') ?? self::imageUrl('app_bg'));

        if ($background) {
            $css[] = 'body.has-bg { background-image: url("' . $background . '"); }';
            $css[] = 'body.has-bg::before { opacity: ' . number_format(self::dim() / 100, 2, '.', '') . '; }';
        }

        return $css ? "<style>\n" . implode("\n", $css) . "\n</style>" : '';
    }

    public static function hasBackground(bool $loggedIn): bool
    {
        return $loggedIn
            ? self::image('app_bg') !== null
            : (self::image('login_bg') ?? self::image('app_bg')) !== null;
    }

    /**
     * Loggan överst i inloggningsrutan.
     */
    public static function loginLogo(): string
    {
        $url = self::imageUrl('logo');

        return $url ? '<img class="login-logo" src="' . h($url) . '" alt="' . h(config('app.name', 'Helpdesk')) . '">' : '';
    }
}
