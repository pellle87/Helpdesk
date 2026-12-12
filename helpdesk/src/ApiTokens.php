<?php
/**
 * API-nycklar (tokens) för andra system: larm från t.ex. VM Monitor (integration.php)
 * och det allmänna REST-API:t (rest.php).
 *
 * Bara en SHA-256-hash av token sparas, så en token går inte att läsa ut efteråt.
 * Varje token hör till ett eget tjänstekonto som står som författare på det den skapar.
 * Vad en token får göra styrs av dess behörigheter (scopes), adresser och giltighetstid.
 */

class ApiTokens
{
    /**
     * Behörigheter som kan ges en token. Nyckeln sparas i databasen.
     */
    public static function scopes(): array
    {
        return [
            'alerts'           => t('Larm: skapa och uppdatera ärenden från övervakning (VM Monitor)'),
            'tickets.read'     => t('Läsa ärenden, kommentarer och bilagor'),
            'tickets.internal' => t('Även interna anteckningar'),
            'tickets.write'    => t('Skapa ärenden, kommentera och ändra status, prioritet, handläggare och kategori'),
            'inbox.read'       => t('Inkorgen: antal och ärenden'),
            'stats.read'       => t('Statistik: antal ärenden per status, prioritet och typ'),
            'users.read'       => t('Användare och handläggare'),
            'kb.read'          => t('Instruktioner som alla får läsa'),
            'calendar.read'    => t('Gemensamma kalenderhändelser'),
            'time.read'        => t('Tidrapporter'),
        ];
    }

    /**
     * Behörigheterna för en token som lista.
     */
    public static function scopeList(array $token): array
    {
        $list = array_filter(array_map('trim', explode(',', (string) ($token['scopes'] ?? ''))));

        return array_values(array_intersect($list, array_keys(self::scopes())));
    }

    public static function can(array $token, string $scope): bool
    {
        return in_array($scope, self::scopeList($token), true);
    }

    /**
     * Rensa en lista med behörigheter från ett formulär.
     */
    public static function cleanScopes(array $scopes): string
    {
        $valid = array_intersect(array_keys(self::scopes()), array_map('strval', $scopes));

        return implode(',', $valid);
    }

