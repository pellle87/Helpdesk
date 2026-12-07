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
        return DB::one('SELECT * FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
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
        return config('m365.tenant_id', '') !== ''
            && config('m365.client_id', '') !== ''
            && config('m365.client_secret', '') !== '';
    }

    /**
     * Sök aktiva användare på namn eller e-post (för autocomplete).
     */
    public static function search(string $term, int $limit = 10): array
    {
        $term = trim($term);

        if ($term === '') {
            return DB::all(
                'SELECT id, name, email, role FROM users
                 WHERE is_active = 1 AND email NOT LIKE ?
                 ORDER BY name
                 LIMIT ' . (int) $limit,
                ['%@' . self::SERVICE_DOMAIN]
            );
        }

        $like   = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
        $prefix = str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';

        // Träffar i början av namn eller e-post visas först
        return DB::all(
            'SELECT id, name, email, role FROM users
             WHERE is_active = 1 AND email NOT LIKE ? AND (name LIKE ? OR email LIKE ?)
             ORDER BY CASE WHEN name LIKE ? OR email LIKE ? THEN 0 ELSE 1 END, name
             LIMIT ' . (int) $limit,
            ['%@' . self::SERVICE_DOMAIN, $like, $like, $prefix, $prefix]
        );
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
