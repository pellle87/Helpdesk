<?php
/**
 * Gruppmedlemskap från fält på användarkontot i Entra ID, t.ex. companyName och department.
 *
 * Administratören lägger regler under Administration -> Grupper/bolag:
 * "department = Ekonomi -> gruppen Ekonomi". Vid inloggning med Microsoft 365 läses fälten
 * med Microsoft Graph (programbehörigheten User.Read.All) och medlemskapen uppdateras.
 *
 * Medlemskap som en regel lagt till märks med source = 'entra'. Bara de tas bort när fältet
 * ändras; grupper som lagts till för hand rörs inte.
 */

class EntraGroupRules
{
    /**
     * Fält som går att använda i regler (namnet i Graph => visningsnamn).
     */
    public static function attributes(): array
    {
        return [
            'companyName'    => t('Företag (companyName)'),
            'department'     => t('Avdelning (department)'),
            'jobTitle'       => t('Befattning (jobTitle)'),
            'officeLocation' => t('Kontor (officeLocation)'),
            'city'           => t('Ort (city)'),
            'country'        => t('Land (country)'),
            'employeeType'   => t('Anställningstyp (employeeType)'),
        ];
    }

    public static function all(): array
    {
        try {
            return DB::all(
                'SELECT r.id, r.attribute, r.value, r.group_id, g.name AS group_name
                 FROM group_attribute_rules r
                 JOIN user_groups g ON g.id = r.group_id
                 ORDER BY r.attribute, r.value, g.name'
            );
        } catch (Throwable $e) {
            // Tabellen saknas om databasen inte är migrerad än
            return [];
        }
    }

    /**
     * Ersätt alla regler. Rader utan värde eller grupp hoppas över.
     *
     * @param array<int, array{attribute:string, value:string, group_id:int|string}> $rows
     */
    public static function save(array $rows): void
    {
        $attributes = self::attributes();
        $groupIds   = array_map('intval', array_column(Groups::all(), 'id'));
        $clean      = [];

        foreach ($rows as $row) {
            $attribute = (string) ($row['attribute'] ?? '');
            $value     = mb_substr(trim((string) ($row['value'] ?? '')), 0, 255);
            $groupId   = (int) ($row['group_id'] ?? 0);

            if (!isset($attributes[$attribute]) || $value === '' || !in_array($groupId, $groupIds, true)) {
                continue;
            }

            $key         = $attribute . "\0" . mb_strtolower($value) . "\0" . $groupId;
            $clean[$key] = ['attribute' => $attribute, 'value' => $value, 'group_id' => $groupId];
        }

        DB::transaction(function () use ($clean) {
            DB::query('DELETE FROM group_attribute_rules');

            foreach ($clean as $row) {
                DB::insert('group_attribute_rules', $row);
            }
        });
    }

    /**
     * Uppdatera medlemskapen för en användare som loggat in med Microsoft 365.
     * Fel loggas men stoppar aldrig inloggningen.
     */
    public static function applyOnLogin(array $user): void
    {
        $oid = (string) ($user['m365_oid'] ?? '');

        if ($oid === '' || config('m365.client_secret', '') === '' || !Modules::enabled('m365')) {
            return;
        }

        $rules = self::all();

        if (!$rules) {
            return;
        }

        try {
            $select  = implode(',', array_keys(self::attributes()));
            $profile = Graph::call('GET', '/users/' . rawurlencode($oid) . '?$select=' . $select);
        } catch (Throwable $e) {
            error_log('Helpdesk: kunde inte läsa fälten i Entra ID: ' . $e->getMessage());
            return;
        }

        $target = self::matchingGroups($rules, $profile);

        try {
            self::sync((int) $user['id'], $target);
        } catch (Throwable $e) {
            error_log('Helpdesk: kunde inte uppdatera grupperna från Entra ID: ' . $e->getMessage());
        }
    }

    /**
     * Grupperna som användarens fält ger (skiftläget spelar ingen roll).
     *
     * @return int[]
     */
    public static function matchingGroups(array $rules, array $profile): array
    {
        $groups = [];

        foreach ($rules as $rule) {
            $actual = mb_strtolower(trim((string) ($profile[$rule['attribute']] ?? '')));

            if ($actual !== '' && $actual === mb_strtolower(trim((string) $rule['value']))) {
                $groups[] = (int) $rule['group_id'];
            }
        }

        return array_values(array_unique($groups));
    }

    /**
     * Lägg till användaren i $target och ta bort regelmedlemskap som inte längre stämmer.
     *
     * @param int[] $target
     */
    private static function sync(int $userId, array $target): void
    {
        DB::transaction(function () use ($userId, $target) {
            $current = [];

            foreach (DB::all('SELECT group_id, source FROM user_group_members WHERE user_id = ?', [$userId]) as $row) {
                $current[(int) $row['group_id']] = $row['source'];
            }

            foreach ($target as $groupId) {
                if (!isset($current[$groupId])) {
                    DB::insert('user_group_members', [
                        'group_id'   => $groupId,
                        'user_id'    => $userId,
                        'is_manager' => 0,
                        'source'     => 'entra',
                    ]);
                }
            }

            foreach ($current as $groupId => $source) {
                if ($source === 'entra' && !in_array($groupId, $target, true)) {
                    DB::query(
                        "DELETE FROM user_group_members WHERE group_id = ? AND user_id = ? AND source = 'entra' AND is_manager = 0",
                        [$groupId, $userId]
                    );
                }
            }
        });
    }
}
