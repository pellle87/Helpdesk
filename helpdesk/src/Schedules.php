<?php
/**
 * Planerade tider på ärenden: deltagare, påminnelser och kalender.
 *
 * En planerad tid hör till ett ärende och har deltagare. Deltagarna ser tiden
 * i sin kalender och får påminnelser (notis i webben och mail) så många
 * minuter före start som valts.
 */

class Schedules
{
    /** Påminnelser som går att välja: minuter före start => text */
    public const REMINDERS = [
        0    => 'När det börjar',
        15   => '15 minuter före',
        60   => '1 timme före',
        1440 => '1 dag före',
    ];

    /** Förvalt när man planerar */
    public const DEFAULT_REMINDERS = [60];

    /**
     * Texterna i REMINDERS översätts med t($text). Den här listan gör att
     * ordlistan hittar dem (konstanter kan inte anropa t()).
     */
    public static function reminderLabels(): array
    {
        return [
            0    => t('När det börjar'),
            15   => t('15 minuter före'),
            60   => t('1 timme före'),
            1440 => t('1 dag före'),
        ];
    }

    public static function find(int $id): ?array
    {
        return DB::one(
            'SELECT s.*, t.subject AS ticket_subject, u.name AS created_by_name
             FROM ticket_schedules s
             JOIN tickets t ON t.id = s.ticket_id
             LEFT JOIN users u ON u.id = s.created_by
             WHERE s.id = ?',
            [$id]
        );
    }

    /**
     * Planerade tider på ett ärende, med deltagare och påminnelser.
     */
    public static function forTicket(int $ticketId): array
    {
        $rows = DB::all(
            'SELECT s.*, u.name AS created_by_name
             FROM ticket_schedules s
             LEFT JOIN users u ON u.id = s.created_by
             WHERE s.ticket_id = ?
             ORDER BY s.starts_at',
            [$ticketId]
        );

        foreach ($rows as &$row) {
            $row['users']     = self::users((int) $row['id']);
            $row['reminders'] = array_map('intval', array_column(
                DB::all('SELECT minutes_before FROM schedule_reminders WHERE schedule_id = ? ORDER BY minutes_before DESC', [$row['id']]),
                'minutes_before'
            ));
        }

        return $rows;
    }

    public static function users(int $scheduleId): array
    {
        return DB::all(
            'SELECT u.id, u.name, u.email
             FROM schedule_users su
             JOIN users u ON u.id = su.user_id
             WHERE su.schedule_id = ?
             ORDER BY u.name',
            [$scheduleId]
        );
    }

    /**
     * Skapa eller ändra en planerad tid.
     *
     * $data: starts_at, ends_at, title, note, user_ids[], reminders[]
     * Returnerar id. Nya deltagare får notis och mail.
     */
    public static function save(int $ticketId, ?int $scheduleId, array $data, int $byUserId): int
    {
        $start = self::parseDateTime((string) ($data['starts_at'] ?? ''));
        $end   = self::parseDateTime((string) ($data['ends_at'] ?? ''));

        if ($start === null) {
            throw new InvalidArgumentException(t('Ange när det börjar.'));
        }

        if ($end !== null && $end <= $start) {
            throw new InvalidArgumentException(t('Slutet måste vara efter starten.'));
        }

        $ticket = Tickets::find($ticketId);

        if (!$ticket) {
            throw new InvalidArgumentException(t('Ärendet hittades inte.'));
        }

        $values = [
            'ticket_id' => $ticketId,
            'title'     => mb_substr(trim((string) ($data['title'] ?? '')), 0, 200) ?: null,
            'starts_at' => $start,
            'ends_at'   => $end,
            'note'      => mb_substr(trim((string) ($data['note'] ?? '')), 0, 1000) ?: null,
        ];

        // Deltagare: de valda, och alltid den som planerar
        $userIds   = array_map('intval', (array) ($data['user_ids'] ?? []));
        $userIds[] = $byUserId;
        $userIds   = self::validUsers($userIds);

        $reminders = array_values(array_intersect(
            array_map('intval', (array) ($data['reminders'] ?? [])),
            array_keys(self::REMINDERS)
        ));

        $before = [];

        if ($scheduleId) {
            $existing = DB::one('SELECT * FROM ticket_schedules WHERE id = ? AND ticket_id = ?', [$scheduleId, $ticketId]);

            if (!$existing) {
                throw new InvalidArgumentException(t('Den planerade tiden hittades inte.'));
            }

            $before = array_map('intval', array_column(self::users($scheduleId), 'id'));
            DB::update('ticket_schedules', $values, 'id = :id', ['id' => $scheduleId]);
            $changedTime = $existing['starts_at'] !== $start;
        } else {
            $scheduleId  = DB::insert('ticket_schedules', $values + ['created_by' => $byUserId]);
            $changedTime = true;
        }

        DB::query('DELETE FROM schedule_users WHERE schedule_id = ?', [$scheduleId]);

        foreach ($userIds as $userId) {
            DB::insert('schedule_users', ['schedule_id' => $scheduleId, 'user_id' => $userId]);

            // En användare som planeras in måste kunna se ärendet.
            // Operatörer ser redan allt och ska inte få mail om varje kommentar.
            $role = DB::value('SELECT role FROM users WHERE id = ?', [$userId]);

            if (!in_array($role, ['operator', 'admin'], true)) {
                Tickets::addParticipant($ticketId, $userId, $byUserId);
            }
        }

        // Påminnelser: behåll skickade om tiden inte ändrats, annars börja om
        $sent = $changedTime ? [] : array_column(
            DB::all('SELECT minutes_before, sent_at FROM schedule_reminders WHERE schedule_id = ? AND sent_at IS NOT NULL', [$scheduleId]),
            'sent_at',
            'minutes_before'
        );

        DB::query('DELETE FROM schedule_reminders WHERE schedule_id = ?', [$scheduleId]);

        foreach ($reminders as $minutes) {
            $remindAt = strtotime($start) - $minutes * 60;

            DB::insert('schedule_reminders', [
                'schedule_id'    => $scheduleId,
                'minutes_before' => $minutes,
                // Påminnelser som redan har passerat skickas inte i efterhand
                'sent_at'        => $sent[$minutes] ?? ($remindAt < time() - 60 ? date('Y-m-d H:i:s') : null),
            ]);
        }

        Tickets::logEvent($ticketId, $byUserId, 'scheduled', null, self::formatRange($start, $end));

        // Nya deltagare (inte den som planerar) får notis och mail
        $added = array_values(array_diff($userIds, $before, [$byUserId]));

        if ($added) {
            Notifier::scheduled($scheduleId, $added, $byUserId);
        }

        return $scheduleId;
    }

