<?php
/**
 * Roller för Microsoft 365-konton, styrda från Administration -> Microsoft 365.
 *
 * - Standardroll och automatisk kontoskapning (överstyr config.php)
 * - Entra ID-grupper kopplade till roller. Är någon grupp kopplad sätts rollen
 *   vid varje inloggning: högsta rollen bland användarens grupper, annars standardrollen.
 *
 * Gruppmedlemskap läses i första hand från "groups" i inloggningstoken
 * (kräver att gruppanspråk är påslaget i app-registreringen). Saknas det
 * frågas Microsoft Graph (kräver programbehörigheten GroupMember.Read.All).
 */

class M365Roles
{
    public const ROLES = ['user', 'manager', 'operator', 'admin'];

    private const RANK = [
        'user'     => 0,
        'manager'  => 1,
        'operator' => 2,
        'admin'    => 3,
    ];

    // ---------------------------------------------------------
    // Inställningar (settings-tabellen, med config.php som standard)
    // ---------------------------------------------------------

    public static function defaultRole(): string
    {
        $role = DB::getSetting('m365_default_role') ?? (string) config('m365.default_role', 'user');

        return in_array($role, self::ROLES, true) ? $role : 'user';
    }

    public static function autoProvision(): bool
    {
        $value = DB::getSetting('m365_auto_provision');

        return $value === null ? (bool) config('m365.auto_provision', true) : $value === '1';
    }

    /**
     * Kopplingar grupp -> roll.
     *
     * @return array<int, array{group_id:string, group_name:string, role:string}>
     */
    public static function groupMap(): array
    {
        $map = json_decode((string) DB::getSetting('m365_group_roles'), true);

        return is_array($map) ? $map : [];
    }

    public static function saveSettings(string $defaultRole, bool $autoProvision, array $map): void
    {
        $clean = [];

        foreach ($map as $row) {
            $groupId = strtolower(trim((string) ($row['group_id'] ?? '')));
            $role    = (string) ($row['role'] ?? '');

            if (!self::isGuid($groupId) || !in_array($role, self::ROLES, true)) {
                continue;
            }

            $clean[$groupId] = [
                'group_id'   => $groupId,
                'group_name' => mb_substr(trim((string) ($row['group_name'] ?? '')), 0, 200),
                'role'       => $role,
            ];
        }

        DB::setSetting('m365_default_role', in_array($defaultRole, self::ROLES, true) ? $defaultRole : 'user');
        DB::setSetting('m365_auto_provision', $autoProvision ? '1' : '0');
        DB::setSetting('m365_group_roles', json_encode(array_values($clean), JSON_UNESCAPED_UNICODE));
    }

