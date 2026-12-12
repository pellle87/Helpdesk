<?php
/**
 * Inkorg för nya ärenden från användare.
 *
 * Ett ärende som en vanlig användare skapar (webb, beställning eller mail)
 * hamnar i inkorgen. Alla operatörer får en notis. Först när en operatör
 * tar emot det blir det ett riktigt ärende och användaren får sitt
 * bekräftelsemail och en notis i webben.
 */
class Inbox
{
    /**
     * Inkorgen kan stängas av under Administration > Ärenden.
     */
    public static function enabled(): bool
    {
        return DB::getSetting('tickets_inbox') !== '0';
    }

    /**
     * Ska ett ärende som den här personen skapar gå via inkorgen?
     */
    public static function appliesTo(?array $creator): bool
    {
        if (!self::enabled() || !$creator) {
            return false;
        }

        return !in_array($creator['role'] ?? 'user', ['operator', 'admin'], true);
    }

    /**
     * Efter att ett ärende har skapats: lägg det i inkorgen och meddela
     * operatörerna, eller skicka bekräftelsen direkt om inkorgen inte gäller.
     *
     * @param int[] $skipUserIds Taggade personer som får ett eget mail
     */
    public static function afterCreate(int $ticketId, int $commentId, ?array $creator, array $skipUserIds = []): void
    {
        if (!self::appliesTo($creator)) {
            Notifier::ticketCreated($ticketId, $commentId, $skipUserIds);
            return;
        }

        DB::update('tickets', ['inbox_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $ticketId]);

        foreach (Users::operators() as $operator) {
            Notifications::add((int) $operator['id'], 'inbox', $ticketId, null, (int) $creator['id']);
        }
    }

    public static function isInInbox(array $ticket): bool
    {
        return !empty($ticket['inbox_at']);
    }

    public static function count(): int
    {
        return (int) DB::value('SELECT COUNT(*) FROM tickets WHERE inbox_at IS NOT NULL');
    }

    /**
     * Ärendena i inkorgen, äldst först.
     */
    public static function items(): array
    {
        return DB::all(
            'SELECT t.*,
                    r.name  AS requester_name,
                    r.email AS requester_email,
                    ' . Tickets::CATEGORY_NAMES_SQL . ' AS category_names,
                    (SELECT c.body FROM comments c WHERE c.ticket_id = t.id ORDER BY c.id LIMIT 1) AS description
             FROM tickets t
             JOIN users r ON r.id = t.requester_id
             WHERE t.inbox_at IS NOT NULL
             ORDER BY t.inbox_at, t.id'
        );
    }

    /**
     * Ta emot ärendet: det blir ett vanligt ärende och användaren får
     * bekräftelse på mail och i webben.
     *
     * @param int[]|null  $categoryIds Kategorier att sätta, null = lämna som de är
     * @param string|null $priority    Prioritet att sätta, null = lämna som den är
     * @param int|null    $assigneeId  Handläggare (operatör), null = ingen
     */
    public static function accept(
        int $ticketId,
        int $operatorId,
        bool $assignToSelf = false,
        ?array $categoryIds = null,
        ?string $priority = null,
        ?int $assigneeId = null
    ): bool {
        $ticket = Tickets::find($ticketId);

        if (!$ticket || !self::isInInbox($ticket)) {
            return false;
        }

        self::leave($ticketId, $operatorId);
        Tickets::logEvent($ticketId, $operatorId, 'accepted', null, null);

        if ($categoryIds !== null) {
            Tickets::setCategories($ticketId, $categoryIds, $operatorId);
        }

        if ($priority !== null && array_key_exists($priority, priority_labels())) {
            Tickets::setField($ticketId, 'priority', $priority, $operatorId);
        }

        if ($assignToSelf) {
            $assigneeId = $operatorId;
        }

        if ($assigneeId !== null && $assigneeId > 0) {
            $assignee = Users::find($assigneeId);

            // Bara aktiva operatörer och administratörer kan bli handläggare
            if ($assignee && (int) $assignee['is_active'] === 1 && Auth::isOperator($assignee)) {
                Tickets::setField($ticketId, 'assigned_to', $assigneeId, $operatorId);
            }
        }

        $description = Tickets::description($ticketId);

        if ($description) {
            Notifier::ticketCreated($ticketId, (int) $description['id']);
        }

        Notifications::add((int) $ticket['requester_id'], 'accepted', $ticketId, null, $operatorId);

        return true;
    }

    /**
     * Avvisa ärendet: det stängs med orsak och lösningstext, som mailas till användaren.
     */
    public static function reject(int $ticketId, int $operatorId, string $code, string $text): bool
    {
        $ticket = Tickets::find($ticketId);

        if (!$ticket || !self::isInInbox($ticket)) {
            return false;
        }

        if (!array_key_exists($code, self::rejectReasons())) {
            throw new InvalidArgumentException(t('Välj en orsak.'));
        }

        if (trim($text) === '') {
            throw new InvalidArgumentException(t('Skriv ett meddelande till användaren.'));
        }

        Tickets::resolve($ticketId, 'closed', $code, $text, $operatorId);
        self::leave($ticketId, $operatorId);
        Tickets::logEvent($ticketId, $operatorId, 'rejected', null, null);
        Notifier::resolved($ticketId, $operatorId);

        return true;
    }

    /**
     * Orsaker som passar när ett ärende avvisas.
     */
    public static function rejectReasons(): array
    {
        $labels  = resolution_labels();
        $reasons = [];

        foreach (['duplicate', 'not_it', 'wont_fix', 'user_solved'] as $code) {
            if (isset($labels[$code])) {
                $reasons[$code] = $labels[$code];
            }
        }

        return $reasons;
    }

    /**
     * Ärendet lämnar inkorgen. Övriga operatörers inkorgsnotiser om det är inte längre aktuella.
     */
    private static function leave(int $ticketId, int $operatorId): void
    {
        DB::update('tickets', [
            'inbox_at'    => null,
            'accepted_at' => date('Y-m-d H:i:s'),
            'accepted_by' => $operatorId,
        ], 'id = :id', ['id' => $ticketId]);

        DB::query(
            "UPDATE notifications SET read_at = ? WHERE ticket_id = ? AND type = 'inbox' AND read_at IS NULL",
            [date('Y-m-d H:i:s'), $ticketId]
        );
    }
}
