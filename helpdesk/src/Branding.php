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

    // Bakgrunder skalas ned till den här bredden och sparas som JPEG, loggan till LOGO_MAX
    private const BACKGROUND_MAX = 2560;
    private const LOGO_MAX       = 1000;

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

        if ($file['size'] > image_upload_limit()) {
            throw new InvalidArgumentException(t('Bilden är för stor (max {size}).', ['size' => format_megabytes(image_upload_limit())]));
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

        // Mindre fil laddar snabbare. Misslyckas det behålls originalet.
        $name = self::optimize($key, $name);

        self::remove($key);
        DB::setSetting(self::IMAGES[$key], $name);
    }

    /**
     * Skala ned en bild så att sidorna laddar snabbt (kräver GD).
     * Bakgrunder: högst BACKGROUND_MAX px bred, JPEG. Loggan: högst LOGO_MAX px, samma format.
     * Returnerar det nya filnamnet, eller det gamla om inget behövde göras.
     */
    public static function optimize(string $key, string $name): string
    {
        $path = self::dir() . '/' . $name;
        $info = @getimagesize($path);

        if (!function_exists('imagecreatetruecolor') || $info === false || $info['mime'] === 'image/gif') {
            return $name;
        }

        $isLogo   = $key === 'logo';
        $max      = $isLogo ? self::LOGO_MAX : self::BACKGROUND_MAX;
        [$width, $height] = $info;
        $tooLarge = max($width, $height) > $max;

        // En bakgrund som redan är liten och i JPEG behöver inte göras om
        if (!$tooLarge && ($isLogo || ($info['mime'] === 'image/jpeg' && filesize($path) < 1024 * 1024))) {
            return $name;
        }

        // Stora bilder kräver mycket minne när de packas upp
        @ini_set('memory_limit', '512M');

        $source = match ($info['mime']) {
            'image/png'  => @imagecreatefrompng($path),
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default      => false,
        };

        if (!$source) {
            return $name;
        }

        $scale     = $tooLarge ? $max / max($width, $height) : 1;
        $newWidth  = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $target    = imagecreatetruecolor($newWidth, $newHeight);

        // Loggan behåller genomskinlighet
        if ($isLogo) {
            imagealphablending($target, false);
            imagesavealpha($target, true);
        }

        imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($source);

        $ext     = $isLogo ? (self::MIME[$info['mime']] ?? 'png') : 'jpg';
        $newName = $key . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
        $newPath = self::dir() . '/' . $newName;

        $saved = match ($ext) {
            'jpg'   => imagejpeg($target, $newPath, 82),
            'webp'  => function_exists('imagewebp') && imagewebp($target, $newPath, 85),
            default => imagepng($target, $newPath, 8),
        };

        imagedestroy($target);

        if (!$saved || !is_file($newPath)) {
            @unlink($newPath);
            return $name;
        }

        // Blev den inte mindre behålls originalet
        if (!$tooLarge && filesize($newPath) >= filesize($path)) {
            @unlink($newPath);
            return $name;
        }

        @unlink($path);

        return $newName;
    }

    /**
     * Gör om bilder som laddades upp innan de krympdes automatiskt.
     */
    public static function optimizeExisting(): void
    {
        foreach (array_keys(self::IMAGES) as $key) {
            $file = self::image($key);

            if ($file === null) {
                continue;
            }

            $optimized = self::optimize($key, $file);

            if ($optimized !== $file) {
                DB::setSetting(self::IMAGES[$key], $optimized);
            }
        }
    }

    /**
     * Förladdning av bakgrunden, så att webbläsaren hämtar den direkt
     * i stället för först när stilarna är inlästa.
     */
    public static function preload(bool $loggedIn): string
    {
        $background = $loggedIn ? self::imageUrl('app_bg') : (self::imageUrl('login_bg') ?? self::imageUrl('app_bg'));

        return $background ? '<link rel="preload" as="image" href="' . h($background) . '" fetchpriority="high">' : '';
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
            // Monokai och Nord har egna accentfärger och behåller dem
            $css[] = ':root, [data-theme="light"], [data-theme="dark"], [data-theme="black"], [data-theme="auto"] {'
                . ' --primary: ' . $color . ';'
                . ' --staff-line: ' . $color . ';'
                . ' --primary-hover: color-mix(in srgb, ' . $color . ' 82%, #000); }';
            $css[] = '[data-theme="dark"], [data-theme="black"] { --primary-hover: color-mix(in srgb, ' . $color . ' 75%, #fff); }';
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
