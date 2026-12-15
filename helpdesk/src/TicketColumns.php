<?php
/**
 * Kolumnerna i ärendelistan: ordning och vilka som visas, sparat per användare.
 */

class TicketColumns
{
    /** Alla kolumner i standardordning */
    public const ALL = ['id', 'subject', 'status', 'priority', 'sla', 'category', 'requester', 'assignee', 'created', 'updated'];

    /** Dolda tills man slår på dem */
    public const DEFAULT_HIDDEN = ['category'];

    /** Kan flyttas men inte döljas */
    public const LOCKED = ['subject'];

    /** Bara för operatörer (användare ser bara sina egna ärenden) */
    public const OPERATOR_ONLY = ['requester', 'assignee', 'sla'];

    /** Antal ärenden per sida som går att välja, och standard */
    public const PER_PAGE_OPTIONS = [20, 50, 100, 150, 200];
    public const PER_PAGE_DEFAULT = 20;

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
            fn ($key) => ($isOperator || !in_array($key, self::OPERATOR_ONLY, true))
                && ($key !== 'sla' || Sla::enabled())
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

        self::store($userId, ['order' => $order, 'hidden' => $hidden]);
    }

    /**
     * Antal ärenden per sida för användaren.
     */
    public static function perPage(array $user): int
    {
        $saved   = json_decode((string) ($user['list_columns'] ?? ''), true);
        $perPage = (int) ($saved['per_page'] ?? 0);

        return in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::PER_PAGE_DEFAULT;
    }

    public static function savePerPage(int $userId, int $perPage): void
    {
        if (in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            self::store($userId, ['per_page' => $perPage]);
        }
    }

    /** Filter och sortering i ärendelistan som sparas på kontot (inte sidnummer) */
    public const LIST_FILTER_KEYS = ['status', 'view', 'type', 'q', 'resolution', 'sort', 'dir'];

    /**
     * Senast använda filter och sortering i ärendelistan, eller [] om inget sparats.
     */
    public static function savedFilters(array $user): array
    {
        $saved   = json_decode((string) ($user['list_columns'] ?? ''), true);
        $filters = is_array($saved['filters'] ?? null) ? $saved['filters'] : [];
        $clean   = [];

        foreach (self::LIST_FILTER_KEYS as $key) {
            if (isset($filters[$key]) && is_string($filters[$key]) && $filters[$key] !== '') {
                $clean[$key] = mb_substr($filters[$key], 0, 200);
            }
        }

        return $clean;
    }

    /**
     * Spara filter och sortering (bara om de ändrats, så att listan inte skriver i onödan).
     */
    public static function saveFilters(array $user, array $filters): void
    {
        $clean = [];

        foreach (self::LIST_FILTER_KEYS as $key) {
            $value = (string) ($filters[$key] ?? '');

            if ($value !== '') {
                $clean[$key] = mb_substr($value, 0, 200);
            }
        }

        if ($clean !== self::savedFilters($user)) {
            self::store((int) $user['id'], ['filters' => $clean ?: null]);
        }
    }

    /**
     * Slå ihop med det som redan är sparat, så att kolumner och antal per sida
     * inte skriver över varandra.
     */
    private static function store(int $userId, array $values): void
    {
        $current = json_decode((string) DB::value('SELECT list_columns FROM users WHERE id = ?', [$userId]), true);
        $current = is_array($current) ? $current : [];

        DB::update(
            'users',
            ['list_columns' => json_encode(array_merge($current, $values))],
            'id = :id',
            ['id' => $userId]
        );
    }
}
