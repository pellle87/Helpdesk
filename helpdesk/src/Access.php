<?php
/**
 * Behörigheter till delar av helpdesken, för grupper eller enskilda användare.
 *
 * - order:   Beställ. Utan några tilldelningar får alla beställa.
 * - reports: Rapporter. Administratörer har alltid tillgång. Andra får det via
 *            tilldelning. Chefer och användare ser då bara sina medarbetares ärenden.
 */
class Access
{
    public const PERMISSIONS = ['order', 'reports'];

    public static function labels(): array
    {
        return [
            'order'   => t('Beställ'),
            'reports' => t('Rapporter'),
        ];
    }

    /**
     * Får användaren använda delen?
     */
    public static function can(?array $user, string $permission): bool
    {
        if (!$user) {
            return false;
        }

        if ($permission === 'order') {
            // Beställningskatalogen är en modul som kan vara avstängd
            if (!Modules::enabled('catalog')) {
                return false;
            }

            if (Auth::isOperator($user) || !self::hasGrants('order')) {
                return true;
            }
        }

        if ($permission === 'reports' && Auth::isAdmin($user)) {
            return true;
        }

        return self::isGranted($user, $permission);
    }

    private static function hasGrants(string $permission): bool
    {
        return (bool) DB::value('SELECT 1 FROM access_grants WHERE permission = ? LIMIT 1', [$permission]);
    }

    private static function isGranted(array $user, string $permission): bool
    {
        $groupIds = Groups::idsFor((int) $user['id']);
        $params   = [$permission, (int) $user['id']];
        $sql      = 'SELECT 1 FROM access_grants WHERE permission = ? AND (user_id = ?';

        if ($groupIds) {
            $sql   .= ' OR group_id IN (' . implode(',', array_fill(0, count($groupIds), '?')) . ')';
            $params = array_merge($params, $groupIds);
        }

        return (bool) DB::value($sql . ') LIMIT 1', $params);
    }

    /**
     * Tilldelningar för en behörighet: ['groups' => [id, ...], 'users' => [[id, name, email], ...]]
     */
    public static function grants(string $permission): array
    {
        return [
            'groups' => array_map('intval', array_column(
                DB::all('SELECT group_id FROM access_grants WHERE permission = ? AND group_id IS NOT NULL', [$permission]),
                'group_id'
            )),
            'users'  => DB::all(
                'SELECT u.id, u.name, u.email
                 FROM access_grants a JOIN users u ON u.id = a.user_id
                 WHERE a.permission = ? ORDER BY u.name',
                [$permission]
            ),
        ];
    }

    public static function saveGrants(string $permission, array $groupIds, array $userIds): void
    {
        if (!in_array($permission, self::PERMISSIONS, true)) {
            return;
        }

        DB::transaction(function () use ($permission, $groupIds, $userIds) {
            DB::query('DELETE FROM access_grants WHERE permission = ?', [$permission]);

            foreach (array_unique(array_filter(array_map('intval', $groupIds))) as $groupId) {
                DB::insert('access_grants', ['permission' => $permission, 'group_id' => $groupId]);
            }

            foreach (array_unique(array_filter(array_map('intval', $userIds))) as $userId) {
                DB::insert('access_grants', ['permission' => $permission, 'user_id' => $userId]);
            }
        });
    }

    /**
     * Vilka beställares ärenden användaren får se i rapporterna.
     * null = alla (administratörer och operatörer), annars en lista med användar-id.
     */
    public static function reportScope(array $user): ?array
    {
        if (Auth::isOperator($user)) {
            return null;
        }

        return Groups::employeesOf((int) $user['id']);
    }
}
