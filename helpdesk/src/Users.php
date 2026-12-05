<?php
/**
 * Uppslag och skapande av användare.
 */

class Users
{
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
            throw new InvalidArgumentException('Ogiltig e-postadress: ' . $email);
        }

        $user = self::findByEmail($email);

        if ($user) {
            return $user;
        }

        $id = DB::insert('users', [
            'email'       => $email,
            'name'        => trim($name) !== '' ? trim($name) : strstr($email, '@', true),
            'role'        => 'user',
            'auth_source' => $source,
        ]);

        return self::find($id);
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
                 WHERE is_active = 1
                 ORDER BY name
                 LIMIT ' . (int) $limit
            );
        }

        $like   = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
        $prefix = str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';

        // Träffar i början av namn eller e-post visas först
        return DB::all(
            'SELECT id, name, email, role FROM users
             WHERE is_active = 1 AND (name LIKE ? OR email LIKE ?)
             ORDER BY CASE WHEN name LIKE ? OR email LIKE ? THEN 0 ELSE 1 END, name
             LIMIT ' . (int) $limit,
            [$like, $like, $prefix, $prefix]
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
