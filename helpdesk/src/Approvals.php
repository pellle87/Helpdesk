<?php
/**
 * Chefens godkännande av beställningar.
 *
 * Är beställaren medlem i en grupp där "Beställningar kräver chefens godkännande"
 * är påslaget, väntar beställningen på gruppens chef. Supporten ser den inte förrän
 * den är godkänd. Avslås den stängs ärendet och beställaren får chefens meddelande.
 */
class Approvals
{
    public const PENDING = 'pending';

    /**
     * Ska beställningen godkännas först? Skickar i så fall förfrågan till cheferna.
     */
    public static function requestIfNeeded(int $ticketId, array $requester): bool
    {
        $approvers = Groups::approversFor((int) $requester['id']);

        if (!$approvers) {
            return false;
        }

        DB::update('tickets', ['approval_status' => self::PENDING], 'id = :id', ['id' => $ticketId]);
        Tickets::logEvent($ticketId, (int) $requester['id'], 'approval_requested', null, null);

        foreach ($approvers as $approverId) {
            Notifier::approvalRequested($ticketId, $approverId, (int) $requester['id']);
        }

        return true;
    }

    public static function isPending(array $ticket): bool
    {
        return ($ticket['approval_status'] ?? null) === self::PENDING;
    }

    /**
     * Får användaren godkänna eller avslå beställningen?
     */
    public static function canDecide(array $ticket, array $user): bool
    {
        return self::isPending($ticket)
            && in_array((int) $user['id'], Groups::approversFor((int) $ticket['requester_id']), true);
    }

    /**
     * Godkänn: beställningen går vidare till supporten (via inkorgen om den används).
     */
    public static function approve(int $ticketId, array $manager): bool
    {
        $ticket = Tickets::find($ticketId);

        if (!$ticket || !self::canDecide($ticket, $manager)) {
            return false;
        }

        self::decide($ticketId, 'approved', (int) $manager['id']);
        Tickets::logEvent($ticketId, (int) $manager['id'], 'approved', null, null);

        $description = Tickets::description($ticketId);
        $requester   = Users::find((int) $ticket['requester_id']);

        if ($description) {
            Inbox::afterCreate($ticketId, (int) $description['id'], $requester);
        }

        Notifications::add((int) $ticket['requester_id'], 'approved', $ticketId, null, (int) $manager['id']);

        return true;
    }

    /**
     * Avslå: ärendet stängs och beställaren får meddelandet på mail.
     */
    public static function reject(int $ticketId, array $manager, string $message): bool
    {
        $ticket = Tickets::find($ticketId);

        if (!$ticket || !self::canDecide($ticket, $manager)) {
            return false;
        }

        if (trim($message) === '') {
            throw new InvalidArgumentException(t('Skriv varför beställningen inte godkänns.'));
        }

        Tickets::resolve($ticketId, 'closed', 'not_approved', $message, (int) $manager['id']);
        self::decide($ticketId, 'rejected', (int) $manager['id']);
        Tickets::logEvent($ticketId, (int) $manager['id'], 'not_approved', null, null);
        Notifier::resolved($ticketId, (int) $manager['id']);

        return true;
    }

    /**
     * Spara beslutet. Övriga chefers förfrågningar är inte längre aktuella.
     */
    private static function decide(int $ticketId, string $status, int $managerId): void
    {
        DB::update('tickets', [
            'approval_status' => $status,
            'approval_by'     => $managerId,
            'approval_at'     => date('Y-m-d H:i:s'),
        ], 'id = :id', ['id' => $ticketId]);

        DB::query(
            "UPDATE notifications SET read_at = ? WHERE ticket_id = ? AND type = 'approval' AND read_at IS NULL",
            [date('Y-m-d H:i:s'), $ticketId]
        );
    }

    /**
     * Beställningar som väntar på användarens godkännande.
     */
    public static function pendingFor(array $user): array
    {
        $employees = Groups::employeesOf((int) $user['id'], 'order_approval');

        if (!$employees) {
            return [];
        }

        return DB::all(
            "SELECT t.*, u.name AS requester_name
             FROM tickets t
             JOIN users u ON u.id = t.requester_id
             WHERE t.approval_status = 'pending'
               AND t.requester_id IN (" . implode(',', array_fill(0, count($employees), '?')) . ')
             ORDER BY t.created_at',
            $employees
        );
    }
}
