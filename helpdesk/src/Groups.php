<?php
/**
 * Grupper i helpdesken.
 *
 * En grupp har medlemmar och chefer. Grupper används för behörigheter
 * (Beställ, Rapporter, instruktioner) och styr chefens möjligheter:
 * - order_approval: medlemmarnas beställningar godkänns av gruppens chef
 * - managers_see_tickets: gruppens chefer ser medlemmarnas ärenden
 */
class Groups
{
    public static function all(): array
    {
        return DB::all(
            'SELECT g.*,
                    (SELECT COUNT(*) FROM user_group_members m WHERE m.group_id = g.id AND m.is_manager = 0) AS member_count,
                    (SELECT COUNT(*) FROM user_group_members m WHERE m.group_id = g.id AND m.is_manager = 1) AS manager_count
             FROM user_groups g
             ORDER BY g.name'
        );
    }

    /**
     * id => namn, till listor med kryssrutor.
     */
    public static function options(): array
    {
        $options = [];

        foreach (DB::all('SELECT id, name FROM user_groups ORDER BY name') as $row) {
            $options[(int) $row['id']] = $row['name'];
        }

        return $options;
    }

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM user_groups WHERE id = ?', [$id]);
    }

    /**
     * Medlemmar eller chefer i en grupp.
     */
    public static function people(int $groupId, bool $managers): array
    {
        return DB::all(
            'SELECT u.id, u.name, u.email, u.role
             FROM user_group_members m
             JOIN users u ON u.id = m.user_id
             WHERE m.group_id = ? AND m.is_manager = ?
             ORDER BY u.name',
            [$groupId, $managers ? 1 : 0]
        );
    }

    /**
     * Är gruppen ett bolag? Bolagen ställs in under Katalog, och varje bolag har
     * en grupp med samma namn. Bara bolag kan ha chefer.
     */
    public static function isCompany(string $name): bool
    {
        return in_array(mb_strtolower($name), array_map('mb_strtolower', Catalog::companies()), true);
    }

    /**
     * SQL-villkor: gruppen (alias $alias) är ett bolag.
     */
    private static function companySql(string $alias, array &$params): string
    {
        $companies = Catalog::companies();

        if (!$companies) {
            return '1 = 0';
        }

        $params = array_merge($params, $companies);

        return "{$alias}.name IN (" . implode(',', array_fill(0, count($companies), '?')) . ')';
    }

    /**
     * Spara en grupp med medlemmar och chefer. Returnerar gruppens id.
     * Grupper som inte är bolag kan inte ha chefer eller chefsinställningar.
     */
    public static function save(?int $id, array $data, array $memberIds, array $managerIds): int
    {
        $name = mb_substr(trim((string) $data['name']), 0, 100);

        if ($name === '') {
            throw new InvalidArgumentException(t('Ange ett namn på gruppen.'));
        }

        $duplicate = DB::value('SELECT id FROM user_groups WHERE name = ? AND id <> ?', [$name, (int) $id]);

        if ($duplicate) {
            throw new InvalidArgumentException(t('Det finns redan en grupp med det namnet.'));
        }

        $oldName   = $id ? (string) (self::find($id)['name'] ?? '') : '';
        $isCompany = $oldName !== '' && self::isCompany($oldName);

        if (!$isCompany) {
            $managerIds                   = [];
            $data['order_approval']       = 0;
            $data['managers_see_tickets'] = 0;
        }

        $row = [
            'name'                 => $name,
            'description'          => mb_substr(trim((string) ($data['description'] ?? '')), 0, 255) ?: null,
            'order_approval'       => !empty($data['order_approval']) ? 1 : 0,
            'managers_see_tickets' => !empty($data['managers_see_tickets']) ? 1 : 0,
        ];

        $savedId = DB::transaction(function () use ($id, $row, $memberIds, $managerIds) {
            if ($id) {
                DB::update('user_groups', $row, 'id = :id', ['id' => $id]);
            } else {
                $id = (int) DB::insert('user_groups', $row);
            }

            // Medlemmar som en regel från Entra ID lagt till behåller sin märkning,
            // så att de flyttas om fältet i Entra ändras. Chefer räknas alltid som tillagda för hand.
            $fromEntra = array_map('intval', array_column(
                DB::all("SELECT user_id FROM user_group_members WHERE group_id = ? AND source = 'entra'", [$id]),
                'user_id'
            ));

            DB::query('DELETE FROM user_group_members WHERE group_id = ?', [$id]);

            $managerIds = array_unique(array_filter(array_map('intval', $managerIds)));
            $memberIds  = array_diff(array_unique(array_filter(array_map('intval', $memberIds))), $managerIds);

            foreach ($managerIds as $userId) {
                DB::insert('user_group_members', ['group_id' => $id, 'user_id' => $userId, 'is_manager' => 1]);
            }

            foreach ($memberIds as $userId) {
                DB::insert('user_group_members', [
                    'group_id'   => $id,
                    'user_id'    => $userId,
                    'is_manager' => 0,
                    'source'     => in_array($userId, $fromEntra, true) ? 'entra' : 'manual',
                ]);
            }

            return $id;
        });

        // Byter ett bolags grupp namn byter bolaget också namn.
        // Nya grupper blir inte bolag; bolag skapas under Katalog.
        if ($isCompany && $oldName !== $name) {
            Catalog::renameCompanyFromGroup($oldName, $name);
        }

        return $savedId;
    }

    /**
     * Skapa en grupp med det namnet om den saknas (används när ett bolag skapas).
     */
    public static function ensureNamed(string $name): void
    {
        $name = mb_substr(trim($name), 0, 100);

        if ($name !== '' && !DB::value('SELECT id FROM user_groups WHERE name = ?', [$name])) {
            DB::insert('user_groups', ['name' => $name]);
        }
    }

    /**
     * Byt namn på gruppen som hör till ett bolag, om den finns och det nya namnet är ledigt.
     */
    public static function renameIfExists(string $old, string $new): void
    {
        if (!DB::value('SELECT id FROM user_groups WHERE name = ?', [$new])) {
            DB::query('UPDATE user_groups SET name = ? WHERE name = ?', [mb_substr($new, 0, 100), $old]);
        }
    }

    public static function delete(int $id): void
    {
        DB::query('DELETE FROM user_groups WHERE id = ?', [$id]);
    }

    /**
     * Id:n för grupperna som användaren är med i (som medlem eller chef).
     */
    public static function idsFor(int $userId): array
    {
        static $cache = [];

        if (!isset($cache[$userId])) {
            $cache[$userId] = array_map('intval', array_column(
                DB::all('SELECT group_id FROM user_group_members WHERE user_id = ?', [$userId]),
                'group_id'
            ));
        }

        return $cache[$userId];
    }

    public static function namesFor(int $userId): array
    {
        return array_column(DB::all(
            'SELECT g.name FROM user_group_members m JOIN user_groups g ON g.id = m.group_id
             WHERE m.user_id = ? ORDER BY g.name',
            [$userId]
        ), 'name');
    }

    /**
     * Medarbetare: medlemmar i grupper där användaren är chef.
     *
     * @param string|null $setting Bara grupper där inställningen är på, t.ex. managers_see_tickets
     * @return int[]
     */
    public static function employeesOf(int $managerId, ?string $setting = null): array
    {
        if ($setting !== null && !in_array($setting, ['order_approval', 'managers_see_tickets'], true)) {
            return [];
        }

        // Bara bolag har chefer
        $params = [$managerId];
        $sql    = 'SELECT DISTINCT member.user_id
                FROM user_group_members boss
                JOIN user_groups g ON g.id = boss.group_id
                JOIN user_group_members member ON member.group_id = boss.group_id AND member.is_manager = 0
                WHERE boss.user_id = ? AND boss.is_manager = 1'
            . ($setting !== null ? " AND g.{$setting} = 1" : '');
        $sql   .= ' AND ' . self::companySql('g', $params);

        $ids = array_map('intval', array_column(DB::all($sql, $params), 'user_id'));

        // Användare som har personen som närmaste chef (inställningen gäller globalt)
        if ($setting === null || self::directSetting($setting)) {
            $direct = array_map('intval', array_column(
                DB::all('SELECT id FROM users WHERE manager_id = ?', [$managerId]),
                'id'
            ));
            $ids = array_values(array_unique(array_merge($ids, $direct)));
        }

        return $ids;
    }

    /**
     * Inställningar för närmaste chef (Administration > Grupper):
     * order_approval och managers_see_tickets.
     */
    public static function directSetting(string $setting): bool
    {
        return DB::getSetting('direct_manager_' . $setting) === '1';
    }

    public static function saveDirectSettings(bool $orderApproval, bool $seeTickets): void
    {
        DB::setSetting('direct_manager_order_approval', $orderApproval ? '1' : '0');
        DB::setSetting('direct_manager_managers_see_tickets', $seeTickets ? '1' : '0');
    }

    /**
     * Användare med rollen Chef (eller högre), till listan över chefer.
     */
    public static function managerOptions(): array
    {
        return DB::all(
            "SELECT id, name, email FROM users
             WHERE is_active = 1 AND role IN ('manager', 'operator', 'admin') AND email NOT LIKE ?
             ORDER BY name",
            ['%@' . Users::SERVICE_DOMAIN]
        );
    }

    /**
     * Chefer som ska godkänna användarens beställningar.
     * Är användaren själv chef i gruppen behövs inget godkännande där.
     *
     * @return int[]
     */
    public static function approversFor(int $userId): array
    {
        $approvers = [];

        // Närmaste chef
        if (self::directSetting('order_approval')) {
            $direct = DB::one(
                'SELECT m.id FROM users u JOIN users m ON m.id = u.manager_id AND m.is_active = 1 WHERE u.id = ?',
                [$userId]
            );

            if ($direct && (int) $direct['id'] !== $userId) {
                $approvers[] = (int) $direct['id'];
            }
        }

        return array_values(array_unique(array_merge($approvers, self::groupApproversFor($userId))));
    }

    private static function groupApproversFor(int $userId): array
    {
        $params = [$userId, $userId];
        $sql    = 'SELECT DISTINCT boss.user_id
             FROM user_group_members member
             JOIN user_groups g ON g.id = member.group_id AND g.order_approval = 1
             JOIN user_group_members boss ON boss.group_id = member.group_id AND boss.is_manager = 1
             JOIN users u ON u.id = boss.user_id AND u.is_active = 1
             WHERE member.user_id = ? AND member.is_manager = 0 AND boss.user_id <> ?
               AND ' . self::companySql('g', $params);

        return array_map('intval', array_column(DB::all($sql, $params), 'user_id'));
    }
}
