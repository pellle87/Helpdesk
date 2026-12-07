<?php
/**
 * Beställningskatalog och beställningar.
 * En beställning blir ett vanligt ärende med ticket_type = 'order'
 * plus rader i order_lines.
 */

class Catalog
{
    /**
     * Aktiva artiklar grupperade per grupp, i gruppernas ordning.
     */
    public static function grouped(bool $onlyActive = true): array
    {
        $groups = [];

        foreach (self::all($onlyActive) as $item) {
            $groups[$item['group_name']][] = $item;
        }

        return $groups;
    }

    /**
     * Alla artiklar sorterade på gruppens ordning och sedan artikelns.
     */
    public static function all(bool $onlyActive = false): array
    {
        self::syncGroups();

        return DB::all(
            'SELECT i.*
             FROM catalog_items i
             LEFT JOIN catalog_groups g ON g.name = i.group_name
             ' . ($onlyActive ? 'WHERE i.is_active = 1' : '') . '
             ORDER BY COALESCE(g.sort_order, 999999), i.group_name, i.sort_order, i.name'
        );
    }

    // -------------------------------------------------------------
    // Grupper (katalogens kategorier)
    // -------------------------------------------------------------

    /**
     * Alla grupper i ordning, med antal artiklar.
     */
    public static function groups(): array
    {
        self::syncGroups();

        return DB::all(
            'SELECT g.id, g.name, g.sort_order,
                    (SELECT COUNT(*) FROM catalog_items i WHERE i.group_name = g.name) AS item_count
             FROM catalog_groups g
             ORDER BY g.sort_order, g.name'
        );
    }

