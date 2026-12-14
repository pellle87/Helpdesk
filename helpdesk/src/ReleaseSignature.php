<?php
/**
 * Signerade releaser.
 *
 * Varje release-zip signeras i releaseflödet (tools/sign-release.mjs) med två nycklar:
 * Ed25519 (klassisk) och ML-DSA-65 (post-kvant, FIPS 204). Signaturen ligger i
 * <zip>.sig bredvid zip-filen. Den signerade texten är
 * "helpdesk-release:v1:<filnamn>:<sha256 av zip-filen i hex>".
 *
 * Ed25519 måste alltid stämma. ML-DSA-65 kontrolleras med openssl-kommandot när
 * OpenSSL 3.5 eller nyare finns; annars visas den som "inte kontrollerad".
 */
class ReleaseSignature
{
    private const KEY_DIR = APP_ROOT . '/keys';

    /**
     * Kontrollera en nedladdad release. Kastar RuntimeException om den inte får installeras.
     *
     * @return string[] Vad som kontrollerades, t.ex. ["Ed25519 ✔", "ML-DSA-65 ✔"]
     */
    public static function verify(string $zipPath, string $zipName, string $sigJson): array
    {
        $signature = json_decode($sigJson, true);

        if (!is_array($signature) || ($signature['format'] ?? '') !== 'helpdesk-release-sig/1') {
            throw new RuntimeException(t('Signaturfilen är ogiltig.'));
        }

        if (($signature['file'] ?? '') !== $zipName) {
            throw new RuntimeException(t('Signaturen gäller en annan fil.'));
        }

        $sha256 = hash_file('sha256', $zipPath);

        if (!hash_equals((string) ($signature['sha256'] ?? ''), $sha256)) {
            throw new RuntimeException(t('Zip-filen stämmer inte med signaturen (SHA-256 skiljer sig).'));
        }

        $message    = 'helpdesk-release:v1:' . $zipName . ':' . $sha256;
        $ed25519Pem = @file_get_contents(self::KEY_DIR . '/release-ed25519.pub.pem');
        $mldsaPem   = @file_get_contents(self::KEY_DIR . '/release-mldsa65.pub.pem');

        if (!$ed25519Pem || !$mldsaPem) {
            throw new RuntimeException(t('De publika signeringsnycklarna saknas i keys/.'));
        }

        if (!self::canVerifyEd25519()) {
            throw new RuntimeException(t('Signaturen kan inte kontrolleras: PHP saknar sodium och openssl-kommandot finns inte. Ladda ner zip-filen och ladda upp den manuellt.'));
        }

        $ed25519 = (string) base64_decode((string) ($signature['ed25519'] ?? ''), true);

        if (!self::verifyEd25519($ed25519Pem, $message, $ed25519)) {
            throw new RuntimeException(t('Ed25519-signaturen är ogiltig. Uppdateringen stoppades.'));
        }

        $info = ['Ed25519 ✔'];

        if (self::canVerifyMlDsa()) {
            $mldsa = (string) base64_decode((string) ($signature['mldsa65'] ?? ''), true);

            if (!self::cliVerify($mldsaPem, $message, $mldsa)) {
                throw new RuntimeException(t('ML-DSA-65-signaturen (post-kvant) är ogiltig. Uppdateringen stoppades.'));
            }

            $info[] = 'ML-DSA-65 ✔';
        } else {
            $info[] = 'ML-DSA-65 ' . t('inte kontrollerad (kräver OpenSSL 3.5)');
        }

        $info[] = 'SHA-256 ' . substr($sha256, 0, 16) . '…';

        return $info;
    }

