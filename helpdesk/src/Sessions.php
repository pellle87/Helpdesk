<?php
/**
 * Inloggade sessioner per användare, så att man under Min profil kan se var man är
 * inloggad och logga ut en enskild enhet.
 *
 * Sessionen har en slumpad nyckel i $_SESSION; databasen sparar bara dess SHA-256.
 * Tas raden bort slutar sessionen gälla vid nästa sidvisning.
 */

class Sessions
{
    /**
     * Uppdatera "senast aktiv" högst så här ofta (sekunder).
     */
    private const TOUCH_INTERVAL = 60;

    /**
     * Registrera en ny inloggning. Anropas från Auth::login().
     */
    public static function start(int $userId): void
    {
        $token = bin2hex(random_bytes(32));

        try {
            DB::insert('user_sessions', [
                'user_id'      => $userId,
                'token_hash'   => hash('sha256', $token),
                'ip'           => self::ip(),
                'user_agent'   => self::userAgent(),
                'created_at'   => date('Y-m-d H:i:s'),
                'last_seen_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            // Tabellen saknas om databasen inte är migrerad än
            error_log('Helpdesk: kunde inte spara sessionen: ' . $e->getMessage());
            return;
        }

        $_SESSION['session_token'] = $token;
        $_SESSION['session_touch'] = time();

        if (random_int(1, 50) === 1) {
            self::prune();
        }
    }

    /**
     * Gäller sessionen fortfarande? Anropas från Auth::user() vid varje sidvisning.
     */
    public static function valid(int $userId): bool
    {
        $token = (string) ($_SESSION['session_token'] ?? '');

        // Inloggad innan sessioner sparades (uppdatering): registreras nu i stället för att loggas ut
        if ($token === '') {
            self::start($userId);
            return true;
        }

        $touched = (int) ($_SESSION['session_touch'] ?? 0);

        try {
            $row = DB::one(
                'SELECT id FROM user_sessions WHERE token_hash = ? AND user_id = ?',
                [hash('sha256', $token), $userId]
            );

            if (!$row) {
                return false;
            }

            if (time() - $touched > self::TOUCH_INTERVAL) {
                DB::update('user_sessions', [
                    'last_seen_at' => date('Y-m-d H:i:s'),
                    'ip'           => self::ip(),
                    'user_agent'   => self::userAgent(),
                ], 'id = :id', ['id' => $row['id']]);

                $_SESSION['session_touch'] = time();
            }
        } catch (Throwable $e) {
            // Utan tabellen fungerar inloggningen som tidigare
            return true;
        }

        return true;
    }

    /**
     * Id för den aktuella sessionens rad.
     */
    public static function currentId(): ?int
    {
        $token = (string) ($_SESSION['session_token'] ?? '');

        if ($token === '') {
            return null;
        }

        $id = DB::value('SELECT id FROM user_sessions WHERE token_hash = ?', [hash('sha256', $token)]);

        return $id ? (int) $id : null;
    }

    /**
     * Användarens sessioner, senast aktiv först.
     */
    public static function forUser(int $userId): array
    {
        try {
            $rows = DB::all(
                'SELECT id, ip, user_agent, created_at, last_seen_at FROM user_sessions
                 WHERE user_id = ? AND last_seen_at > ?
                 ORDER BY last_seen_at DESC',
                [$userId, self::idleLimit()]
            );
        } catch (Throwable $e) {
            return [];
        }

        foreach ($rows as &$row) {
            $row['device'] = self::describe((string) $row['user_agent']);
        }

        return $rows;
    }

    /**
     * Logga ut en enskild session.
     */
    public static function end(int $userId, int $sessionId): bool
    {
        return DB::query('DELETE FROM user_sessions WHERE id = ? AND user_id = ?', [$sessionId, $userId])->rowCount() > 0;
    }

    /**
     * Logga ut alla sessioner, utom den aktuella om $keepCurrent.
     */
    public static function endAll(int $userId, bool $keepCurrent): void
    {
        try {
            $current = $keepCurrent ? self::currentId() : null;

            if ($current !== null) {
                DB::query('DELETE FROM user_sessions WHERE user_id = ? AND id <> ?', [$userId, $current]);
            } else {
                DB::query('DELETE FROM user_sessions WHERE user_id = ?', [$userId]);
            }
        } catch (Throwable $e) {
            error_log('Helpdesk: kunde inte ta bort sessioner: ' . $e->getMessage());
        }
    }

    /**
     * Ta bort den aktuella sessionen (vid utloggning).
     */
    public static function endCurrent(): void
    {
        $token = (string) ($_SESSION['session_token'] ?? '');

        if ($token === '') {
            return;
        }

        try {
            DB::query('DELETE FROM user_sessions WHERE token_hash = ?', [hash('sha256', $token)]);
        } catch (Throwable $e) {
            // Ingen åtgärd
        }
    }

    /**
     * Webbläsare och operativsystem i klartext, t.ex. "Chrome på Windows".
     */
    public static function describe(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/')                                   => 'Edge',
            str_contains($agent, 'OPR/')                                   => 'Opera',
            str_contains($agent, 'Firefox/')                               => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS/') => 'Chrome',
            str_contains($agent, 'Safari/')                                => 'Safari',
            default                                                        => t('Okänd webbläsare'),
        };

        $system = match (true) {
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Android')                                => 'Android',
            str_contains($agent, 'Windows')                                => 'Windows',
            str_contains($agent, 'Mac OS X')                               => 'macOS',
            str_contains($agent, 'Linux')                                  => 'Linux',
            default                                                        => '',
        };

        return $system !== '' ? t('{browser} på {system}', ['browser' => $browser, 'system' => $system]) : $browser;
    }

    private static function prune(): void
    {
        try {
            DB::query('DELETE FROM user_sessions WHERE last_seen_at < ?', [self::idleLimit()]);
        } catch (Throwable $e) {
            // Ingen åtgärd
        }
    }

    private static function idleLimit(): string
    {
        $days = max(1, (int) config('auth.session_idle_days', 7));

        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    private static function ip(): string
    {
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    }

    private static function userAgent(): string
    {
        return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }
}