    /**
     * Skapa gruppen om den inte finns. Nya grupper hamnar sist.
     */
    public static function ensureGroup(string $name): void
    {
        $name = mb_substr(trim($name), 0, 100);

        if ($name === '' || DB::value('SELECT COUNT(*) FROM catalog_groups WHERE name = ?', [$name])) {
            return;
        }

        $last = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) FROM catalog_groups');
        DB::insert('catalog_groups', ['name' => $name, 'sort_order' => $last + 10]);
    }

    /**
     * Spara ordning (lista med grupp-id) och nya namn ([id => namn]).
     * Byter en grupp namn till ett namn som redan finns slås de ihop.
     */
    public static function saveGroups(array $order, array $names): void
    {
        DB::transaction(function () use ($order, $names) {
            foreach (array_values(array_map('intval', $order)) as $position => $groupId) {
                DB::update('catalog_groups', ['sort_order' => ($position + 1) * 10], 'id = :id', ['id' => $groupId]);
            }

            foreach ($names as $groupId => $name) {
                $group = DB::one('SELECT * FROM catalog_groups WHERE id = ?', [(int) $groupId]);
                $name  = mb_substr(trim((string) $name), 0, 100);

                if (!$group || $name === '' || $name === $group['name']) {
                    continue;
                }

                DB::query('UPDATE catalog_items SET group_name = ? WHERE group_name = ?', [$name, $group['name']]);

                if (DB::value('SELECT COUNT(*) FROM catalog_groups WHERE name = ? AND id <> ?', [$name, $group['id']])) {
                    // Namnet finns redan: artiklarna har flyttats dit, ta bort den gamla gruppen
                    DB::query('DELETE FROM catalog_groups WHERE id = ?', [$group['id']]);
                } else {
                    DB::update('catalog_groups', ['name' => $name], 'id = :id', ['id' => $group['id']]);
                }
            }
        });
    }

    /**
     * Ta bort en grupp som inte har några artiklar.
     */
    public static function deleteGroup(int $groupId): bool
    {
        $group = DB::one('SELECT * FROM catalog_groups WHERE id = ?', [$groupId]);

        if (!$group || DB::value('SELECT COUNT(*) FROM catalog_items WHERE group_name = ?', [$group['name']])) {
            return false;
        }

        DB::query('DELETE FROM catalog_groups WHERE id = ?', [$groupId]);

        return true;
    }

    /**
     * Grupper som bara finns på artiklar (t.ex. från äldre versioner) läggs in i tabellen.
     */
    private static function syncGroups(): void
    {
        $missing = DB::all(
            'SELECT DISTINCT i.group_name
             FROM catalog_items i
             LEFT JOIN catalog_groups g ON g.name = i.group_name
             WHERE g.id IS NULL'
        );

        foreach ($missing as $row) {
            self::ensureGroup($row['group_name']);
        }
    }

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM catalog_items WHERE id = ?', [$id]);
    }

    public static function groupNames(): array
    {
        self::syncGroups();

        return DB::all('SELECT name AS group_name FROM catalog_groups ORDER BY sort_order, name');
    }

    public static function orderLines(int $ticketId): array
    {
        return DB::all(
            'SELECT ol.*, u.name AS ordered_by_name
             FROM order_lines ol
             LEFT JOIN users u ON u.id = ol.ordered_by
             WHERE ol.ticket_id = ?
             ORDER BY ol.id',
            [$ticketId]
        );
    }

    /**
     * Markera en artikelrad som beställd (eller ångra). Loggas i tidslinjen.
     * Returnerar den uppdaterade raden, eller null om raden inte finns på ärendet.
     */
    public static function setOrdered(int $ticketId, int $lineId, bool $ordered, int $userId): ?array
    {
        $line = DB::one('SELECT * FROM order_lines WHERE id = ? AND ticket_id = ?', [$lineId, $ticketId]);

        if (!$line) {
            return null;
        }

        if ($ordered === ($line['ordered_at'] !== null)) {
            return $line;
        }

        DB::update('order_lines', [
            'ordered_at' => $ordered ? date('Y-m-d H:i:s') : null,
            'ordered_by' => $ordered ? $userId : null,
        ], 'id = :id', ['id' => $lineId]);

        DB::update('tickets', ['last_activity_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $ticketId]);

        $item = (int) $line['quantity'] . ' × ' . $line['item_name'];
        Tickets::logEvent($ticketId, $userId, $ordered ? 'item_ordered' : 'item_unordered', null, mb_substr($item, 0, 255));

        return DB::one('SELECT * FROM order_lines WHERE id = ?', [$lineId]);
    }

    /**
     * Validera inskickade rader från beställningsformuläret.
     *
     * $qty:   [item_id => antal]
     * $notes: [item_id => text]
     *
     * Returnerar ['lines' => [...], 'errors' => [...]]
     */
    public static function validateLines(array $qty, array $notes): array
    {
        $lines  = [];
        $errors = [];

        foreach ($qty as $itemId => $quantity) {
            $quantity = (int) $quantity;

            if ($quantity <= 0) {
                continue;
            }

            $item = self::find((int) $itemId);

            if (!$item || !$item['is_active']) {
                continue;
            }

            if ($quantity > (int) $item['max_qty']) {
                $errors[] = "Max {$item['max_qty']} st av {$item['name']}.";
                continue;
            }

            $note = trim((string) ($notes[$itemId] ?? ''));

            if ($item['needs_note'] && $note === '') {
                $errors[] = t('Fyll i "') . ($item['note_label'] ?: 'kommentar') . '" för ' . $item['name'] . '.';
                continue;
            }

            $lines[] = [
                'item'     => $item,
                'quantity' => $quantity,
                'note'     => mb_substr($note, 0, 500),
            ];
        }

        if (!$lines && !$errors) {
            $errors[] = t('Välj minst en artikel.');
        }

        return ['lines' => $lines, 'errors' => $errors];
    }

    /**
     * Skapa en beställning som ärende.
     *
     * $info: for_whom, message
     */
    public static function createOrder(array $user, array $lines, array $info): array
    {
        $subject = t('Beställning: ') . implode(', ', array_map(
            fn ($l) => $l['quantity'] . ' st ' . $l['item']['name'],
            $lines
        ));

        if (mb_strlen($subject) > 200) {
            $subject = mb_substr($subject, 0, 197) . '...';
        }

        $body = self::buildBody($user, $lines, $info);

        $categoryId = DB::value("SELECT id FROM categories WHERE name = 'Beställning' LIMIT 1");

        return DB::transaction(function () use ($user, $lines, $subject, $body, $categoryId) {
            $result = Tickets::create([
                'subject'      => $subject,
                'body'         => $body,
                'requester_id' => $user['id'],
                'created_by'   => $user['id'],
                'category_id'  => $categoryId,
                'priority'     => 'normal',
                'source'       => 'web',
                'ticket_type'  => 'order',
            ]);

            foreach ($lines as $line) {
                DB::insert('order_lines', [
                    'ticket_id'  => $result['ticket_id'],
                    'item_id'    => $line['item']['id'],
                    'item_name'  => $line['item']['name'],
                    'group_name' => $line['item']['group_name'],
                    'quantity'   => $line['quantity'],
                    'note'       => $line['note'] !== '' ? $line['note'] : null,
                ]);
            }

            return $result;
        });
    }

    /**
     * Textbeskrivning av beställningen (blir första kommentaren och syns i mail).
     */
    private static function buildBody(array $user, array $lines, array $info): string
    {
        $rows = [];

        foreach ($lines as $line) {
            $row = '- ' . $line['quantity'] . ' st ' . $line['item']['name'] . ' (' . $line['item']['group_name'] . ')';

            if ($line['note'] !== '') {
                $row .= "\n    " . ($line['item']['note_label'] ?: t('Kommentar')) . ': ' . $line['note'];
            }

            $rows[] = $row;
        }

        $text  = "Beställda artiklar:\n" . implode("\n", $rows) . "\n\n";
        $text .= t('Beställare: ') . $user['name'] . ' <' . $user['email'] . ">\n";
        $text .= t('Beställs till: ') . (trim($info['for_whom'] ?? '') !== '' ? trim($info['for_whom']) : $user['name']) . "\n";

        if (trim($info['message'] ?? '') !== '') {
            $text .= "\nÖvrigt:\n" . trim($info['message']) . "\n";
        }

        return $text;
    }
}
