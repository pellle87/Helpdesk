<?php
/**
 * Beställningskatalog och beställningar.
 * En beställning blir ett vanligt ärende med ticket_type = 'order'
 * plus rader i order_lines.
 */

class Catalog
{
    /**
     * Aktiva artiklar grupperade per grupp.
     */
    public static function grouped(bool $onlyActive = true): array
    {
        $sql = 'SELECT * FROM catalog_items';

        if ($onlyActive) {
            $sql .= ' WHERE is_active = 1';
        }

        $groups = [];

        foreach (DB::all($sql . ' ORDER BY sort_order, name') as $item) {
            $groups[$item['group_name']][] = $item;
        }

        return $groups;
    }

    public static function all(): array
    {
        return DB::all('SELECT * FROM catalog_items ORDER BY sort_order, name');
    }

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM catalog_items WHERE id = ?', [$id]);
    }

    public static function groupNames(): array
    {
        return DB::all('SELECT DISTINCT group_name FROM catalog_items ORDER BY group_name');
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
