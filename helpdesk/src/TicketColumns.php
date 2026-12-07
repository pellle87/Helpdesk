<?php
/**
 * Kolumnerna i ärendelistan: ordning och vilka som visas, sparat per användare.
 */

class TicketColumns
{
    /** Alla kolumner i standardordning */
    public const ALL = ['id', 'subject', 'status', 'priority', 'category', 'requester', 'assignee', 'created', 'updated'];

    /** Dolda tills man slår på dem */
    public const DEFAULT_HIDDEN = ['category'];

    /** Kan flyttas men inte döljas */
    public const LOCKED = ['subject'];

    /** Bara för operatörer (användare ser bara sina egna ärenden) */
    public const OPERATOR_ONLY = ['requester', 'assignee'];

    /**
     * Kolumnerna för användaren i vald ordning: [['key' => 'id', 'visible' => true], ...]
     */
    public static function forUser(array $user, bool $isOperator): array
    {
        $saved  = json_decode((string) ($user['list_columns'] ?? ''), true);
        $order  = is_array($saved['order'] ?? null) ? $saved['order'] : [];
        $hidden = is_array($saved['hidden'] ?? null) ? $saved['hidden'] : self::DEFAULT_HIDDEN;

        $available = array_values(array_filter(
            self::ALL,
            fn ($key) => $isOperator || !in_array($key, self::OPERATOR_ONLY, true)
        ));

        // Sparad ordning först, sedan nya kolumner som tillkommit sedan dess
        $keys = array_values(array_unique(array_merge(
            array_values(array_intersect($order, $available)),
            $available
        )));

        return array_map(fn ($key) => [
            'key'     => $key,
            'visible' => in_array($key, self::LOCKED, true) || !in_array($key, $hidden, true),
            'locked'  => in_array($key, self::LOCKED, true),
        ], $keys);
    }

    /**
     * Spara ordning och dolda kolumner. Okända nycklar ignoreras.
     */
    public static function save(int $userId, array $order, array $hidden): void
    {
        $order  = array_values(array_unique(array_intersect(array_map('strval', $order), self::ALL)));
        $hidden = array_values(array_unique(array_diff(
            array_intersect(array_map('strval', $hidden), self::ALL),
            self::LOCKED
        )));

        DB::update(
            'users',
            ['list_columns' => json_encode(['order' => $order, 'hidden' => $hidden])],
            'id = :id',
            ['id' => $userId]
        );
    }
}
