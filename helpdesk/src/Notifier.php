<?php
/**
 * Mailnotiser. Bestämmer vem som ska få mail och bygger innehållet.
 *
 * Texterna skrivs som funktioner (fn () => t(...)) så att de översätts
 * först när mailet byggs, på mottagarens språk.
 */

class Notifier
{
    // Markeringen är densamma på alla språk så att svar alltid känns igen
    // Markeringen är densamma på alla språk så att svar alltid känns igen.
    // MailFetcher letar efter början, så även den äldre svenska varianten fungerar.
    public const REPLY_MARKER = '##- Skriv ditt svar ovanför denna rad / Reply above this line -##';

    /**
     * Nytt ärende: bara rapportören får ett bekräftelsemail.
     * Operatörer får inget mail om nya ärenden, bara när de tilldelas eller taggas.
     */
    public static function ticketCreated(int $ticketId, int $commentId, array $skipUserIds = []): void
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
                    ? fn () => t('Tack! Vi har tagit emot din beställning och återkommer så snart vi kan.')
                    : fn () => t('Tack! Vi har tagit emot ditt ärende och återkommer så snart vi kan.');

                self::send($requester, $ticket, $intro, $comment);
            }
        }
    }

    /**
     * Ny kommentar.
     *  - Publik: alla deltagare + handläggare, utom den som skrev.
     *  - Intern: bara handläggaren (om det inte var hen som skrev).
     */
    public static function commentAdded(int $ticketId, int $commentId, array $skipUserIds = []): void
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
        $authorName = $comment['author_name'];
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

        // Taggade personer får ett eget mail (mentioned) i stället
        foreach ($skipUserIds as $skipId) {
            unset($recipients[(int) $skipId]);
        }

        $attachmentCount = (int) DB::value('SELECT COUNT(*) FROM attachments WHERE comment_id = ?', [$commentId]);

        $intro = function () use ($comment, $authorName, $attachmentCount) {
            $vars = ['name' => $authorName ?: t('Någon')];
            $text = $comment['is_internal']
                ? t('{name} skrev en intern anteckning.', $vars)
                : t('{name} har skrivit i ärendet.', $vars);

            if ($attachmentCount === 1) {
                $text .= ' ' . t('(1 bilaga)');
            } elseif ($attachmentCount > 1) {
                $text .= ' ' . t('({count} bilagor)', ['count' => $attachmentCount]);
            }

            return $text;
        };

        foreach (array_keys($recipients) as $userId) {
            $user = Users::find($userId);

            if ($user && $user['notify_email'] && $user['is_active']) {
                self::send($user, $ticket, $intro, $comment);
            }
        }
    }

    /**
     * Någon har planerats in på ett ärende: notis i webben och mail.
     *
     * @param int[] $userIds
     */
    public static function scheduled(int $scheduleId, array $userIds, int $byUserId): void
    {
        $schedule = Schedules::find($scheduleId);
        $ticket   = $schedule ? Tickets::find((int) $schedule['ticket_id']) : null;
        $by       = Users::find($byUserId);

        if (!$schedule || !$ticket) {
            return;
        }

        foreach ($userIds as $userId) {
            $user = Users::find((int) $userId);

            if (!$user || !$user['is_active']) {
                continue;
            }

            Notifications::add((int) $userId, 'scheduled', (int) $ticket['id'], null, $byUserId, $scheduleId);

            if ($user['notify_email']) {
                self::send(
                    $user,
                    $ticket,
                    fn () => t('{name} har planerat in dig: {title}, {when}.', [
                        'name'  => $by['name'] ?? t('Någon'),
                        'title' => Schedules::title($schedule),
                        'when'  => Schedules::formatRange($schedule['starts_at'], $schedule['ends_at']),
                    ]),
                    $schedule['note']
                );
            }
        }
    }

    /**
     * Påminnelse om en planerad tid till alla deltagare: notis och mail.
     */
    public static function reminder(int $scheduleId, int $minutesBefore): void
    {
        $schedule = Schedules::find($scheduleId);
        $ticket   = $schedule ? Tickets::find((int) $schedule['ticket_id']) : null;

        if (!$schedule || !$ticket) {
            return;
        }

        foreach (Schedules::users($scheduleId) as $participant) {
            $user = Users::find((int) $participant['id']);

            if (!$user || !$user['is_active']) {
                continue;
            }

            Notifications::add((int) $user['id'], 'reminder', (int) $ticket['id'], null, null, $scheduleId);

            if ($user['notify_email']) {
                self::send(
                    $user,
                    $ticket,
                    fn () => t('Påminnelse: {title} börjar {when}.', [
                        'title' => Schedules::title($schedule),
                        'when'  => Schedules::formatRange($schedule['starts_at'], $schedule['ends_at']),
                    ]),
                    $schedule['note']
                );
            }
        }
    }

    /**
     * Någon @-taggades i en kommentar eller ett nytt ärende.
     *
     * @param int[] $userIds
     */
    public static function mentioned(int $ticketId, int $commentId, array $userIds, int $byUserId): void
    {
        $ticket  = Tickets::find($ticketId);
        $comment = DB::one('SELECT * FROM comments WHERE id = ?', [$commentId]);
        $by      = Users::find($byUserId);

        if (!$ticket || !$comment) {
            return;
        }

        foreach ($userIds as $userId) {
            $user = Users::find((int) $userId);

            if (!$user || !$user['is_active']) {
                continue;
            }

            // Notis i webben oavsett mailinställning
            Notifications::add((int) $userId, 'mentioned', $ticketId, $commentId, $byUserId);

            if ($user['notify_email']) {
                // Kommentaren där personen taggades följer med i mailet
                self::send(
                    $user,
                    $ticket,
                    fn () => t('{name} nämnde dig i ärendet och skrev:', ['name' => $by['name'] ?? t('Någon')]),
                    $comment
                );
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
            'pending'  => fn () => t('Ärendet väntar på svar från dig. Svara på detta mail eller logga in.'),
            'resolved' => fn () => t('Ärendet har markerats som löst. Svara på detta mail om problemet kvarstår så öppnas ärendet igen.'),
            'closed'   => fn () => t('Ärendet har stängts. Svar på detta mail skapar ett nytt ärende.'),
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

        $intro = function () use ($ticket) {
            $vars = ['reason' => resolution_label($ticket['resolution_code'])];

            return $ticket['status'] === 'resolved'
                ? t('Ärendet har markerats som löst ({reason}). Svara på detta mail om problemet kvarstår så öppnas ärendet igen.', $vars)
                : t('Ärendet har stängts ({reason}). Behöver du mer hjälp skapar ett svar på detta mail ett nytt ärende.', $vars);
        };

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
     * Daglig påminnelse om att ärendet väntar på svar. Supportens senaste svar följer med.
     * Den sista påminnelsen säger att ärendet stängs nästa dag.
     */
    public static function pendingReminder(int $ticketId, bool $last): void
    {
        $ticket = Tickets::find($ticketId);

        if (!$ticket) {
            return;
        }

        $latest = DB::one(
            "SELECT c.body FROM comments c
             JOIN users u ON u.id = c.user_id
             WHERE c.ticket_id = ? AND c.is_internal = 0 AND u.role IN ('operator', 'admin')
             ORDER BY c.created_at DESC, c.id DESC LIMIT 1",
            [$ticketId]
        );

        $intro = $last
            ? fn () => t('Vi väntar fortfarande på svar från dig. Hör vi inget stängs ärendet i morgon. Svara på detta mail eller logga in och svara i ärendet.')
            : fn () => t('Påminnelse: vi väntar på svar från dig för att kunna gå vidare. Svara på detta mail eller logga in och svara i ärendet.');

        $recipients = [(int) $ticket['requester_id'] => true];

        foreach (Tickets::participants($ticketId) as $participant) {
            $recipients[(int) $participant['id']] = true;
        }

        foreach (array_keys($recipients) as $userId) {
            $user = Users::find($userId);

            if (!$user || !$user['is_active'] || Auth::isOperator($user)) {
                continue;
            }

            Notifications::add($userId, 'waiting', $ticketId, null, null);

            if ($user['notify_email']) {
                self::send($user, $ticket, $intro, $latest['body'] ?? null);
            }
        }
    }

    /**
     * Ärendet slogs ihop med ett annat. Deltagarna i det gamla ärendet får ett mail
     * om det nya ärendet, som de nu är med i.
     */
    public static function merged(int $sourceId, int $targetId, ?int $mergedBy): void
    {
        $target = Tickets::find($targetId);

        if (!$target) {
            return;
        }

        $intro = fn () => t('Ditt ärende #{old} har slagits ihop med det här ärendet, som handlar om samma sak. Följ ärendet och svara här i fortsättningen.', ['old' => $sourceId]);

        $recipients = [];

        foreach (DB::all('SELECT user_id FROM ticket_users WHERE ticket_id = ?', [$sourceId]) as $row) {
            $recipients[(int) $row['user_id']] = true;
        }

        $requesterId = DB::value('SELECT requester_id FROM tickets WHERE id = ?', [$sourceId]);

        if ($requesterId) {
            $recipients[(int) $requesterId] = true;
        }

        unset($recipients[(int) $mergedBy]);

        foreach (array_keys($recipients) as $userId) {
            $user = Users::find($userId);

            if ($user && $user['notify_email'] && $user['is_active'] && !Auth::isOperator($user)) {
                self::send($user, $target, $intro, null);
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

        if (!$ticket || !$user || !$user['is_active']) {
            return;
        }

        // Notis i webben oavsett mailinställning
        Notifications::add($assigneeId, 'assigned', $ticketId, null, $assignedBy);

        if ($user['notify_email']) {
            // Ärendets beskrivning (första inlägget) följer med i mailet
            $description = DB::one('SELECT body, body_html FROM comments WHERE ticket_id = ? ORDER BY id LIMIT 1', [$ticketId]);
            $by          = $assignedBy ? (Users::find($assignedBy)['name'] ?? null) : null;

            self::send(
                $user,
                $ticket,
                fn () => $by !== null
                    ? t('{name} har tilldelat dig ärendet. Beskrivning:', ['name' => $by])
                    : t('Ärendet har tilldelats dig. Beskrivning:'),
                $description
            );
        }
    }

    /**
     * En chef ska godkänna en beställning: notis i webben och mail med beställningen.
     */
    public static function approvalRequested(int $ticketId, int $managerId, int $requesterId): void
    {
        $ticket  = Tickets::find($ticketId);
        $manager = Users::find($managerId);

        if (!$ticket || !$manager || !$manager['is_active']) {
            return;
        }

        Notifications::add($managerId, 'approval', $ticketId, null, $requesterId);

        if ($manager['notify_email']) {
            $description = DB::one('SELECT body, body_html FROM comments WHERE ticket_id = ? ORDER BY id LIMIT 1', [$ticketId]);
            $requester   = Users::find($requesterId);

            self::send(
                $manager,
                $ticket,
                fn () => t('{name} har gjort en beställning som behöver ditt godkännande. Öppna ärendet för att godkänna eller avslå.', ['name' => $requester['name'] ?? '-']),
                $description
            );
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

        $by    = $addedBy ? (Users::find($addedBy)['name'] ?? null) : null;
        $first = DB::one('SELECT body, body_html FROM comments WHERE ticket_id = ? ORDER BY id LIMIT 1', [$ticketId]);

        self::send(
            $user,
            $ticket,
            fn () => t('{name} har lagt till dig i ärendet.', ['name' => $by ?? t('En operatör')]),
            $first
        );
    }

    // ---------------------------------------------------------
    // Mallar
    // ---------------------------------------------------------

    /**
     * Bygg och köa ett mail på mottagarens språk.
     * $intro är en text (svensk nyckel) eller en funktion som returnerar översatt text.
     */
    private static function send(array $user, array $ticket, string|Closure $intro, string|array|null $body): void
    {
        $subject = ticket_tag((int) $ticket['id']) . ' ' . $ticket['subject'];

        $html = I18n::with(I18n::forUser($user), function () use ($user, $ticket, $intro, $body) {
            $text = $intro instanceof Closure ? $intro() : t($intro);

            return self::render($user, $ticket, $text, $body);
        });

        Mailer::queue($user['email'], $user['name'], $subject, $html);
    }

    private static function render(array $user, array $ticket, string $intro, string|array|null $body): string
    {
        $link    = url('ticket.php', ['id' => $ticket['id']]);
        $appName = h(config('app.name', 'Helpdesk'));

        $bodyHtml = '';

        // $body är en text eller en kommentar (med formaterad text i body_html)
        $text    = is_array($body) ? (string) ($body['body'] ?? '') : (string) $body;
        $rich    = is_array($body) ? ($body['body_html'] ?? null) : null;
        $content = $rich ? RichText::forMail($rich) : ($text !== '' ? format_body($text) : '');

        if (trim($content) !== '') {
            $bodyHtml = '<div style="border-left:3px solid #2563eb;padding:8px 14px;margin:16px 0;background:#f8fafc;color:#1f2937;">'
                . $content
                . '</div>';
        }

        // Konton som skapats via mail har inget lösenord: tipsa om hur man loggar in
        $loginHint = '';

        if ($user['auth_source'] === 'email' && empty($user['password_hash']) && config('auth.password_reset_enabled', true)) {
            $loginHint = '<p style="font-size:12px;color:#64748b;">' . h(t('Vill du följa ärendet på webben?')) . ' '
                . '<a href="' . h(url('forgot_password.php')) . '">' . h(t('Välj ett lösenord här')) . '</a>.</p>';
        }

        $marker   = h(self::REPLY_MARKER);
        $ticketId = (int) $ticket['id'];
        $subject  = h($ticket['subject']);
        $name     = h($user['name']);
        $intro    = h($intro);
        $lang     = h(I18n::locale());
        $tTicket  = h(t('Ärende #{id}', ['id' => $ticketId]));
        $tHello   = h(t('Hej {name},', ['name' => $user['name']]));
        $tView    = h(t('Visa ärendet'));
        $tReply   = h(t('Du kan svara direkt på detta mail. Behåll ärendenumret i ämnesraden.'));

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<body style="margin:0;padding:0;background:#f1f5f9;font-family:Segoe UI,Arial,sans-serif;font-size:14px;color:#1f2937;">
    <div style="color:#94a3b8;font-size:12px;padding:8px 16px;">{$marker}</div>
    <div style="max-width:640px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;">
        <div style="font-size:12px;color:#64748b;margin-bottom:4px;">{$appName} &middot; {$tTicket}</div>
        <h2 style="margin:0 0 12px 0;font-size:18px;">{$subject}</h2>
        <p>{$tHello}</p>
        <p>{$intro}</p>
        {$bodyHtml}
        <p style="margin-top:24px;">
            <a href="{$link}" style="background:#2563eb;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;display:inline-block;">{$tView}</a>
        </p>
        <p style="font-size:12px;color:#64748b;margin-top:24px;">
            {$tReply}
        </p>
        {$loginHint}
    </div>
</body>
</html>
HTML;
    }
}
