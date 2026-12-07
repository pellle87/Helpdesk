<?php
/**
 * API-tokens för system som skapar ärenden (t.ex. larm från VM Monitor).
 *
 * Bara en SHA-256-hash av token sparas, så en token går inte att läsa ut efteråt.
 * Varje token hör till ett eget tjänstekonto som står som beställare på ärendena.
 */

class ApiTokens
{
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
    public static function create(string $name, ?int $categoryId, string $priority, bool $autoResolve): array
    {
        $name = mb_substr(trim($name), 0, 100);

        if ($name === '') {
            throw new InvalidArgumentException(t('Ange ett namn.'));
        }

        if (!array_key_exists($priority, priority_labels())) {
            $priority = 'normal';
        }

        return DB::transaction(function () use ($name, $categoryId, $priority, $autoResolve) {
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
            ]);

            return ['id' => $id, 'token' => $token];
        });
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
