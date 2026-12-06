<?php
/**
 * Kryptering av hemligheter som lagras i databasen (client secret, SMTP-lösenord, tokens).
 *
 * Nyckeln (32 byte) hämtas i den här ordningen:
 *   1. Miljövariabeln HELPDESK_SECRET_KEY (base64), t.ex. i Docker
 *   2. Filen storage/secret.key, som skapas automatiskt första gången (rättigheter 0600)
 *
 * Krypteringen är XChaCha20-Poly1305 (libsodium), vilket både döljer och skyddar
 * mot ändring. Krypterade värden börjar med "enc:v1:".
 *
 * Utan nyckeln går värdena inte att läsa. Byt inte nyckel utan att spara om hemligheterna.
 */

class Secrets
{
    private const PREFIX = 'enc:v1:';

    private static ?string $key = null;

    public static function keyFile(): string
    {
        return APP_ROOT . '/storage/secret.key';
    }

    /**
     * Krypteringsnyckeln. Skapas om den saknas.
     */
    private static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }

        $fromEnv = getenv('HELPDESK_SECRET_KEY');

        if (is_string($fromEnv) && $fromEnv !== '') {
            $key = base64_decode($fromEnv, true);

            if ($key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                throw new RuntimeException('HELPDESK_SECRET_KEY måste vara 32 byte i base64 (t.ex. openssl rand -base64 32).');
            }

            return self::$key = $key;
        }

        $file = self::keyFile();

        if (is_file($file)) {
            $key = base64_decode(trim((string) file_get_contents($file)), true);

            if ($key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                throw new RuntimeException('Nyckelfilen ' . $file . ' är skadad.');
            }

            return self::$key = $key;
        }

        // Första gången: skapa nyckel med rättigheter bara för webbserverns användare
        $key = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();

        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Kan inte skapa mappen för nyckeln: ' . $dir);
        }

        $old = umask(0077);
        $ok  = @file_put_contents($file, base64_encode($key) . "\n", LOCK_EX);
        umask($old);

        if ($ok === false) {
            throw new RuntimeException('Kan inte spara krypteringsnyckeln i ' . $file . '. Kontrollera skrivrätten till storage/.');
        }

        @chmod($file, 0600);

        return self::$key = $key;
    }

    public static function isEncrypted(?string $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

    public static function encrypt(string $plain): string
    {
        $nonce  = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, self::PREFIX, $nonce, self::key());

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    /**
     * Dekryptera. Okrypterade värden (äldre data) returneras som de är.
     */
    public static function decrypt(?string $value): ?string
    {
        if ($value === null || !self::isEncrypted($value)) {
            return $value;
        }

        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        $len = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

        if ($raw === false || strlen($raw) <= $len) {
            throw new RuntimeException('Ett krypterat värde är skadat.');
        }

        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, $len),
            self::PREFIX,
            substr($raw, 0, $len),
            self::key()
        );

        if ($plain === false) {
            throw new RuntimeException('Kunde inte dekryptera ett värde. Har krypteringsnyckeln bytts?');
        }

        return $plain;
    }

    // ---------------------------------------------------------
    // Krypterade inställningar i settings-tabellen
    // ---------------------------------------------------------

    public static function setSetting(string $key, ?string $plain): void
    {
        DB::setSetting($key, ($plain === null || $plain === '') ? null : self::encrypt($plain));
    }

    public static function getSetting(string $key): ?string
    {
        return self::decrypt(DB::getSetting($key));
    }
}
