<?php
/**
 * Notiser i webben (klockan i menyn).
 *
 * Texten byggs när notisen visas, på läsarens språk. Notiser markeras som
 * lästa när man klickar på dem eller öppnar ärendet de gäller.
 */

class Notifications
{
    public const TYPES = ['assigned', 'mentioned', 'scheduled', 'reminder', 'inbox', 'accepted', 'approval', 'approved', 'waiting', 'event'];

    /**
     * Skapa en notis. Ingen notis för det man gör själv.
     */
    public static function add(int $userId, string $type, int $ticketId, ?int $commentId, ?int $actorId, ?int $scheduleId = null): void
    {
        if (!in_array($type, self::TYPES, true) || ($actorId !== null && $userId === $actorId)) {
            return;
        }

        DB::insert('notifications', [
            'user_id'     => $userId,
            'type'        => $type,
            'ticket_id'   => $ticketId,
            'comment_id'  => $commentId,
            'schedule_id' => $scheduleId,
            'actor_id'    => $actorId,
            'created_at'  => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Påminnelse om en gemensam kalenderhändelse.
     */
    public static function addEvent(int $userId, int $eventId): void
    {
        DB::insert('notifications', [
            'user_id'    => $userId,
            'type'       => 'event',
            'ticket_id'  => null,
            'event_id'   => $eventId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function unreadCount(int $userId): int
    {
        return (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$userId]);
    }

    /**
     * De senaste notiserna, färdiga att visa.
     */
    public static function latest(int $userId, int $limit = 20): array
    {
        $rows = DB::all(
            'SELECT n.*, t.subject, a.name AS actor_name, c.body AS comment_body,
                    s.title AS schedule_title, s.starts_at, s.ends_at,
                    e.title AS event_title, e.description AS event_description,
                    e.starts_at AS event_starts_at, e.ends_at AS event_ends_at, e.all_day AS event_all_day
             FROM notifications n
             LEFT JOIN tickets t  ON t.id = n.ticket_id
             LEFT JOIN calendar_events e ON e.id = n.event_id
             LEFT JOIN users a    ON a.id = n.actor_id
             LEFT JOIN comments c ON c.id = n.comment_id
             LEFT JOIN ticket_schedules s ON s.id = n.schedule_id
             WHERE n.user_id = ? AND (t.id IS NOT NULL OR e.id IS NOT NULL)
             ORDER BY n.created_at DESC, n.id DESC
             LIMIT ' . (int) $limit,
            [$userId]
        );

        return array_map(fn ($row) => self::present($row), $rows);
    }

    /**
     * Markera notiser som lästa. Utan id:n markeras alla.
     *
     * @param int[]|null $ids
     */
    public static function markRead(int $userId, ?array $ids = null): void
    {
        $now = date('Y-m-d H:i:s');

        // Inkorgsnotiser är olästa tills ärendet tas emot eller avvisas (Inbox::leave)
        if ($ids === null) {
            DB::query(
                "UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL AND type NOT IN ('inbox', 'approval')",
                [$now, $userId]
            );
            return;
        }

        $ids = array_values(array_filter(array_map('intval', $ids)));

        if (!$ids) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        DB::query(
            "UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL AND type NOT IN ('inbox', 'approval') AND id IN ({$placeholders})",
            array_merge([$now, $userId], $ids)
        );
    }

    /**
     * Man har öppnat ärendet, så dess notiser är lästa.
     */
    public static function markTicketRead(int $userId, int $ticketId): void
    {
        DB::query(
            "UPDATE notifications SET read_at = ? WHERE user_id = ? AND ticket_id = ? AND read_at IS NULL AND type NOT IN ('inbox', 'approval')",
            [date('Y-m-d H:i:s'), $userId, $ticketId]
        );
    }

    /**
     * Ta bort gamla lästa notiser (körs av cron).
     */
    public static function cleanup(int $days = 90): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);

        return DB::query('DELETE FROM notifications WHERE created_at < ? AND read_at IS NOT NULL', [$cutoff])->rowCount();
    }

    private static function present(array $row): array
    {
        // Påminnelse om en gemensam kalenderhändelse
        if ($row['type'] === 'event') {
            $event = [
                'starts_at' => $row['event_starts_at'],
                'ends_at'   => $row['event_ends_at'],
                'all_day'   => (int) $row['event_all_day'],
            ];

            return [
                'id'      => (int) $row['id'],
                'type'    => 'event',
                'text'    => t('Påminnelse: {title}', ['title' => $row['event_title']]),
                'subject' => $row['event_title'],
                'snippet' => CalendarEvents::formatRange($event) . ($row['event_description'] ? ' · ' . mb_strimwidth(preg_replace('/\s+/u', ' ', $row['event_description']), 0, 110, '...') : ''),
                'url'     => url('calendar.php', ['month' => substr($row['event_starts_at'], 0, 7)]),
                'unread'  => $row['read_at'] === null,
                'ago'     => time_ago($row['created_at']),
            ];
        }

        $vars = [
            'name'    => $row['actor_name'] ?: t('Någon'),
            'id'      => (int) $row['ticket_id'],
            'subject' => $row['subject'],
        ];

        $when = $row['starts_at'] ? Schedules::formatRange($row['starts_at'], $row['ends_at']) : '';

        $text = match ($row['type']) {
            'assigned'  => t('{name} tilldelade dig ärende #{id}', $vars),
            'mentioned' => t('{name} nämnde dig i ärende #{id}', $vars),
            'scheduled' => t('{name} planerade in dig {when}', $vars + ['when' => $when]),
            'reminder'  => t('Påminnelse: börjar {when}', ['when' => $when]),
            'inbox'     => t('{name} skickade in ett nytt ärende #{id}', $vars),
            'accepted'  => t('Ditt ärende #{id} är mottaget', $vars),
            'approval'  => t('{name} behöver ditt godkännande för beställning #{id}', $vars),
            'approved'  => t('Din beställning #{id} är godkänd av {name}', $vars),
            'waiting'   => t('Ärende #{id} väntar på ditt svar', $vars),
            default     => '#' . $vars['id'],
        };

        $snippet = match (true) {
            $row['type'] === 'mentioned' && $row['comment_body'] !== null => $row['comment_body'],
            in_array($row['type'], ['scheduled', 'reminder'], true) && $row['schedule_title'] => $row['schedule_title'],
            default => $row['subject'],
        };

        $snippet = preg_replace('/\s+/u', ' ', trim((string) $snippet));

        if (mb_strlen($snippet) > 140) {
            $snippet = mb_substr($snippet, 0, 137) . '...';
        }

        $anchor = $row['comment_id'] ? '#comment-' . (int) $row['comment_id'] : '';

        return [
            'id'      => (int) $row['id'],
            'type'    => $row['type'],
            'text'    => $text,
            'subject' => $row['subject'],
            'snippet' => $snippet,
            'url'     => url('ticket.php', ['id' => (int) $row['ticket_id']]) . $anchor,
            'unread'  => $row['read_at'] === null,
            'ago'     => time_ago($row['created_at']),
        ];
    }
}
