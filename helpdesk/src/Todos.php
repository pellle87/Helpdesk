<?php
/**
 * Att göra-listor för operatörer.
 *
 * Varje operatör har en personlig lista som skapas automatiskt.
 * Gemensamma listor har en ägare och valfria operatörer som medlemmar.
 * Alla medlemmar kan lägga till, bocka av och ta bort punkter.
 * Bara ägaren kan byta namn, ändra medlemmar och ta bort listan.
 */

class Todos
{
    /**
     * Operatörens personliga lista (skapas vid behov).
     */
    public static function personalList(int $userId): array
    {
        $list = DB::one('SELECT * FROM todo_lists WHERE owner_id = ? AND is_personal = 1', [$userId]);

        if ($list) {
            return $list;
        }

        $id = DB::insert('todo_lists', [
            // Visas översatt i todo.php, sparas alltid på svenska
            'name'        => 'Mina att göra',
            'owner_id'    => $userId,
            'is_personal' => 1,
        ]);

        DB::insert('todo_list_members', ['list_id' => $id, 'user_id' => $userId]);

        return DB::one('SELECT * FROM todo_lists WHERE id = ?', [$id]);
    }

    /**
     * Alla listor operatören är med i, personliga först, med antal öppna punkter.
     */
    public static function listsFor(int $userId): array
    {
        self::personalList($userId);

        return DB::all(
            'SELECT l.*,
                    (SELECT COUNT(*) FROM todo_items i WHERE i.list_id = l.id AND i.done_at IS NULL) AS open_count,
                    (SELECT COUNT(*) FROM todo_list_members m2 WHERE m2.list_id = l.id) AS member_count
             FROM todo_lists l
             JOIN todo_list_members m ON m.list_id = l.id AND m.user_id = ?
             ORDER BY l.is_personal DESC, l.name',
            [$userId]
        );
    }

    /**
     * Hämta en lista om användaren är medlem i den.
     */
    public static function findForUser(int $listId, int $userId): ?array
    {
        return DB::one(
            'SELECT l.*
             FROM todo_lists l
             JOIN todo_list_members m ON m.list_id = l.id AND m.user_id = ?
             WHERE l.id = ?',
            [$userId, $listId]
        );
    }

    public static function members(int $listId): array
    {
        return DB::all(
            'SELECT u.id, u.name, u.email
             FROM todo_list_members m
             JOIN users u ON u.id = m.user_id
             WHERE m.list_id = ?
             ORDER BY u.name',
            [$listId]
        );
    }

    public static function items(int $listId): array
    {
        return DB::all(
            'SELECT i.*,
                    a.name  AS assignee_name,
                    d.name  AS done_by_name,
                    t.subject AS ticket_subject
             FROM todo_items i
             LEFT JOIN users a   ON a.id = i.assigned_to
             LEFT JOIN users d   ON d.id = i.done_by
             LEFT JOIN tickets t ON t.id = i.ticket_id
             WHERE i.list_id = ?
             ORDER BY i.done_at IS NOT NULL,
                      i.done_at DESC,
                      i.due_date IS NULL,
                      i.due_date,
                      i.id',
            [$listId]
        );
    }

    /**
     * Antal öppna punkter för operatören: i personliga listan plus
     * punkter som tilldelats hen i gemensamma listor. Visas i menyn.
     */
    public static function openCount(int $userId): int
    {
        return (int) DB::value(
            'SELECT COUNT(*)
             FROM todo_items i
             JOIN todo_lists l ON l.id = i.list_id
             WHERE i.done_at IS NULL
               AND ((l.is_personal = 1 AND l.owner_id = ?) OR i.assigned_to = ?)',
            [$userId, $userId]
        );
    }

    // ---------------------------------------------------------
    // Listor
    // ---------------------------------------------------------

    /**
     * Skapa en gemensam lista. Skaparen blir ägare och medlem.
     */
    public static function createList(int $ownerId, string $name, array $memberIds): int
    {
        return DB::transaction(function () use ($ownerId, $name, $memberIds) {
            $listId = DB::insert('todo_lists', [
                'name'     => self::cleanName($name),
                'owner_id' => $ownerId,
            ]);

            self::setMembers($listId, $ownerId, $memberIds);

            return $listId;
        });
    }

