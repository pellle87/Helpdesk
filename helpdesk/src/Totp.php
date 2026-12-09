<?php
/**
 * Tvåstegsverifiering med engångskoder (TOTP, RFC 6238) från en autentiseringsapp,
 * t.ex. Microsoft Authenticator, Google Authenticator eller Aegis.
 *
 * - Hemligheten sparas krypterad (Secrets) i users.totp_secret.
 * - En kod kan bara användas en gång (users.totp_last = senast använda tidssteg).
 * - Åtta återställningskoder, sparade som SHA-256, kan användas en gång var
 *   om man tappar bort telefonen.
 *
 * Gäller inloggning med lösenord. Passkeys, Microsoft 365 och SAML har egen
 * stark autentisering och påverkas inte.
 */
class Totp
{
    private const ALPHABET       = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const PERIOD         = 30;
    private const DIGITS         = 6;
    private const RECOVERY_COUNT = 8;

    // Så länge man har på sig att ange koden efter lösenordet
    private const CHALLENGE_SECONDS = 300;

    public static function isEnabled(array $user): bool
    {
        return !empty($user['totp_secret']) && !empty($user['totp_enabled_at']);
    }

    // ---------------------------------------------------------
    // Koder
    // ---------------------------------------------------------

    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /**
     * Adress för QR-koden i autentiseringsappen.
     */
    public static function uri(string $secret, string $account): string
    {
        $issuer = (string) config('app.name', 'Helpdesk');

        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
            . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    /**
     * Stämmer koden för hemligheten? Returnerar tidssteget som matchade, annars null.
     * Ett steg före och efter godtas (klockor som går lite fel), men aldrig
     * ett steg som redan använts ($after).
     */
    public static function match(string $secret, string $code, int $after = 0): ?int
    {
        $code = preg_replace('/\s+/', '', $code);

        if ($secret === '' || !preg_match('/^\d{' . self::DIGITS . '}$/', (string) $code)) {
            return null;
        }

        $now = intdiv(time(), self::PERIOD);

        for ($offset = -1; $offset <= 1; $offset++) {
            $step = $now + $offset;

            if ($step <= $after) {
                continue;
            }

            if (hash_equals(self::codeAt($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    public static function codeAt(string $secret, int $step): string
    {
        $hash   = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0f;
        $value  = (unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff) % (10 ** self::DIGITS);

        return str_pad((string) $value, self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Kontrollera en kod eller återställningskod för en användare med TOTP påslaget.
     * En godkänd kod kan inte användas igen.
     *
     * @return string|null 'code', 'recovery' eller null om den inte stämmer
     */
    public static function verifyUser(array $user, string $input): ?string
    {
        if (!self::isEnabled($user)) {
            return null;
        }

        $secret = (string) Secrets::decrypt($user['totp_secret']);
        $step   = self::match($secret, $input, (int) ($user['totp_last'] ?? 0));

        if ($step !== null) {
            // Villkoret i WHERE gör att två samtidiga försök med samma kod inte båda godkänns
            $updated = DB::query(
                'UPDATE users SET totp_last = ? WHERE id = ? AND (totp_last IS NULL OR totp_last < ?)',
                [$step, (int) $user['id'], $step]
            );

            return $updated->rowCount() > 0 ? 'code' : null;
        }

        return self::useRecoveryCode($user, $input) ? 'recovery' : null;
    }

    // ---------------------------------------------------------
    // Aktivera och stänga av
    // ---------------------------------------------------------

    /**
     * Aktivera med den hemlighet som visades och en kod från appen.
     * Returnerar återställningskoderna (visas bara en gång) eller null om koden är fel.
     */
    public static function enable(int $userId, string $secret, string $code): ?array
    {
        $step = self::match($secret, $code);

        if ($step === null) {
            return null;
        }

        $codes = self::newRecoveryCodes();

        DB::update('users', [
            'totp_secret'     => Secrets::encrypt($secret),
            'totp_last'       => $step,
            'totp_recovery'   => json_encode(array_map([self::class, 'hashRecovery'], $codes)),
            'totp_enabled_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', ['id' => $userId]);

        return $codes;
    }

    public static function disable(int $userId): void
    {
        DB::update('users', [
            'totp_secret'     => null,
            'totp_last'       => null,
            'totp_recovery'   => null,
            'totp_enabled_at' => null,
        ], 'id = :id', ['id' => $userId]);
    }

    /**
     * Nya återställningskoder. De gamla slutar gälla.
     */
    public static function regenerateRecovery(int $userId): array
    {
        $codes = self::newRecoveryCodes();

        DB::update('users', [
            'totp_recovery' => json_encode(array_map([self::class, 'hashRecovery'], $codes)),
        ], 'id = :id', ['id' => $userId]);

        return $codes;
    }

    public static function recoveryLeft(array $user): int
    {
        $hashes = json_decode((string) ($user['totp_recovery'] ?? ''), true);

        return is_array($hashes) ? count($hashes) : 0;
    }

    // ---------------------------------------------------------
    // Inloggning i två steg
    // ---------------------------------------------------------

    /**
     * Lösenordet stämde: spara vem som loggar in och gå till sidan för koden.
     */
    public static function startChallenge(array $user): never
    {
        session_regenerate_id(true);

        $_SESSION['totp_pending'] = [
            'user_id' => (int) $user['id'],
            'expires' => time() + self::CHALLENGE_SECONDS,
        ];

        redirect('login_totp.php');
    }

    /**
     * Användaren som väntar på att ange sin kod, eller null om ingen gör det (eller tiden gått ut).
     */
    public static function pendingUser(): ?array
    {
        $pending = $_SESSION['totp_pending'] ?? null;

        if (!is_array($pending) || (int) ($pending['expires'] ?? 0) < time()) {
            unset($_SESSION['totp_pending']);
            return null;
        }

        $user = Users::find((int) $pending['user_id']);

        if (!$user || !$user['is_active'] || !self::isEnabled($user)) {
            unset($_SESSION['totp_pending']);
            return null;
        }

        return $user;
    }

    public static function clearChallenge(): void
    {
        unset($_SESSION['totp_pending']);
    }

    // ---------------------------------------------------------
    // Hjälpfunktioner
    // ---------------------------------------------------------

    private static function newRecoveryCodes(): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $codes    = [];

        for ($i = 0; $i < self::RECOVERY_COUNT; $i++) {
            $code = '';

            for ($j = 0; $j < 10; $j++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }

            $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
        }

        return $codes;
    }

    private static function hashRecovery(string $code): string
    {
        return hash('sha256', strtolower((string) preg_replace('/[^a-z0-9]/i', '', $code)));
    }

    private static function useRecoveryCode(array $user, string $input): bool
    {
        $clean = (string) preg_replace('/[^a-z0-9]/i', '', $input);

        if (strlen($clean) !== 10) {
            return false;
        }

        $hashes = json_decode((string) ($user['totp_recovery'] ?? ''), true);
        $hash   = self::hashRecovery($clean);

        if (!is_array($hashes)) {
            return false;
        }

        foreach ($hashes as $index => $stored) {
            if (hash_equals((string) $stored, $hash)) {
                unset($hashes[$index]);

                DB::update('users', ['totp_recovery' => json_encode(array_values($hashes))], 'id = :id', ['id' => (int) $user['id']]);

                return true;
            }
        }

        return false;
    }

    private static function base32Encode(string $data): string
    {
        $bits = '';

        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';

        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    private static function base32Decode(string $text): string
    {
        $text = strtoupper((string) preg_replace('/[^A-Za-z2-7]/', '', $text));
        $bits = '';

        foreach (str_split($text) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }

        $out = '';

        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
