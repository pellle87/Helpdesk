<?php
/**
 * Skydd mot lösenordsgissning.
 *
 * Misslyckade inloggningar sparas i databasen per konto (e-post) och per IP-adress.
 * Efter för många misslyckade försök spärras inloggning med lösenord en stund.
 * Passkeys, Microsoft 365 och SAML påverkas inte.
 */

class LoginThrottle
{
    // Per konto: 5 misslyckade försök på 15 minuter
    private const MAX_PER_ACCOUNT = 5;

    // Per IP-adress: 30 misslyckade försök på 15 minuter (högre, eftersom flera kan dela adress bakom NAT/proxy)
    private const MAX_PER_IP = 30;

    private const WINDOW_MINUTES = 15;

    public static function ip(): string
    {
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    }

    public static function isBlocked(string $email): bool
    {
        try {
            $since = date('Y-m-d H:i:s', time() - self::WINDOW_MINUTES * 60);

            $perAccount = (int) DB::value(
                'SELECT COUNT(*) FROM login_attempts WHERE email = ? AND created_at > ?',
                [$email, $since]
            );

            $perIp = (int) DB::value(
                'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at > ?',
                [self::ip(), $since]
            );

            return $perAccount >= self::MAX_PER_ACCOUNT || $perIp >= self::MAX_PER_IP;
        } catch (Throwable $e) {
            // Tabellen saknas om databasen inte är migrerad än
            return false;
        }
    }

    public static function fail(string $email): void
    {
        try {
            DB::insert('login_attempts', [
                'email'      => mb_substr($email, 0, 255),
                'ip'         => self::ip(),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            // Städa gamla rader ibland
            if (random_int(1, 50) === 1) {
                DB::query('DELETE FROM login_attempts WHERE created_at < ?', [date('Y-m-d H:i:s', time() - 86400)]);
            }
        } catch (Throwable $e) {
            error_log('Helpdesk: kunde inte spara inloggningsförsök: ' . $e->getMessage());
        }
    }

    public static function clear(string $email): void
    {
        try {
            DB::query('DELETE FROM login_attempts WHERE email = ?', [$email]);
        } catch (Throwable $e) {
            // Ingen åtgärd
        }
    }
}
