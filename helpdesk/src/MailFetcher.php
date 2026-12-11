<?php
/**
 * Hämtar olästa mail från en M365-brevlåda via Microsoft Graph och
 * skapar ärenden eller lägger till kommentarer i befintliga ärenden.
 */

class MailFetcher
{
    private string $mailbox;
    private array $log = [];

    public function __construct()
    {
        $this->mailbox = (string) config('mail_fetch.mailbox');
    }

    /**
     * Kör en hämtning. Returnerar en logg med vad som hände.
     */
    public function run(): array
    {
        if (!config('mail_fetch.enabled', false)) {
            return ['Mailhämtning är avstängd i config.php'];
        }

        $top = (int) config('mail_fetch.batch_size', 25);

        // Graph kräver att fältet i $orderby också finns först i $filter
        $query = http_build_query([
            '$filter'  => 'receivedDateTime ge 1900-01-01T00:00:00Z and isRead eq false',
            '$orderby' => 'receivedDateTime asc',
            '$top'     => $top,
            '$select'  => 'id,subject,from,body,uniqueBody,internetMessageId,hasAttachments,ccRecipients,toRecipients',
        ]);

        $result = Graph::call(
            'GET',
            $this->mailboxPath('/mailFolders/inbox/messages?' . $query),
            null,
            ['Prefer' => 'outlook.body-content-type="text"']
        );

        foreach ($result['value'] ?? [] as $message) {
            try {
                $this->processMessage($message);
            } catch (Throwable $e) {
                $this->log[] = t('FEL för "') . ($message['subject'] ?? '') . '": ' . $e->getMessage();
            }
        }

        if (!$this->log) {
            $this->log[] = t('Inga nya mail.');
        }

        return $this->log;
    }

    private function processMessage(array $message): void
    {
        $messageId = $message['internetMessageId'] ?? $message['id'];
        $subject   = trim((string) ($message['subject'] ?? '')) ?: t('(inget ämne)');
        $fromEmail = mb_strtolower($message['from']['emailAddress']['address'] ?? '');
        $fromName  = $message['from']['emailAddress']['name'] ?? '';

        // Redan hanterat?
        if (DB::value('SELECT 1 FROM processed_mail WHERE internet_message_id = ?', [$messageId])) {
            $this->finish($message, null, 'duplicate');
            return;
        }

        // Undvik mailloopar och autosvar
        if ($fromEmail === '' || $this->isOwnAddress($fromEmail) || $this->isAutoReply($subject)) {
            $this->finish($message, null, 'ignored');
            $this->log[] = "Ignorerade: {$subject} ({$fromEmail})";
            return;
        }

        $sender = Users::findByEmail($fromEmail);

        if (!$sender) {
            if (!config('mail_fetch.create_unknown_users', true)) {
                $this->finish($message, null, 'unknown_sender');
                $this->log[] = "Okänd avsändare, ignorerad: {$fromEmail}";
                return;
            }

            $sender = Users::findOrCreate($fromEmail, $fromName, 'email');
        }

        if (!$sender['is_active']) {
            $this->finish($message, null, 'inactive_sender');
            return;
        }

        // Svar på befintligt ärende?
        $ticketId = $this->findTicketId($subject);
        $ticket   = $ticketId ? Tickets::find($ticketId) : null;

        if ($ticket && $ticket['status'] === 'closed') {
            // Stängda ärenden öppnas inte igen: svaret blir ett nytt ärende med hänvisning
            $cleanSubject = trim(preg_replace('/\[(?:Ärende|Arende|Ticket)\s*#\d+\]/iu', '', $subject));
            $cleanSubject = preg_replace('/^((sv|re|vb|fw|fwd)\s*:\s*)+/iu', '', $cleanSubject);

            $message['body']['content'] = t('Uppföljning av stängt ärende #') . $ticket['id'] . "\n\n"
                . self::stripReply((string) ($message['uniqueBody']['content'] ?? $message['body']['content'] ?? ''));

            $this->createTicket($sender, t('Uppföljning: ') . ($cleanSubject !== '' ? $cleanSubject : $ticket['subject']), $message);
        } elseif ($ticket && Tickets::canView($ticket, $sender)) {
            $this->addReply($ticket, $sender, $message);
        } else {
            $this->createTicket($sender, $subject, $message);
        }
    }