    public static function delete(int $ticketId, int $scheduleId, int $byUserId): void
    {
        $schedule = DB::one('SELECT * FROM ticket_schedules WHERE id = ? AND ticket_id = ?', [$scheduleId, $ticketId]);

        if (!$schedule) {
            return;
        }

        DB::query('DELETE FROM ticket_schedules WHERE id = ?', [$scheduleId]);
        DB::query('DELETE FROM notifications WHERE schedule_id = ?', [$scheduleId]);
        Tickets::logEvent($ticketId, $byUserId, 'unscheduled', self::formatRange($schedule['starts_at'], $schedule['ends_at']), null);
    }

    /**
     * Skicka påminnelser som är på tur (körs av cron varje minut).
     */
    public static function sendDueReminders(): int
    {
        $due = DB::all(
            'SELECT r.schedule_id, r.minutes_before, s.starts_at
             FROM schedule_reminders r
             JOIN ticket_schedules s ON s.id = r.schedule_id
             WHERE r.sent_at IS NULL'
        );

        $sent = 0;

        foreach ($due as $row) {
            $remindAt = strtotime($row['starts_at']) - (int) $row['minutes_before'] * 60;

            if ($remindAt > time()) {
                continue;
            }

            // Markera först, så att en påminnelse aldrig skickas två gånger
            DB::query(
                'UPDATE schedule_reminders SET sent_at = ? WHERE schedule_id = ? AND minutes_before = ? AND sent_at IS NULL',
                [date('Y-m-d H:i:s'), $row['schedule_id'], $row['minutes_before']]
            );

            // Mer än en timme sen (t.ex. om cron stått still): hoppa över
            if ($remindAt < time() - 3600) {
                continue;
            }

            Notifier::reminder((int) $row['schedule_id'], (int) $row['minutes_before']);
            $sent++;
        }

        return $sent;
    }

    /**
     * Planerade tider för kalendern mellan två datum.
     * $userId = null visar allas (bara operatörer).
     */
    public static function between(string $from, string $to, ?int $userId): array
    {
        $params = [$from . ' 00:00:00', $to . ' 23:59:59'];
        $join   = '';

        if ($userId !== null) {
            $join     = 'JOIN schedule_users mine ON mine.schedule_id = s.id AND mine.user_id = ?';
            $params   = array_merge([$userId], $params);
        }

        $rows = DB::all(
            "SELECT s.*, t.subject AS ticket_subject, t.status AS ticket_status
             FROM ticket_schedules s
             JOIN tickets t ON t.id = s.ticket_id
             {$join}
             WHERE s.starts_at BETWEEN ? AND ?
             ORDER BY s.starts_at",
            $params
        );

        foreach ($rows as &$row) {
            $row['users'] = self::users((int) $row['id']);
        }

        return $rows;
    }

    /**
     * Titel att visa: egen titel eller ärendets ämne.
     */
    public static function title(array $schedule): string
    {
        return ($schedule['title'] ?? '') !== '' && $schedule['title'] !== null
            ? $schedule['title']
            : ($schedule['ticket_subject'] ?? '');
    }

    public static function formatRange(string $start, ?string $end): string
    {
        $text = date('Y-m-d H:i', strtotime($start));

        if ($end) {
            $text .= ' – ' . (substr($end, 0, 10) === substr($start, 0, 10)
                ? date('H:i', strtotime($end))
                : date('Y-m-d H:i', strtotime($end)));
        }

        return $text;
    }

    /**
     * "2026-12-08T09:30" eller "2026-12-08 09:30" till databasformat.
     */
    private static function parseDateTime(string $value): ?string
    {
        $value = trim(str_replace('T', ' ', $value));

        if ($value === '') {
            return null;
        }

        $time = strtotime($value);

        return $time ? date('Y-m-d H:i:00', $time) : null;
    }

    /**
     * Bara aktiva, riktiga konton (inga API-konton).
     *
     * @return int[]
     */
    private static function validUsers(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, fn ($id) => $id > 0)));

        if (!$userIds) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $users        = DB::all("SELECT id, email FROM users WHERE is_active = 1 AND id IN ({$placeholders})", $userIds);

        return array_values(array_map(
            fn ($user) => (int) $user['id'],
            array_filter($users, fn ($user) => !Users::isServiceAccount($user))
        ));
    }
}
