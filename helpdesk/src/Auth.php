<?php
/**
 * Inloggning, sessioner och behörighetskontroller.
 */

class Auth
{
    private static ?array $user = null;
    private static bool $loaded = false;

    /**
     * Inloggad användare, eller null.
     */
    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $id = $_SESSION['user_id'] ?? null;

            if ($id) {
                self::$user = DB::one('SELECT * FROM users WHERE id = ? AND is_active = 1', [$id]);

                if (!self::$user) {
                    unset($_SESSION['user_id']);
                }
            }
        }

        return self::$user;
    }

    public static function id(): ?int
    {
        $user = self::user();

        return $user ? (int) $user['id'] : null;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function isOperator(?array $user = null): bool
    {
        $user = $user ?? self::user();

        return $user && in_array($user['role'], ['operator', 'admin'], true);
    }

    public static function isAdmin(?array $user = null): bool
    {
        $user = $user ?? self::user();

        return $user && $user['role'] === 'admin';
    }

    /**
     * Kräv inloggning, annars skicka till inloggningssidan.
     */
    public static function requireLogin(): array
    {
        $user = self::user();

        if (!$user) {
            $_SESSION['after_login'] = $_SERVER['REQUEST_URI'] ?? '';
            redirect('login.php');
        }

        return $user;
    }

    public static function requireOperator(): array
    {
        $user = self::requireLogin();

        if (!self::isOperator($user)) {
            http_response_code(403);
            exit('Du saknar behörighet till denna sida.');
        }

        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireLogin();

        if (!self::isAdmin($user)) {
            http_response_code(403);
            exit('Du saknar behörighet till denna sida.');
        }

        return $user;
    }

    /**
     * Försök logga in med e-post och lösenord. Returnerar användaren eller null.
     */
    public static function attemptLocal(string $email, string $password): ?array
    {
        $user = DB::one(
            'SELECT * FROM users WHERE email = ? AND is_active = 1',
            [mb_strtolower(trim($email))]
        );

        if (!$user || empty($user['password_hash'])) {
            // Jämn tidsåtgång så att man inte kan avgöra om kontot finns
            password_verify($password, password_hash('dummy-password', PASSWORD_DEFAULT));
            return null;
        }

        if (!password_verify($password, $user['password_hash'])) {
            return null;
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            DB::update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = :id', ['id' => $user['id']]);
        }

        return $user;
    }

    public static function login(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];

        DB::update('users', ['last_login_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $user['id']]);

        self::$loaded = false;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
        self::$user   = null;
        self::$loaded = true;
    }

    /**
     * Gå till sidan användaren försökte nå innan inloggning.
     */
    public static function redirectAfterLogin(): never
    {
        $target = $_SESSION['after_login'] ?? '';
        unset($_SESSION['after_login']);

        // Tillåt bara relativa sökvägar på samma sajt
        if (is_string($target) && str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            header('Location: ' . $target);
            exit;
        }

        redirect('index.php');
    }
}