    /**
     * Lägg till mailet som kommentar i ett befintligt ärende.
     */
    private function addReply(array $ticket, array $sender, array $message): void
    {
        $ticketId = (int) $ticket['id'];

        // uniqueBody innehåller bara den nya delen av ett svar
        $body = $message['uniqueBody']['content'] ?? ($message['body']['content'] ?? '');
        $body = self::stripReply($body);

        if ($body === '') {
            $body = t('(tomt svar via mail)');
        }

        $commentId = Tickets::addComment($ticketId, (int) $sender['id'], $body, false, 'email');

        $this->saveAttachments($message, $ticketId, $commentId, (int) $sender['id']);

        Notifier::commentAdded($ticketId, $commentId);

        $this->finish($message, $ticketId, 'comment');
        $this->log[] = "Kommentar i ärende #{$ticketId} från {$sender['email']}";
    }

    /**
     * Skapa ett nytt ärende av mailet. Kopierade mottagare (CC) blir deltagare.
     */
    private function createTicket(array $sender, string $subject, array $message): void
    {
        $body = trim(self::normalizeText($message['body']['content'] ?? ''));

        if ($body === '') {
            $body = t('(inget innehåll)');
        }

        $result = Tickets::create([
            'subject'      => $subject,
            'body'         => $body,
            'requester_id' => (int) $sender['id'],
            'created_by'   => (int) $sender['id'],
            'category_id'  => null,
            'priority'     => 'normal',
            'source'       => 'email',
            'ticket_type'  => 'incident',
        ]);

        $ticketId = $result['ticket_id'];

        foreach ($message['ccRecipients'] ?? [] as $cc) {
            $email = mb_strtolower($cc['emailAddress']['address'] ?? '');

            if ($email === '' || $this->isOwnAddress($email)) {
                continue;
            }

            $ccUser = Users::findByEmail($email);

            if (!$ccUser && config('mail_fetch.create_unknown_users', true)) {
                $ccUser = Users::findOrCreate($email, $cc['emailAddress']['name'] ?? '', 'email');
            }

            if ($ccUser) {
                Tickets::addParticipant($ticketId, (int) $ccUser['id'], null);
            }
        }

        $this->saveAttachments($message, $ticketId, $result['comment_id'], (int) $sender['id']);

        Inbox::afterCreate((int) $ticketId, (int) $result['comment_id'], $sender);

        $this->finish($message, $ticketId, 'ticket');
        $this->log[] = "Nytt ärende #{$ticketId}: {$subject} ({$sender['email']})";
    }

    /**
     * Spara bilagor. Små inbäddade bilder (t.ex. logotyper i signaturer) hoppas över.
     */
    private function saveAttachments(array $message, int $ticketId, int $commentId, int $userId): void
    {
        $result = Graph::call('GET', $this->mailboxPath('/messages/' . rawurlencode($message['id']) . '/attachments'));

        foreach ($result['value'] ?? [] as $att) {
            if (($att['@odata.type'] ?? '') !== '#microsoft.graph.fileAttachment') {
                continue;
            }

            if (!empty($att['isInline']) && (int) ($att['size'] ?? 0) < 15000) {
                continue;
            }

            $content = base64_decode($att['contentBytes'] ?? '', true);

            if ($content === false || $content === '') {
                continue;
            }

            if (strlen($content) > (int) config('uploads.max_size_mb', 15) * 1024 * 1024) {
                continue;
            }

            Attachments::store($att['name'] ?? 'bilaga', $content, $ticketId, $commentId, $userId);
        }
    }