    /**
     * Rensa och kontrollera listan med tillåtna adresser (IP eller CIDR, en per rad).
     */
    public static function cleanIps(string $input): string
    {
        $entries = preg_split('/[\s,;]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY);
        $clean   = [];

        foreach ($entries as $entry) {
            if (self::parseCidr($entry) === null) {
                throw new InvalidArgumentException(t('Ogiltig adress: {value}', ['value' => mb_substr($entry, 0, 60)]));
            }

            $clean[] = $entry;
        }

        return implode("\n", array_unique($clean));
    }

    /**
     * [binär adress, antal bitar] för "1.2.3.4", "10.0.0.0/8" eller "2001:db8::/32".
     */
    private static function parseCidr(string $entry): ?array
    {
        $parts = explode('/', $entry, 2);
        $addr  = @inet_pton($parts[0]);

        if ($addr === false) {
            return null;
        }

        $max  = strlen($addr) * 8;
        $bits = $max;

        if (isset($parts[1])) {
            if (!ctype_digit($parts[1]) || (int) $parts[1] > $max) {
                return null;
            }

            $bits = (int) $parts[1];
        }

        return [$addr, $bits];
    }

    /**
     * Får adressen $ip använda token? En tom lista tillåter alla adresser.
     */
    public static function ipAllowed(array $token, string $ip): bool
    {
        $list = trim((string) ($token['allowed_ips'] ?? ''));

        if ($list === '') {
            return true;
        }

        $client = @inet_pton($ip);

        if ($client === false) {
            return false;
        }

        foreach (preg_split('/\s+/', $list, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $range = self::parseCidr($entry);

            if ($range === null || strlen($range[0]) !== strlen($client)) {
                continue;
            }

            [$net, $bits] = $range;
            $bytes        = intdiv($bits, 8);
            $rest         = $bits % 8;

            if (substr($net, 0, $bytes) !== substr($client, 0, $bytes)) {
                continue;
            }

            if ($rest === 0) {
                return true;
            }

            $mask = (0xFF << (8 - $rest)) & 0xFF;

            if ((ord($net[$bytes]) & $mask) === (ord($client[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    public static function all(): array
    {
        return DB::all(
            'SELECT t.*, c.name AS category_name
             FROM api_tokens t
             LEFT JOIN categories c ON c.id = t.category_id
             ORDER BY t.created_at DESC, t.id DESC'
        );
    }

    /**
     * Skapa en token och ett tjänstekonto. Returnerar ['id' => ..., 'token' => ...].
     * Token visas bara här, en gång.
     */
    public static function create(
        string $name,
        ?int $categoryId,
        string $priority,
        bool $autoResolve,
        array $scopes = ['alerts'],
        string $allowedIps = '',
        ?string $expiresAt = null
    ): array {
        $name = mb_substr(trim($name), 0, 100);

        if ($name === '') {
            throw new InvalidArgumentException(t('Ange ett namn.'));
        }

        if (!array_key_exists($priority, priority_labels())) {
            $priority = 'normal';
        }

        $scopeText = self::cleanScopes($scopes);

        if ($scopeText === '') {
            throw new InvalidArgumentException(t('Välj minst en behörighet.'));
        }

        $allowedIps = self::cleanIps($allowedIps);
        $expiresAt  = self::cleanExpiry($expiresAt);

        return DB::transaction(function () use ($name, $categoryId, $priority, $autoResolve, $scopeText, $allowedIps, $expiresAt) {
            // Tjänstekontot saknar lösenord och får inga mail
            $userId = DB::insert('users', [
                'email'         => 'api-' . bin2hex(random_bytes(6)) . '@' . Users::SERVICE_DOMAIN,
                'name'          => $name,
                'password_hash' => null,
                'role'          => 'user',
                'auth_source'   => 'local',
                'notify_email'  => 0,
            ]);

            $token = 'hd_' . bin2hex(random_bytes(24));

            $id = DB::insert('api_tokens', [
                'name'         => $name,
                'token_hash'   => hash('sha256', $token),
                'token_prefix' => substr($token, 0, 9),
                'user_id'      => $userId,
                'category_id'  => $categoryId ?: null,
                'priority'     => $priority,
                'auto_resolve' => $autoResolve ? 1 : 0,
                'scopes'       => $scopeText,
                'allowed_ips'  => $allowedIps !== '' ? $allowedIps : null,
                'expires_at'   => $expiresAt,
            ]);

            return ['id' => $id, 'token' => $token];
        });
    }

    /**
     * Ändra en befintlig token. Själva nyckeln ändras inte.
     */
    public static function update(
        int $id,
        string $name,
        ?int $categoryId,
        string $priority,
        bool $autoResolve,
        array $scopes,
        string $allowedIps,
        ?string $expiresAt
    ): void {
        $row = DB::one('SELECT * FROM api_tokens WHERE id = ?', [$id]);

        if (!$row) {
            throw new InvalidArgumentException(t('Token hittades inte.'));
        }

        $name = mb_substr(trim($name), 0, 100);

        if ($name === '') {
            throw new InvalidArgumentException(t('Ange ett namn.'));
        }

        if (!array_key_exists($priority, priority_labels())) {
            $priority = 'normal';
        }

        $scopeText = self::cleanScopes($scopes);

        if ($scopeText === '') {
            throw new InvalidArgumentException(t('Välj minst en behörighet.'));
        }

        $allowedIps = self::cleanIps($allowedIps);

        DB::update('api_tokens', [
            'name'         => $name,
            'category_id'  => $categoryId ?: null,
            'priority'     => $priority,
            'auto_resolve' => $autoResolve ? 1 : 0,
            'scopes'       => $scopeText,
            'allowed_ips'  => $allowedIps !== '' ? $allowedIps : null,
            'expires_at'   => self::cleanExpiry($expiresAt),
        ], 'id = :id', ['id' => $id]);

        // Tjänstekontot heter som token
        DB::update('users', ['name' => $name], 'id = :id', ['id' => (int) $row['user_id']]);
    }

    /**
     * Sista giltighetsdag (YYYY-MM-DD) till slutet av den dagen, eller null för ingen gräns.
     */
    private static function cleanExpiry(?string $date): ?string
    {
        $date = trim((string) $date);

        if ($date === '') {
            return null;
        }

        $parsed = DateTime::createFromFormat('!Y-m-d', $date);

        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException(t('Ogiltigt datum. Använd ÅÅÅÅ-MM-DD.'));
        }

        return $date . ' 23:59:59';
    }

    public static function isExpired(array $token): bool
    {
        return !empty($token['expires_at']) && strtotime((string) $token['expires_at']) < time();
    }

    public static function delete(int $id): void
    {
        $row = DB::one('SELECT * FROM api_tokens WHERE id = ?', [$id]);

        if (!$row) {
            return;
        }

        DB::query('DELETE FROM api_tokens WHERE id = ?', [$id]);

        // Tjänstekontot stängs av men finns kvar eftersom ärendena pekar på det
        DB::update('users', ['is_active' => 0], 'id = :id', ['id' => (int) $row['user_id']]);
    }

    /**
     * Hitta token för en inkommande begäran. Null om den saknas eller är fel.
     */
    public static function authenticate(string $token): ?array
    {
        $token = trim($token);

        if ($token === '' || strlen($token) > 200) {
            return null;
        }

        $row = DB::one('SELECT * FROM api_tokens WHERE token_hash = ?', [hash('sha256', $token)]);

        if (!$row) {
            return null;
        }

        // Utgången token, eller anrop från en adress som inte är tillåten
        if (self::isExpired($row) || !self::ipAllowed($row, (string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
            return null;
        }

        DB::update('api_tokens', ['last_used_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => (int) $row['id']]);

        return $row;
    }

    /**
     * Läs token från Authorization: Bearer (eller X-Api-Token om servern tar bort Authorization).
     */
    public static function fromRequest(): string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $key => $value) {
                if (strtolower($key) === 'authorization') {
                    $header = $value;
                }
            }
        }

        if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m)) {
            return $m[1];
        }

        return (string) ($_SERVER['HTTP_X_API_TOKEN'] ?? '');
    }
}
