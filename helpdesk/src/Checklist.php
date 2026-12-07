<?php
/**
 * Checklista på ett ärende. Alla punkter måste vara avbockade
 * innan ärendet kan få status Löst eller Stängt.
 */
class Checklist
{
    /**
     * Punkterna i ordning, med namn på den som bockade av.
     */
    public static function items(int $ticketId): array
    {
        return DB::all(
            'SELECT c.*, u.name AS done_by_name
               FROM ticket_checklist c
               LEFT JOIN users u ON u.id = c.done_by
              WHERE c.ticket_id = ?
              ORDER BY c.sort_order, c.id',
            [$ticketId]
        );
    }

    /**
     * Punkterna som JSON-vänliga rader till webbläsaren.
     */
    public static function forClient(int $ticketId): array
    {
        return array_map(fn ($item) => [
            'id'    => (int) $item['id'],
            'title' => $item['title'],
            'done'  => $item['done_at'] !== null,
            'info'  => $item['done_at'] !== null
                ? t('Klar {date} av {name}', ['date' => format_datetime($item['done_at']), 'name' => $item['done_by_name'] ?? '-'])
                : '',
        ], self::items($ticketId));
    }

    public static function openCount(int $ticketId): int
    {
        return (int) DB::value(
            'SELECT COUNT(*) FROM ticket_checklist WHERE ticket_id = ? AND done_at IS NULL',
            [$ticketId]
        );
    }

    public static function isComplete(int $ticketId): bool
    {
        return self::openCount($ticketId) === 0;
    }

    /**
     * Kasta ett fel om något på checklistan inte är klart.
     */
    public static function assertComplete(int $ticketId): void
    {
        $open = self::openCount($ticketId);

        if ($open > 0) {
            throw new InvalidArgumentException(self::blockedMessage($open));
        }
    }

    public static function blockedMessage(int $open): string
    {
        return $open === 1
            ? t('Checklistan måste vara klar innan ärendet kan lösas. 1 punkt återstår.')
            : t('Checklistan måste vara klar innan ärendet kan lösas. {count} punkter återstår.', ['count' => $open]);
    }

    public static function add(int $ticketId, string $title, int $userId): ?int
    {
        $title = mb_substr(trim($title), 0, 255);

        if ($title === '') {
            return null;
        }

        $order = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM ticket_checklist WHERE ticket_id = ?', [$ticketId]);

        $id = DB::insert('ticket_checklist', [
            'ticket_id'  => $ticketId,
            'title'      => $title,
            'sort_order' => $order,
            'created_by' => $userId,
        ]);

        Tickets::logEvent($ticketId, $userId, 'checklist_added', null, $title);

        return $id;
    }

    /**
     * Bocka av eller ångra. Returnerar false om punkten inte finns.
     */
    public static function setDone(int $ticketId, int $itemId, bool $done, int $userId): bool
    {
        $item = self::find($ticketId, $itemId);

        if (!$item) {
            return false;
        }

        if (($item['done_at'] !== null) === $done) {
            return true;
        }

        DB::update('ticket_checklist', [
            'done_at' => $done ? date('Y-m-d H:i:s') : null,
            'done_by' => $done ? $userId : null,
        ], 'id = :id', ['id' => $itemId]);

        Tickets::logEvent($ticketId, $userId, $done ? 'checklist_done' : 'checklist_undone', null, $item['title']);

        return true;
    }

    public static function delete(int $ticketId, int $itemId, int $userId): bool
    {
        $item = self::find($ticketId, $itemId);

        if (!$item) {
            return false;
        }

        DB::query('DELETE FROM ticket_checklist WHERE id = ?', [$itemId]);
        Tickets::logEvent($ticketId, $userId, 'checklist_removed', $item['title'], null);

        return true;
    }

    private static function find(int $ticketId, int $itemId): ?array
    {
        return DB::one('SELECT * FROM ticket_checklist WHERE id = ? AND ticket_id = ?', [$itemId, $ticketId]);
    }
}