    /**
     * Kontrollera Ed25519- och ML-DSA-65-signaturen för ett meddelande.
     * Kastar RuntimeException om någon signatur är ogiltig.
     *
     * @return string[] Vad som kontrollerades, t.ex. ["Ed25519 ✔", "ML-DSA-65 ✔"]
     */
    public static function verifyMessage(string $message, string $ed25519Base64, string $mldsaBase64): array
    {
        $ed25519Pem = @file_get_contents(self::KEY_DIR . '/release-ed25519.pub.pem');
        $mldsaPem   = @file_get_contents(self::KEY_DIR . '/release-mldsa65.pub.pem');

        if (!$ed25519Pem || !$mldsaPem) {
            throw new RuntimeException(t('De publika signeringsnycklarna saknas i keys/.'));
        }

        if (!self::canVerifyEd25519()) {
            throw new RuntimeException(t('Signaturen kan inte kontrolleras: PHP saknar sodium och openssl-kommandot finns inte.'));
        }

        if (!self::verifyEd25519($ed25519Pem, $message, (string) base64_decode($ed25519Base64, true))) {
            throw new RuntimeException(t('Ed25519-signaturen är ogiltig.'));
        }

        $info = ['Ed25519 ✔'];

        if (self::canVerifyMlDsa()) {
            if (!self::cliVerify($mldsaPem, $message, (string) base64_decode($mldsaBase64, true))) {
                throw new RuntimeException(t('ML-DSA-65-signaturen (post-kvant) är ogiltig.'));
            }

            $info[] = 'ML-DSA-65 ✔';
        } else {
            $info[] = 'ML-DSA-65 ' . t('inte kontrollerad (kräver OpenSSL 3.5)');
        }

        return $info;
    }

    public static function canVerifyEd25519(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached') || self::cliVersion() !== '';
    }

    public static function canVerifyMlDsa(): bool
    {
        $version = self::cliVersion();

        return $version !== '' && version_compare($version, '3.5.0', '>=');
    }

    /**
     * Versionen av openssl-kommandot, t.ex. "3.5.1", eller '' om det inte finns.
     */
    public static function cliVersion(): string
    {
        static $version = null;

        if ($version !== null) {
            return $version;
        }

        $version = '';
        $output  = self::run(['openssl', 'version'], $exitCode);

        if ($output !== null && preg_match('/OpenSSL\s+([0-9]+\.[0-9]+\.[0-9]+)/', $output, $m)) {
            $version = $m[1];
        }

        return $version;
    }

    /**
     * TLS-biblioteket som curl använder, t.ex. "OpenSSL/3.5.1".
     */
    public static function tlsLibrary(): string
    {
        return function_exists('curl_version') ? (string) (curl_version()['ssl_version'] ?? '') : '';
    }

    /**
     * Klarar utgående HTTPS kvantsäker nyckelutväxling (X25519MLKEM768)?
     */
    public static function postQuantumTls(): bool
    {
        return (bool) preg_match('~OpenSSL/([0-9.]+)~', self::tlsLibrary(), $m)
            && version_compare($m[1], '3.5.0', '>=');
    }

    // Ed25519 med libsodium, annars openssl-kommandot
    private static function verifyEd25519(string $publicPem, string $message, string $signature): bool
    {
        if (function_exists('sodium_crypto_sign_verify_detached')) {
            $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $publicPem), true);

            // SubjectPublicKeyInfo för Ed25519: 12 byte huvud + 32 byte nyckel
            if ($der === false || strlen($der) !== 44 || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
                return false;
            }

            return sodium_crypto_sign_verify_detached($signature, $message, substr($der, 12));
        }

        return self::cliVerify($publicPem, $message, $signature);
    }

    // Kontrollera en signatur med "openssl pkeyutl -verify -rawin"
    private static function cliVerify(string $publicPem, string $message, string $signature): bool
    {
        $dir  = sys_get_temp_dir();
        $key  = tempnam($dir, 'hdk');
        $msg  = tempnam($dir, 'hdm');
        $sig  = tempnam($dir, 'hds');

        file_put_contents($key, $publicPem);
        file_put_contents($msg, $message);
        file_put_contents($sig, $signature);

        $output = self::run(
            ['openssl', 'pkeyutl', '-verify', '-pubin', '-inkey', $key, '-rawin', '-in', $msg, '-sigfile', $sig],
            $exitCode
        );

        @unlink($key);
        @unlink($msg);
        @unlink($sig);

        return $exitCode === 0 && $output !== null && stripos($output, 'Signature Verified Successfully') !== false;
    }

    /**
     * Kör ett kommando utan skal. Returnerar utdata eller null om det inte gick att starta.
     */
    private static function run(array $command, ?int &$exitCode): ?string
    {
        $exitCode = -1;

        if (!function_exists('proc_open')) {
            return null;
        }

        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return null;
        }

        $output = (string) stream_get_contents($pipes[1]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return $output;
    }
}