    public static function updateList(int $listId, int $ownerId, string $name, array $memberIds): void
    {
        DB::transaction(function () use ($listId, $ownerId, $name, $memberIds) {
            DB::update('todo_lists', ['name' => self::cleanName($name)], 'id = :id', ['id' => $listId]);

            self::setMembers($listId, $ownerId, $memberIds);

            // Punkter tilldelade någon som inte längre är med blir otilldelade
            DB::query(
                'UPDATE todo_items SET assigned_to = NULL
                 WHERE list_id = ? AND assigned_to IS NOT NULL
                   AND assigned_to NOT IN (SELECT user_id FROM todo_list_members WHERE list_id = ?)',
                [$listId, $listId]
            );
        });
    }

    public static function deleteList(int $listId): void
    {
        DB::query('DELETE FROM todo_lists WHERE id = ? AND is_personal = 0', [$listId]);
    }

    /**
     * Sätt medlemmar. Bara aktiva operatörer räknas, och ägaren är alltid med.
     */
    private static function setMembers(int $listId, int $ownerId, array $memberIds): void
    {
        $operatorIds = array_map('intval', array_column(Users::operators(), 'id'));
        $memberIds   = array_map('intval', $memberIds);
        $memberIds[] = $ownerId;
        $memberIds   = array_unique(array_intersect($memberIds, array_merge($operatorIds, [$ownerId])));

        DB::query('DELETE FROM todo_list_members WHERE list_id = ?', [$listId]);

        foreach ($memberIds as $userId) {
            DB::insert('todo_list_members', ['list_id' => $listId, 'user_id' => $userId]);
        }
    }

    private static function cleanName(string $name): string
    {
        $name = trim($name);

        return mb_substr($name !== '' ? $name : t('Ny lista'), 0, 100);
    }

    // ---------------------------------------------------------
    // Punkter
    // ---------------------------------------------------------

    /**
     * Lägg till en punkt. "#123" i texten kopplas till ärende 123 om det finns.
     */
    public static function addItem(array $list, int $userId, string $title, ?string $dueDate, ?int $assignedTo): int
    {
        $title = trim($title);

        if ($title === '') {
            throw new InvalidArgumentException(t('Skriv vad som ska göras.'));
        }

        $ticketId = null;

        if (preg_match('/#(\d+)/', $title, $m) && DB::value('SELECT 1 FROM tickets WHERE id = ?', [(int) $m[1]])) {
            $ticketId = (int) $m[1];
        }

        if ($dueDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
            $dueDate = null;
        }

        // Bara medlemmar i listan kan tilldelas. I personliga listan är det ägaren.
        if ($list['is_personal'] || ($assignedTo && !self::isMember((int) $list['id'], $assignedTo))) {
            $assignedTo = null;
        }

        return DB::insert('todo_items', [
            'list_id'     => $list['id'],
            'title'       => mb_substr($title, 0, 255),
            'due_date'    => $dueDate,
            'assigned_to' => $assignedTo,
            'ticket_id'   => $ticketId,
            'created_by'  => $userId,
        ]);
    }

    public static function isMember(int $listId, int $userId): bool
    {
        return (bool) DB::value(
            'SELECT 1 FROM todo_list_members WHERE list_id = ? AND user_id = ?',
            [$listId, $userId]
        );
    }

    /**
     * Hämta en punkt om användaren är medlem i dess lista.
     */
    public static function findItemForUser(int $itemId, int $userId): ?array
    {
        return DB::one(
            'SELECT i.*
             FROM todo_items i
             JOIN todo_list_members m ON m.list_id = i.list_id AND m.user_id = ?
             WHERE i.id = ?',
            [$userId, $itemId]
        );
    }

    public static function toggleItem(array $item, int $userId): bool
    {
        $done = $item['done_at'] === null;

        DB::update('todo_items', [
            'done_at' => $done ? date('Y-m-d H:i:s') : null,
            'done_by' => $done ? $userId : null,
        ], 'id = :id', ['id' => $item['id']]);

        return $done;
    }

    public static function deleteItem(array $item): void
    {
        DB::query('DELETE FROM todo_items WHERE id = ?', [$item['id']]);
    }

    public static function clearDone(int $listId): void
    {
        DB::query('DELETE FROM todo_items WHERE list_id = ? AND done_at IS NOT NULL', [$listId]);
    }
}
