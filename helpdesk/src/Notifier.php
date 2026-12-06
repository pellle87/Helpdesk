<?php
/**
 * Mailnotiser. Bestämmer vem som ska få mail och bygger innehållet.
 */

class Notifier
{
    public const REPLY_MARKER = '##- Skriv ditt svar ovanför denna rad -##';

    /**
     * Nytt ärende: bekräftelse till beställaren och notis till operatörer.
     */
    public static function ticketCreated(int $ticketId, int $commentId): void
    {
        $ticket  = Tickets::find($ticketId);
        $comment = DB::one('SELECT * FROM comments WHERE id = ?', [$commentId]);

        if (!$ticket || !$comment) {
            return;
        }

        $isOrder = $ticket['ticket_type'] === 'order';

        if (config('notify.requester_on_new_ticket', true)) {
            $requester = Users::find((int) $ticket['requester_id']);

            if ($requester && $requester['notify_email'] && $requester['is_active']) {
                $intro = $isOrder
                    ? 'Tack! Vi har tagit emot din beställning och återkommer så snart vi kan.'
                    : 'Tack! Vi har tagit emot ditt ärende och återkommer så snart vi kan.';

                self::send($requester, $ticket, $intro, $comment['body']);
            }
        }

        if (config('notify.operators_on_new_ticket', true)) {
            foreach (Users::operators() as $operator) {
                if (!$operator['notify_email'] || (int) $operator['id'] === (int) $comment['user_id']) {
                    continue;
                }

                $intro = ($isOrder ? 'Ny beställning' : 'Nytt ärende') . ' från ' . $ticket['requester_name'] . '.';
                self::send($operator, $ticket, $intro, $comment['body']);
            }
        }
    }

    /**
     * Ny kommentar.
     *  - Publik: alla deltagare + handläggare, utom den som skrev.
     *  - Intern: bara handläggaren (om det inte var hen som skrev).
     */
    public static function commentAdded(int $ticketId, int $commentId): void
    {
        $ticket  = Tickets::find($ticketId);
        $comment = DB::one(
            'SELECT c.*, u.name AS author_name FROM comments c LEFT JOIN users u ON u.id = c.user_id WHERE c.id = ?',
            [$commentId]
        );

        if (!$ticket || !$comment) {
            return;
        }

        $authorId   = (int) $comment['user_id'];
        $authorName = $comment['author_name'] ?: 'Någon';
        $recipients = [];

        if (!$comment['is_internal']) {
            foreach (Tickets::participants($ticketId) as $participant) {
                $recipients[(int) $participant['id']] = true;
            }
        }

        if ($ticket['assigned_to']) {
            $recipients[(int) $ticket['assigned_to']] = true;
        }

        unset($recipients[$authorId]);

        $attachmentCount = (int) DB::value('SELECT COUNT(*) FROM attachments WHERE comment_id = ?', [$commentId]);

        $intro = $comment['is_internal']
            ? $authorName . ' skrev en intern anteckning.'
            : $authorName . ' har skrivit i ärendet.';

        if ($attachmentCount > 0) {
            $intro .= ' (' . $attachmentCount . ' bilaga' . ($attachmentCount > 1 ? 'or' : '') . ')';
        }

        foreach (array_keys($recipients) as $userId) {
            $user = Users::find($userId);

            if ($user && $user['notify_email'] && $user['is_active']) {
                self::send($user, $ticket, $intro, $comment['body']);
            }
        }
    }

    /**
     * Statusändring som berör beställaren (Löst / Stängd / Väntar på svar).
     */
    public static function statusChanged(int $ticketId, string $newStatus, ?int $changedBy): void
    {
        if (!in_array($newStatus, ['pending', 'resolved', 'closed'], true)) {
            return;
        }

        $ticket = Tickets::find($ticketId);

        if (!$ticket) {
            return;
        }

        $texts = [
            'pending'  => 'Ärendet väntar på svar från dig. Svara på detta mail eller logga in.',
            'resolved' => 'Ärendet har markerats som löst. Svara på detta mail om problemet kvarstår så öppnas ärendet igen.',
            'closed'   => 'Ärendet har stängts. Svar på detta mail skapar ett nytt ärende.',
        ];

        foreach (Tickets::participants($ticketId) as $participant) {
            if ((int) $participant['id'] === (int) $changedBy) {
                continue;
            }

            $user = Users::find((int) $participant['id']);

            if ($user && $user['notify_email'] && $user['is_active']) {
                self::send($user, $ticket, $texts[$newStatus], null);
            }
        }
    }

