<?php
/**
 * Kategorier: borttagning med flytt av ärendena till en annan kategori.
 */

class Categories
{
    /**
     * Antal ärenden som har kategorin (som huvudkategori eller bland sina kategorier).
     */
    public static function ticketCount(int $categoryId): int
    {
        return (int) DB::value(
            'SELECT COUNT(*) FROM tickets t
             WHERE t.category_id = ?
                OR t.id IN (SELECT ticket_id FROM ticket_categories WHERE category_id = ?)',
            [$categoryId, $categoryId]
        );
    }

    /**
     * Ta bort en kategori. Ärendena som har den får $targetId i stället,
     * eller ingen ersättning om $targetId är null. Varje ändrat ärende får
     * en rad i sin historik. API-tokens som skapade ärenden i kategorin
     * skapar dem i ersättningen.
     *
     * @return int Antal ärenden som flyttades
     * @throws InvalidArgumentException om kategorin eller ersättningen inte finns
     */
    public static function delete(int $categoryId, ?int $targetId, int $userId): int
    {
        if (!DB::value('SELECT id FROM categories WHERE id = ?', [$categoryId])) {
            throw new InvalidArgumentException(t('Kategorin hittades inte.'));
        }

        if ($targetId !== null) {
            if ($targetId === $categoryId || !DB::value('SELECT id FROM categories WHERE id = ?', [$targetId])) {
                throw new InvalidArgumentException(t('Välj en annan kategori att flytta ärendena till.'));
            }
        }

        return DB::transaction(function () use ($categoryId, $targetId, $userId) {
            $ticketIds = array_map('intval', array_column(DB::all(
                'SELECT id FROM tickets
                 WHERE category_id = ?
                    OR id IN (SELECT ticket_id FROM ticket_categories WHERE category_id = ?)',
                [$categoryId, $categoryId]
            ), 'id'));

            // Kategorinamnen före flytten, för historiken
            $before = [];

            foreach ($ticketIds as $ticketId) {
                $before[$ticketId] = self::idsFor($ticketId);
            }

            if ($targetId !== null) {
                // Lägg till ersättningen där den inte redan finns
                DB::query(
                    'INSERT INTO ticket_categories (ticket_id, category_id)
                     SELECT tc.ticket_id, ?
                     FROM ticket_categories tc
                     WHERE tc.category_id = ?
                       AND NOT EXISTS (
                           SELECT 1 FROM ticket_categories x
                           WHERE x.ticket_id = tc.ticket_id AND x.category_id = ?
                       )',
                    [$targetId, $categoryId, $targetId]
                );

                DB::query('UPDATE tickets SET category_id = ? WHERE category_id = ?', [$targetId, $categoryId]);
            }

            DB::query('DELETE FROM ticket_categories WHERE category_id = ?', [$categoryId]);

            // Utan ersättning blir huvudkategorin den första av ärendets övriga kategorier, eller ingen
            DB::query(
                'UPDATE tickets
                 SET category_id = (SELECT MIN(tc.category_id) FROM ticket_categories tc WHERE tc.ticket_id = tickets.id)
                 WHERE category_id = ?',
                [$categoryId]
            );

            DB::query('UPDATE api_tokens SET category_id = ? WHERE category_id = ?', [$targetId, $categoryId]);

            foreach ($ticketIds as $ticketId) {
                $old = Tickets::categoryNames($before[$ticketId]);
                $new = Tickets::categoryNames(array_values(array_diff(self::idsFor($ticketId), [$categoryId])));

                if ($old !== $new) {
                    Tickets::logEvent($ticketId, $userId, 'categories', $old, $new);
                }
            }

            DB::query('DELETE FROM categories WHERE id = ?', [$categoryId]);

            return count($ticketIds);
        });
    }

    private static function idsFor(int $ticketId): array
    {
        return array_map('intval', array_column(
            DB::all('SELECT category_id FROM ticket_categories WHERE ticket_id = ? ORDER BY category_id', [$ticketId]),
            'category_id'
        ));
    }
}
