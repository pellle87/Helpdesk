<?php
/**
 * Tidrapportering: operatörer anger tid och vad som gjorts på ett ärende.
 * Rapporten (time_report.php) används som underlag för debitering per bolag.
 */

class TimeEntries
{
    /**
     * Längsta tid för en enskild post: ett dygn.
     */
    private const MAX_MINUTES = 24 * 60;

    public static function enabled(): bool
    {
        return DB::getSetting('time_tracking_enabled') !== '0';
    }

    /**
     * Tolka en tid som operatören skrivit: 0,5 / 0.5 / 3 / 1:30 / 1h 30m / 45m.
     * Returnerar minuter eller null om det inte går att tolka.
     */
    public static function parseMinutes(string $input): ?int
    {
        $value = mb_strtolower(trim($input));
        $value = str_replace(' ', '', $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{1,2}):([0-5]\d)$/', $value, $m)) {
            $minutes = (int) $m[1] * 60 + (int) $m[2];
        } elseif (preg_match('/^(?:(\d{1,2})h)?(?:(\d{1,3})m(?:in)?)?$/', $value, $m) && $value !== '') {
            $minutes = (int) ($m[1] ?? 0) * 60 + (int) ($m[2] ?? 0);
        } elseif (preg_match('/^(\d{1,2})(?:[.,](\d{1,2}))?h?$/', $value, $m)) {
            $minutes = (int) round(((float) ($m[1] . '.' . ($m[2] ?? '0'))) * 60);
        } else {
            return null;
        }

        return $minutes >= 1 && $minutes <= self::MAX_MINUTES ? $minutes : null;
    }

    /**
     * Minuter som timmar för visning, t.ex. 90 => "1,5 h".
     */
    public static function format(int $minutes): string
    {
        $hours = round($minutes / 60, 2);
        $text  = rtrim(rtrim(number_format($hours, 2, ',', ''), '0'), ',');

        return $text . ' h';
    }

    /**
     * Minuter som timmar med två decimaler (för Excel).
     */
    public static function hours(int $minutes): float
    {
        return round($minutes / 60, 2);
    }

    public static function forTicket(int $ticketId): array
    {
        return DB::all(
            'SELECT e.*, u.name AS user_name
             FROM time_entries e
             LEFT JOIN users u ON u.id = e.user_id
             WHERE e.ticket_id = ?
             ORDER BY e.work_date, e.id',
            [$ticketId]
        );
    }

    /**
     * Lägg till tid. Bolaget sparas som det är nu, så att underlaget inte ändras senare.
     */
    public static function add(int $ticketId, int $userId, string $time, string $note, string $date): int
    {
        $minutes = self::parseMinutes($time);

        if ($minutes === null) {
            throw new InvalidArgumentException(t('Ange tiden i timmar, t.ex. 0,5 eller 1:30.'));
        }

        $note = mb_substr(trim($note), 0, 500);

        if ($note === '') {
            throw new InvalidArgumentException(t('Skriv kort vad som gjorts.'));
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date) || $date > date('Y-m-d')) {
            $date = date('Y-m-d');
        }

        $requesterId = (int) DB::value('SELECT requester_id FROM tickets WHERE id = ?', [$ticketId]);

        return DB::insert('time_entries', [
            'ticket_id' => $ticketId,
            'user_id'   => $userId,
            'work_date' => $date,
            'minutes'   => $minutes,
            'note'      => $note,
            'company'   => self::companyFor($requesterId),
        ]);
    }

    /**
     * Ta bort en post. Den som skrev den och administratörer får ta bort.
     */
    public static function delete(int $entryId, array $user): bool
    {
        $entry = DB::one('SELECT * FROM time_entries WHERE id = ?', [$entryId]);

        if (!$entry) {
            return false;
        }

        if ((int) $entry['user_id'] !== (int) $user['id'] && $user['role'] !== 'admin') {
            throw new InvalidArgumentException(t('Du kan bara ta bort din egen tid.'));
        }

        if ($entry['fortnox_invoice'] !== null) {
            throw new InvalidArgumentException(t('Tiden är fakturerad och kan inte tas bort.'));
        }

        DB::query('DELETE FROM time_entries WHERE id = ?', [$entryId]);

        return true;
    }

    /**
     * Bolaget en användare hör till: det första bolaget hen är med i,
     * annars bolaget hen senast beställde till.
     */
    public static function companyFor(int $userId): ?string
    {
        $companies = Catalog::companies();

        if ($companies) {
            $placeholders = implode(',', array_fill(0, count($companies), '?'));
            $names        = array_column(DB::all(
                "SELECT g.name FROM user_group_members m
                 JOIN user_groups g ON g.id = m.group_id
                 WHERE m.user_id = ? AND g.name IN ({$placeholders})",
                array_merge([$userId], $companies)
            ), 'name');

            foreach ($companies as $company) {
                if (in_array($company, $names, true)) {
                    return $company;
                }
            }
        }

        $ordered = trim((string) DB::value('SELECT order_company FROM users WHERE id = ?', [$userId]));

        return $ordered !== '' ? $ordered : null;
    }

    // ---------------------------------------------------------
    // Rapport
    // ---------------------------------------------------------

    /**
     * Filter för rapporten från GET.
     */
    public static function filters(array $input): array
    {
        $base = Reports::filters($input);

        return [
            'preset'  => $base['preset'],
            'from'    => $base['from'],
            'to'      => $base['to'],
            'company' => mb_substr(trim((string) ($input['company'] ?? '')), 0, 190),
            'user_id' => max(0, (int) ($input['user_id'] ?? 0)),
        ];
    }

    /**
     * Alla poster i perioden, sorterade per bolag, datum och ärende.
     */
    public static function report(array $f): array
    {
        $where  = ['e.work_date BETWEEN ? AND ?'];
        $params = [$f['from'], $f['to']];

        if ($f['company'] === '-') {
            $where[] = "(e.company IS NULL OR e.company = '')";
        } elseif ($f['company'] !== '') {
            $where[]  = 'e.company = ?';
            $params[] = $f['company'];
        }

        if ($f['user_id']) {
            $where[]  = 'e.user_id = ?';
            $params[] = $f['user_id'];
        }

        $rows = DB::all(
            'SELECT e.*, u.name AS user_name, t.subject, r.name AS requester_name
             FROM time_entries e
             JOIN tickets t      ON t.id = e.ticket_id
             JOIN users r        ON r.id = t.requester_id
             LEFT JOIN users u   ON u.id = e.user_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY e.company, e.work_date, e.ticket_id, e.id',
            $params
        );

        $byCompany = [];
        $byUser    = [];
        $total     = 0;

        foreach ($rows as $row) {
            $company = $row['company'] ?: t('Inget bolag');
            $person  = $row['user_name'] ?: t('Borttagen användare');

            $byCompany[$company] = ($byCompany[$company] ?? 0) + (int) $row['minutes'];
            $byUser[$person]     = ($byUser[$person] ?? 0) + (int) $row['minutes'];
            $total              += (int) $row['minutes'];
        }

        arsort($byUser);

        return [
            'rows'       => $rows,
            'by_company' => $byCompany,
            'by_user'    => $byUser,
            'total'      => $total,
        ];
    }

    /**
     * Bolag som förekommer i tidposterna (för filtret).
     */
    public static function companies(): array
    {
        $used = array_column(DB::all("SELECT DISTINCT company FROM time_entries WHERE company IS NOT NULL AND company <> '' ORDER BY company"), 'company');

        return array_values(array_unique(array_merge(Catalog::companies(), $used)));
    }
}