    /**
     * Ärendet markerades som löst eller stängdes. Ett mail med orsak och lösning
     * till alla deltagare och handläggaren, utom den som gjorde det.
     */
    public static function resolved(int $ticketId, ?int $changedBy): void
    {
        $ticket = Tickets::find($ticketId);

        if (!$ticket || !in_array($ticket['status'], ['resolved', 'closed'], true)) {
            return;
        }

        $reason = resolution_label($ticket['resolution_code']);

        $intro = $ticket['status'] === 'resolved'
            ? "Ärendet har markerats som löst ({$reason}). Svara på detta mail om problemet kvarstår så öppnas ärendet igen."
            : "Ärendet har stängts ({$reason}). Behöver du mer hjälp skapar ett svar på detta mail ett nytt ärende.";

        $recipients = [];

        foreach (Tickets::participants($ticketId) as $participant) {
            $recipients[(int) $participant['id']] = true;
        }

        if ($ticket['assigned_to']) {
            $recipients[(int) $ticket['assigned_to']] = true;
        }

        unset($recipients[(int) $changedBy]);

        foreach (array_keys($recipients) as $userId) {
            $user = Users::find($userId);

            if ($user && $user['notify_email'] && $user['is_active']) {
                self::send($user, $ticket, $intro, $ticket['resolution_text']);
            }
        }
    }

    /**
     * Ärendet tilldelades en operatör.
     */
    public static function assigned(int $ticketId, int $assigneeId, ?int $assignedBy): void
    {
        if ($assigneeId === (int) $assignedBy) {
            return;
        }

        $ticket = Tickets::find($ticketId);
        $user   = Users::find($assigneeId);

        if ($ticket && $user && $user['notify_email'] && $user['is_active']) {
            self::send($user, $ticket, 'Ärendet har tilldelats dig.', null);
        }
    }

    /**
     * Kort notis till handläggaren (om någon är tilldelad).
     */
    public static function notifyAssignee(int $ticketId, string $text, ?int $exceptUserId): void
    {
        $ticket = Tickets::find($ticketId);

        if (!$ticket || !$ticket['assigned_to'] || (int) $ticket['assigned_to'] === (int) $exceptUserId) {
            return;
        }

        $user = Users::find((int) $ticket['assigned_to']);

        if ($user && $user['notify_email'] && $user['is_active']) {
            self::send($user, $ticket, $text, null);
        }
    }

    /**
     * En användare lades till som deltagare.
     */
    public static function participantAdded(int $ticketId, int $userId, ?int $addedBy): void
    {
        $ticket = Tickets::find($ticketId);
        $user   = Users::find($userId);

        if (!$ticket || !$user || !$user['notify_email'] || !$user['is_active']) {
            return;
        }

        $by    = $addedBy ? (Users::find($addedBy)['name'] ?? 'En operatör') : 'En operatör';
        $first = DB::value('SELECT body FROM comments WHERE ticket_id = ? ORDER BY id LIMIT 1', [$ticketId]);

        self::send($user, $ticket, $by . ' har lagt till dig i ärendet.', $first);
    }

    // ---------------------------------------------------------
    // Mallar
    // ---------------------------------------------------------

    private static function send(array $user, array $ticket, string $intro, ?string $body): void
    {
        $subject = ticket_tag((int) $ticket['id']) . ' ' . $ticket['subject'];
        $html    = self::render($user, $ticket, $intro, $body);

        Mailer::queue($user['email'], $user['name'], $subject, $html);
    }

    private static function render(array $user, array $ticket, string $intro, ?string $body): string
    {
        $link    = url('ticket.php', ['id' => $ticket['id']]);
        $appName = h(config('app.name', 'Helpdesk'));

        $bodyHtml = '';

        if ($body !== null && trim($body) !== '') {
            $bodyHtml = '<div style="border-left:3px solid #2563eb;padding:8px 14px;margin:16px 0;background:#f8fafc;color:#1f2937;">'
                . format_body($body)
                . '</div>';
        }

        // Konton som skapats via mail har inget lösenord: tipsa om hur man loggar in
        $loginHint = '';

        if ($user['auth_source'] === 'email' && empty($user['password_hash']) && config('auth.password_reset_enabled', true)) {
            $loginHint = '<p style="font-size:12px;color:#64748b;">Vill du följa ärendet på webben? '
                . '<a href="' . h(url('forgot_password.php')) . '">Välj ett lösenord här</a>.</p>';
        }

        $marker   = h(self::REPLY_MARKER);
        $ticketId = (int) $ticket['id'];
        $subject  = h($ticket['subject']);
        $name     = h($user['name']);
        $intro    = h($intro);

        return <<<HTML
<!DOCTYPE html>
<html lang="sv">
<body style="margin:0;padding:0;background:#f1f5f9;font-family:Segoe UI,Arial,sans-serif;font-size:14px;color:#1f2937;">
    <div style="color:#94a3b8;font-size:12px;padding:8px 16px;">{$marker}</div>
    <div style="max-width:640px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;">
        <div style="font-size:12px;color:#64748b;margin-bottom:4px;">{$appName} &middot; Ärende #{$ticketId}</div>
        <h2 style="margin:0 0 12px 0;font-size:18px;">{$subject}</h2>
        <p>Hej {$name},</p>
        <p>{$intro}</p>
        {$bodyHtml}
        <p style="margin-top:24px;">
            <a href="{$link}" style="background:#2563eb;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;display:inline-block;">Visa ärendet</a>
        </p>
        <p style="font-size:12px;color:#64748b;margin-top:24px;">
            Du kan svara direkt på detta mail. Behåll ärendenumret i ämnesraden.
        </p>
        {$loginHint}
    </div>
</body>
</html>
HTML;
    }
}
