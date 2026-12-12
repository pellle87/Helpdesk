<?php
/**
 * Uppslag och skapande av användare.
 */

class Users
{
    /**
     * Tjänstekonton för API-tokens har adresser på den här domänen
     * (.invalid är reserverad och kan aldrig ta emot mail).
     */
    public const SERVICE_DOMAIN = 'helpdesk.invalid';

    /**
     * Är det ett tjänstekonto för API? Sådana konton kan bara skapa ärenden
     * via integration.php och ska inte gå att välja i formulären.
     */
    public static function isServiceAccount(array|string $userOrEmail): bool
    {
        $email = is_array($userOrEmail) ? (string) ($userOrEmail['email'] ?? '') : $userOrEmail;

        return str_ends_with(mb_strtolower(trim($email)), '@' . self::SERVICE_DOMAIN);
    }

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM users WHERE id = ?', [$id]);
    }

    public static function findByEmail(string $email): ?array
    {
        $email = mb_strtolower(trim($email));

        if ($email === '') {
            return null;
        }

        // Rader som inte hunnit krypteras efter uppgraderingen saknar hash
        return DB::one(
            'SELECT * FROM users WHERE email_hash = ? OR (email_hash IS NULL AND email = ?) LIMIT 1',
            [self::emailHash($email), $email]
        );
    }

    /**
     * Sökbar hash av en e-postadress (adressen sparas krypterad).
     */
    public static function emailHash(string $email): string
    {
        return Secrets::blindIndex(mb_strtolower(trim($email)));
    }

    /**
     * Finns adressen redan hos en annan användare?
     */
    public static function emailTaken(string $email, int $exceptUserId = 0): bool
    {
        $user = self::findByEmail($email);

        return $user !== null && (int) $user['id'] !== $exceptUserId;
    }

    /**
     * Id för användare vars e-post innehåller $term. Adresserna är krypterade,
     * så delsökning görs här i stället för med LIKE i SQL.
     */
    public static function idsWithEmailLike(string $term, bool $activeOnly = false, int $limit = 500): array
    {
        $term = mb_strtolower(trim($term));

        if ($term === '') {
            return [];
        }

        static $cache = [];

        if (!isset($cache[$activeOnly ? 1 : 0])) {
            $cache[$activeOnly ? 1 : 0] = DB::all(
                'SELECT id, email FROM users' . ($activeOnly ? ' WHERE is_active = 1' : '')
            );
        }

        $ids = [];

        foreach ($cache[$activeOnly ? 1 : 0] as $row) {
            if (str_contains(mb_strtolower((string) $row['email']), $term)) {
                $ids[] = (int) $row['id'];

                if (count($ids) >= $limit) {
                    break;
                }
            }
        }

        return $ids;
    }

    /**
     * SQL-villkor för "id finns i listan" som alltid är giltigt, även för en tom lista.
     */
    public static function idListSql(string $column, array $ids): string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        return $ids ? $column . ' IN (' . implode(',', $ids) . ')' : '0 = 1';
    }

    /**
     * Kryptera e-postadresser som ligger i klartext (efter uppgradering). Körs av cron.
     * Returnerar antal krypterade.
     */
    public static function encryptEmails(): int
    {
        // Saknar hash, eller ligger i klartext och är inte ett tjänstekonto
        $rows  = DB::all(
            'SELECT id, email FROM users
             WHERE email_hash IS NULL OR (email NOT LIKE ? AND email NOT LIKE ?)',
            [Secrets::FIELD_PREFIX . '%', '%@' . self::SERVICE_DOMAIN]
        );
        $count = 0;

        foreach ($rows as $row) {
            try {
                DB::update('users', ['email' => (string) $row['email']], 'id = :id', ['id' => (int) $row['id']]);
                $count++;
            } catch (Throwable $e) {
                // Till exempel två konton med samma adress i olika skiftläge
                error_log('Helpdesk: kunde inte kryptera e-post för användare ' . $row['id'] . ': ' . $e->getMessage());
            }
        }

        return $count;
    }

    /**
     * Hämta användare med e-postadressen, eller skapa en ny utan lösenord.
     * Används när operatörer lägger till deltagare och när mail kommer in.
     */
    public static function findOrCreate(string $email, string $name = '', string $source = 'email'): array
    {
        $email = mb_strtolower(trim($email));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException(t('Ogiltig e-postadress: ') . $email);
        }

        $name = trim($name);

        // Ett namn som bara är adressen räknas inte som namn
        if ($name !== '' && self::isPlaceholderName($name, $email)) {
            $name = '';
        }

        $user = self::findByEmail($email);

        if ($user) {
            // Byt ut ett tillfälligt namn när ett riktigt namn dyker upp
            if ($name !== '' && self::isPlaceholderName($user['name'], $email)) {
                DB::update('users', ['name' => $name], 'id = :id', ['id' => $user['id']]);
                $user['name'] = $name;
            }

            return $user;
        }

        if ($name === '') {
            $name = self::directoryName($email) ?? self::nameFromEmail($email);
        }

        $id = DB::insert('users', [
            'email'       => $email,
            'name'        => $name,
            'role'        => 'user',
            'auth_source' => $source,
        ]);

        return self::find($id);
    }

    /**
     * Är namnet bara e-postadressen eller delen före @?
     */
    public static function isPlaceholderName(string $name, string $email): bool
    {
        $name  = trim($name);
        $email = mb_strtolower(trim($email));
        $local = (string) strstr($email, '@', true);

        return $name === '' || $name === $email || $name === $local;
    }

    /**
     * Gissa ett namn ur adressen: anna.lind@... blir "Anna Lind".
     */
    public static function nameFromEmail(string $email): string
    {
        $local = (string) strstr(mb_strtolower(trim($email)), '@', true);
        $parts = preg_split('/[._\-]+/', $local, -1, PREG_SPLIT_NO_EMPTY);
        $parts = array_filter($parts, fn ($part) => !ctype_digit($part));

        if (!$parts) {
            return $local !== '' ? $local : $email;
        }

        return implode(' ', array_map(fn ($part) => mb_convert_case($part, MB_CASE_TITLE), $parts));
    }

    /**
     * Slå upp för- och efternamn i Entra ID. Kräver behörigheten User.Read.All
     * för appen. Returnerar null om M365 inte är konfigurerat eller om
     * personen inte finns i katalogen.
     */
    public static function directoryName(string $email): ?string
    {
        if (!self::graphConfigured()) {
            return null;
        }

        $select = '$select=givenName,surname,displayName';
        $paths  = [
            '/users/' . rawurlencode($email) . '?' . $select,
            '/users?' . $select . '&$top=1&$filter=' . rawurlencode("mail eq '" . str_replace("'", "''", $email) . "'"),
        ];

        foreach ($paths as $path) {
            try {
                $result = Graph::call('GET', $path);
            } catch (Throwable $e) {
                continue;
            }

            $person = isset($result['value']) ? ($result['value'][0] ?? null) : $result;

            if (!is_array($person)) {
                continue;
            }

            $full = trim(($person['givenName'] ?? '') . ' ' . ($person['surname'] ?? ''));

            if ($full === '') {
                $full = trim((string) ($person['displayName'] ?? ''));
            }

            if ($full !== '') {
                return $full;
            }
        }

        return null;
    }

    /**
     * Ge användare som bara har adressen som namn ett riktigt namn.
     * Körs av cron i små omgångar.
     */
    public static function refreshPlaceholderNames(int $limit = 25): int
    {
        $users   = DB::all('SELECT id, name, email FROM users WHERE is_active = 1');
        $updated = 0;

        foreach ($users as $user) {
            if ($updated >= $limit) {
                break;
            }

            if (!self::isPlaceholderName($user['name'], $user['email'])) {
                continue;
            }

            $name = self::directoryName($user['email']) ?? self::nameFromEmail($user['email']);

            if ($name !== '' && $name !== $user['name']) {
                DB::update('users', ['name' => $name], 'id = :id', ['id' => $user['id']]);
                $updated++;
            }
        }

        return $updated;
    }

    private static function graphConfigured(): bool
    {
        return Modules::enabled('m365')
            && config('m365.tenant_id', '') !== ''
            && config('m365.client_id', '') !== ''
            && config('m365.client_secret', '') !== '';
    }

    /**
     * Sök aktiva användare på namn eller e-post (för autocomplete).
     */
    public static function search(string $term, int $limit = 10, ?array $viewer = null): array
    {
        $term   = trim($term);
        $where  = 'is_active = 1 AND email NOT LIKE ?';
        $params = ['%@' . self::SERVICE_DOMAIN];

        // Den som inte är operatör ser bara operatörer och personer i samma grupper eller bolag
        if ($viewer !== null && !Auth::isOperator($viewer)) {
            [$scopeSql, $scopeParams] = self::visibleScope($viewer);
            $where .= ' AND ' . $scopeSql;
            $params = array_merge($params, $scopeParams);
        }

        if ($term === '') {
            return DB::all(
                "SELECT id, name, email, role FROM users
                 WHERE {$where}
                 ORDER BY name
                 LIMIT " . (int) $limit,
                $params
            );
        }

        $like     = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
        $prefix   = str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
        $emailIds = self::idListSql('id', self::idsWithEmailLike($term, true));

        // Träffar i början av namnet visas först
        return DB::all(
            "SELECT id, name, email, role FROM users
             WHERE {$where} AND (name LIKE ? OR {$emailIds})
             ORDER BY CASE WHEN name LIKE ? THEN 0 ELSE 1 END, name
             LIMIT " . (int) $limit,
            array_merge($params, [$like, $prefix])
        );
    }

    /**
     * Får $viewer se (och tagga) användaren $userId?
     * Operatörer ser alla. Övriga ser operatörer och personer i samma grupper eller bolag.
     */
    public static function canSee(array $viewer, int $userId): bool
    {
        if (Auth::isOperator($viewer)) {
            return true;
        }

        [$scopeSql, $scopeParams] = self::visibleScope($viewer);

        return (bool) DB::value(
            "SELECT 1 FROM users WHERE id = ? AND {$scopeSql}",
            array_merge([$userId], $scopeParams)
        );
    }

    /**
     * SQL-villkor för vilka användare en vanlig användare ser.
     *
     * @return array{0:string, 1:array}
     */
    private static function visibleScope(array $viewer): array
    {
        $groupIds = Groups::idsFor((int) $viewer['id']);
        $sql      = "(role IN ('operator', 'admin')";
        $params   = [];

        if ($groupIds) {
            $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
            $sql         .= " OR id IN (SELECT user_id FROM user_group_members WHERE group_id IN ({$placeholders}))";
            $params       = $groupIds;
        }

        return [$sql . ')', $params];
    }

    /**
     * Aktiva operatörer och administratörer.
     */
    public static function operators(): array
    {
        return DB::all(
            "SELECT * FROM users WHERE is_active = 1 AND role IN ('operator', 'admin') ORDER BY name"
        );
    }
}