    /**
     * Markera som läst, flytta till mapp och spara att mailet är hanterat.
     */
    private function finish(array $message, ?int $ticketId, string $result): void
    {
        $messageId = $message['internetMessageId'] ?? $message['id'];

        DB::query(
            'INSERT IGNORE INTO processed_mail (internet_message_id, ticket_id, result) VALUES (?, ?, ?)',
            [mb_substr($messageId, 0, 255), $ticketId, $result]
        );

        $path = $this->mailboxPath('/messages/' . rawurlencode($message['id']));

        Graph::call('PATCH', $path, ['isRead' => true]);

        $folderId = $this->processedFolderId();

        if ($folderId) {
            Graph::call('POST', $path . '/move', ['destinationId' => $folderId]);
        }
    }

    /**
     * Id för mappen dit hanterade mail flyttas. Skapas om den saknas.
     */
    private function processedFolderId(): ?string
    {
        $name = trim((string) config('mail_fetch.processed_folder', ''));

        if ($name === '') {
            return null;
        }

        $cacheKey = 'mail_folder_' . md5($this->mailbox . '|' . $name);
        $cached   = DB::getSetting($cacheKey);

        if ($cached) {
            return $cached;
        }

        $filter = http_build_query(['$filter' => "displayName eq '" . str_replace("'", "''", $name) . "'"]);
        $result = Graph::call('GET', $this->mailboxPath('/mailFolders?' . $filter));

        $folderId = $result['value'][0]['id'] ?? null;

        if (!$folderId) {
            $created  = Graph::call('POST', $this->mailboxPath('/mailFolders'), ['displayName' => $name]);
            $folderId = $created['id'] ?? null;
        }

        if ($folderId) {
            DB::setSetting($cacheKey, $folderId);
        }

        return $folderId;
    }

    private function mailboxPath(string $suffix): string
    {
        return '/users/' . rawurlencode($this->mailbox) . $suffix;
    }

    private function isOwnAddress(string $email): bool
    {
        $own = [
            mb_strtolower($this->mailbox),
            mb_strtolower((string) config('mail.from_email')),
        ];

        return in_array($email, $own, true);
    }

    private function isAutoReply(string $subject): bool
    {
        return (bool) preg_match(
            '/^(automatiskt svar|autosvar|automatic reply|auto(matic)?[- ]?reply|out of office|frånvaro|undeliverable|olevererbart|delivery status notification)/i',
            $subject
        );
    }

    private function findTicketId(string $subject): ?int
    {
        if (preg_match('/\[(?:Ärende|Arende|Ticket)\s*#(\d+)\]/iu', $subject, $m)) {
            // Svar på ett ärende som slagits ihop hamnar i det nya ärendet
            return Tickets::resolveMerged((int) $m[1]);
        }

        return null;
    }

    // ---------------------------------------------------------
    // Textbehandling
    // ---------------------------------------------------------

    public static function normalizeText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    /**
     * Ta bort citerad text från ett mailsvar.
     */
    public static function stripReply(string $text): string
    {
        $text  = self::normalizeText($text);
        $lines = explode("\n", $text);
        $keep  = [];

        $stopPatterns = [
            // Både nuvarande och tidigare markering börjar så här
            '/##- Skriv ditt svar ovanför denna rad/u',
            '/^-{2,}\s*(Original Message|Ursprungligt meddelande|Originalmeddelande)/iu',
            '/^_{5,}/u',
            '/^(From|Från|Von):\s/iu',
            '/^(On|Den)\s.+(wrote|skrev):\s*$/iu',
            '/^>/u',
        ];

        foreach ($lines as $line) {
            foreach ($stopPatterns as $pattern) {
                if (preg_match($pattern, trim($line))) {
                    break 2;
                }
            }

            $keep[] = $line;
        }

        return trim(implode("\n", $keep));
    }
}
