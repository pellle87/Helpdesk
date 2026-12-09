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

                // Sessionen gäller inte längre om lösenordet bytts eller "logga ut överallt" använts
                if (self::$user && (int) ($_SESSION['epoch'] ?? 0) !== (int) (self::$user['session_epoch'] ?? 0)) {
                    self::$user = null;
                }

                // Sessionen har loggats ut från Min profil på en annan enhet
                if (self::$user && !Sessions::valid((int) self::$user['id'])) {
                    self::$user = null;
                }

                if (!self::$user) {
                    unset($_SESSION['user_id'], $_SESSION['epoch'], $_SESSION['session_token']);
                } elseif (time() - (int) ($_SESSION['regenerated_at'] ?? 0) > 3600) {
                    // Byt session-id varje timme så att ett stulet id slutar fungera
                    session_regenerate_id(true);
                    $_SESSION['regenerated_at'] = time();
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

        // Krav på tvåstegsverifiering: skicka till profilen tills det är uppfyllt
        Mfa::enforce($user);

        return $user;
    }

    public static function requireOperator(): array
    {
        $user = self::requireLogin();

        if (!self::isOperator($user)) {
            http_response_code(403);
            exit(t('Du saknar behörighet till denna sida.'));
        }

        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireLogin();

        if (!self::isAdmin($user)) {
            http_response_code(403);
            exit(t('Du saknar behörighet till denna sida.'));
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

        // Konton från Microsoft 365 eller SSO loggar bara in där. Ett gammalt lösenord från tiden
        // innan kontot kopplades får inte fungera, annars kringgås MFA och avstängning i Entra ID.
        $passwordAllowed = $user
            && !empty($user['password_hash'])
            && in_array($user['auth_source'], ['local', 'email'], true);

        if (!$passwordAllowed) {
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

        $fresh = Users::find((int) $user['id']) ?? $user;

        $_SESSION['user_id']        = (int) $fresh['id'];
        $_SESSION['epoch']          = (int) ($fresh['session_epoch'] ?? 0);
        $_SESSION['regenerated_at'] = time();

        Sessions::start((int) $fresh['id']);

        DB::update('users', ['last_login_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $user['id']]);

        self::$loaded = false;
    }

    public static function logout(): void
    {
        Sessions::endCurrent();

        $_SESSION = [];
        session_regenerate_id(true);
        self::$user   = null;
        self::$loaded = true;
    }

    /**
     * Avsluta användarens inloggningar på alla enheter.
     * Med $keepCurrent fortsätter den aktuella sessionen att gälla.
     */
    public static function endSessions(int $userId, bool $keepCurrent = false): void
    {
        try {
            DB::query('UPDATE users SET session_epoch = session_epoch + 1 WHERE id = ?', [$userId]);
        } catch (Throwable $e) {
            // Kolumnen saknas om databasen inte är migrerad än
            error_log('Helpdesk: kunde inte avsluta sessioner: ' . $e->getMessage());
            return;
        }

        $isCurrentUser = (int) ($_SESSION['user_id'] ?? 0) === $userId;
        Sessions::endAll($userId, $keepCurrent && $isCurrentUser);

        if ($keepCurrent && (int) ($_SESSION['user_id'] ?? 0) === $userId) {
            session_regenerate_id(true);
            $_SESSION['epoch']          = (int) DB::value('SELECT session_epoch FROM users WHERE id = ?', [$userId]);
            $_SESSION['regenerated_at'] = time();
        }
    }

    /**
     * Gå till sidan användaren försökte nå innan inloggning.
     */
    public static function redirectAfterLogin(): never
    {
        $target = safe_local_path($_SESSION['after_login'] ?? '', '');
        unset($_SESSION['after_login']);

        if ($target !== '') {
            header('Location: ' . $target);
            exit;
        }

        redirect('index.php');
    }
}
