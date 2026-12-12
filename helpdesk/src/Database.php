<?php
/**
 * Tunn wrapper runt PDO. Alla frågor använder prepared statements.
 */

class DB
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                config('db.host'),
                (int) config('db.port', 3306),
                config('db.name')
            );

            self::$pdo = new PDO($dsn, config('db.user'), config('db.password'), [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);

            self::$pdo->exec("SET time_zone = '" . date('P') . "'");
        }

        return self::$pdo;
    }

    public static function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();

        return $row === false ? null : self::decodeRow($row);
    }

    public static function all(string $sql, array $params = []): array
    {
        return array_map([self::class, 'decodeRow'], self::query($sql, $params)->fetchAll());
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $value = self::query($sql, $params)->fetchColumn();

        return $value === false ? null : self::decodeValue($value);
    }

    // ---------------------------------------------------------
    // Krypterade fält (t.ex. users.email)
    // ---------------------------------------------------------

    /**
     * Krypterade fält i resultatet dekrypteras automatiskt, så att all kod
     * som läser och visar dem fungerar som vanligt.
     */
    private static function decodeRow(array $row): array
    {
        foreach ($row as $column => $value) {
            if (is_string($value) && str_starts_with($value, Secrets::FIELD_PREFIX)) {
                $row[$column] = self::decodeValue($value);
            }
        }

        return $row;
    }

    private static function decodeValue(mixed $value): mixed
    {
        if (!is_string($value) || !str_starts_with($value, Secrets::FIELD_PREFIX)) {
            return $value;
        }

        try {
            return Secrets::decryptField($value);
        } catch (Throwable $e) {
            error_log('Helpdesk: ' . $e->getMessage());

            return '';
        }
    }

    /**
     * Användarnas e-post sparas krypterad, med en sökbar hash i email_hash.
     * Tjänstekonton (påhittade adresser) krypteras inte.
     */
    private static function protect(string $table, array $data): array
    {
        if ($table !== 'users' || !array_key_exists('email', $data) || $data['email'] === null) {
            return $data;
        }

        $plain = mb_strtolower(trim((string) $data['email']));

        $data['email']      = Users::isServiceAccount($plain) ? $plain : Secrets::encryptField($plain);
        $data['email_hash'] = Users::emailHash($plain);

        return $data;
    }

    /**
     * Infoga en rad och returnera det nya id:t.
     */
    public static function insert(string $table, array $data): int
    {
        $data         = self::protect($table, $data);
        $columns      = array_keys($data);
        $placeholders = array_map(fn ($c) => ':' . $c, $columns);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', $placeholders)
        );

        self::query($sql, $data);

        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $data, string $where, array $whereParams = []): void
    {
        $data   = self::protect($table, $data);
        $sets   = [];
        $params = [];

        foreach ($data as $column => $value) {
            $sets[]              = $column . ' = :set_' . $column;
            $params['set_' . $column] = $value;
        }

        $sql = sprintf('UPDATE %s SET %s WHERE %s', $table, implode(', ', $sets), $where);

        self::query($sql, array_merge($params, $whereParams));
    }

    /**
     * Kör $callback i en transaktion. Nästlade anrop körs i den yttre transaktionen.
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();

        if ($pdo->inTransaction()) {
            return $callback();
        }

        $pdo->beginTransaction();

        try {
            $result = $callback();
            $pdo->commit();

            return $result;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ---------------------------------------------------------
    // Enkel nyckel/värde-lagring i tabellen settings
    // ---------------------------------------------------------

    public static function getSetting(string $key): ?string
    {
        return self::value('SELECT v FROM settings WHERE k = ?', [$key]);
    }

    public static function setSetting(string $key, ?string $value): void
    {
        self::query(
            'INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)',
            [$key, $value]
        );
    }
}