    public static function isGuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
    }

    // ---------------------------------------------------------
    // Rollberäkning
    // ---------------------------------------------------------

    /**
     * Vilken roll ska användaren ha? Null betyder "ändra inte"
     * (inga grupper kopplade, eller gruppmedlemskapet kunde inte läsas).
     *
     * @return array{role:?string, groups:array, source:string, error:?string}
     */
    public static function resolve(string $oid, array $claims = []): array
    {
        $map = self::groupMap();

        if (!$map) {
            return ['role' => null, 'groups' => [], 'source' => 'none', 'error' => null];
        }

        $groupIds = array_column($map, 'group_id');

        try {
            [$memberOf, $source] = self::memberships($oid, $groupIds, $claims);
        } catch (Throwable $e) {
            return ['role' => null, 'groups' => [], 'source' => 'error', 'error' => $e->getMessage()];
        }

        $role    = self::defaultRole();
        $matched = [];

        foreach ($map as $row) {
            if (in_array($row['group_id'], $memberOf, true)) {
                $matched[] = $row;

                if (self::RANK[$row['role']] > self::RANK[$role]) {
                    $role = $row['role'];
                }
            }
        }

        return ['role' => $role, 'groups' => $matched, 'source' => $source, 'error' => null];
    }

    /**
     * Vilka av de kopplade grupperna är användaren medlem i?
     *
     * @return array{0: string[], 1: string} [grupp-id:n, källa]
     */
    private static function memberships(string $oid, array $groupIds, array $claims): array
    {
        // Gruppanspråk i token (saknas om användaren är med i för många grupper)
        if (isset($claims['groups']) && is_array($claims['groups']) && empty($claims['_claim_names']['groups'])) {
            $inToken = array_map('strtolower', $claims['groups']);

            return [array_values(array_intersect($groupIds, $inToken)), 'token'];
        }

        // Fråga Graph. checkMemberGroups räknar även med grupper i grupper.
        $result = Graph::call('POST', '/users/' . rawurlencode($oid) . '/checkMemberGroups', [
            'groupIds' => array_values($groupIds),
        ]);

        return [array_map('strtolower', (array) ($result['value'] ?? [])), 'graph'];
    }

    /**
     * Sätt rollen vid inloggning. Den sista aktiva administratören degraderas aldrig.
     */
    public static function applyOnLogin(array $user, array $claims): array
    {
        $result = self::resolve((string) ($claims['oid'] ?? $user['m365_oid'] ?? ''), $claims);

        if ($result['error'] !== null) {
            error_log('Helpdesk M365-roller: ' . $result['error']);
        }

        $newRole = $result['role'];

        if ($newRole === null || $newRole === $user['role']) {
            return $user;
        }

        if ($user['role'] === 'admin' && $newRole !== 'admin' && self::isLastAdmin((int) $user['id'])) {
            error_log('Helpdesk M365-roller: ' . $user['email'] . ' behåller admin eftersom det inte finns någon annan administratör.');
            return $user;
        }

        DB::update('users', ['role' => $newRole], 'id = :id', ['id' => $user['id']]);

        return Users::find((int) $user['id']);
    }

    private static function isLastAdmin(int $userId): bool
    {
        return (int) DB::value(
            "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id <> ?",
            [$userId]
        ) === 0;
    }

    // ---------------------------------------------------------
    // Hjälp för administrationssidan
    // ---------------------------------------------------------

    /**
     * Sök grupper i Entra ID på namn (kräver GroupMember.Read.All eller Group.Read.All).
     */
    public static function searchGroups(string $term): array
    {
        $term = trim($term);

        if (mb_strlen($term) < 2) {
            return [];
        }

        $filter = "startswith(displayName,'" . str_replace("'", "''", $term) . "')";
        $query  = http_build_query([
            '$filter' => $filter,
            '$select' => 'id,displayName,description',
            '$top'    => 15,
        ]);

        $result = Graph::call('GET', '/groups?' . $query);

        return array_map(fn ($g) => [
            'id'          => strtolower((string) $g['id']),
            'name'        => (string) ($g['displayName'] ?? ''),
            'description' => (string) ($g['description'] ?? ''),
        ], (array) ($result['value'] ?? []));
    }

    /**
     * Testa vilken roll en användare skulle få (från administrationssidan).
     */
    public static function test(string $emailOrOid): array
    {
        $value = trim($emailOrOid);

        if (!self::isGuid($value)) {
            try {
                $user = Graph::call('GET', '/users/' . rawurlencode($value) . '?$select=id,displayName,mail');
            } catch (RuntimeException $e) {
                // Begripligt fel när behörigheten saknas i stället för Graphs svar
                if (str_contains($e->getMessage(), 'Authorization_RequestDenied') || str_contains($e->getMessage(), ' gav 403:')) {
                    throw new RuntimeException(t('Appen saknar behörigheten User.Read.All. Lägg till den under API permissions i Entra ID och klicka på Grant admin consent.'));
                }

                if (str_contains($e->getMessage(), ' gav 404:')) {
                    throw new RuntimeException(t('Användaren hittades inte i Entra ID.'));
                }

                throw $e;
            }

            $value = (string) ($user['id'] ?? '');

            if ($value === '') {
                throw new RuntimeException(t('Användaren hittades inte i Entra ID.'));
            }
        }

        return self::resolve($value);
    }
}
