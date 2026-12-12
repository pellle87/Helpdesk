<?php
/**
 * Hämtar olästa mail från brevlådan (Microsoft 365, IMAP eller POP3) och
 * skapar ärenden eller lägger till kommentarer i befintliga ärenden.
 */

class MailFetcher
{
    private ?MailSource $source = null;
    private array $log = [];

    /**
     * Kör en hämtning. Returnerar en logg med vad som hände.
     */
    public function run(): array
    {
        if (!config('mail_fetch.enabled', false)) {
            return [t('Mailhämtning är avstängd.')];
        }

        $this->source = MailSources::create();

        try {
            $top = max(1, min(100, (int) config('mail_fetch.batch_size', 25)));

            foreach ($this->source->fetch($top) as $message) {
                try {
                    $this->processMessage($message);
                } catch (Throwable $e) {
                    $this->log[] = t('FEL för "') . $message['subject'] . '": ' . $e->getMessage();
                }
            }
        } finally {
            $this->source->close();
        }

        if (!$this->log) {
            $this->log[] = t('Inga nya mail.');
        }

        return $this->log;
    }

    private function processMessage(array $message): void
    {
        $messageId = self::messageKey($message);
        $subject   = trim($message['subject']) ?: t('(inget ämne)');
        $fromEmail = mb_strtolower($message['from_email']);
        $fromName  = $message['from_name'];

        // Redan hanterat?
        if (DB::value('SELECT 1 FROM processed_mail WHERE internet_message_id = ?', [$messageId])) {
            $this->finish($message, null, 'duplicate');
            return;
        }

        // Undvik mailloopar och autosvar
        if ($fromEmail === '' || $this->isOwnAddress($fromEmail) || !empty($message['auto']) || $this->isAutoReply($subject)) {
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
        // Ärendenumret i ämnet ([Ärende #123]), oavsett hur många SV:/RE: som står före.
        // Annars: svar i samma mailtråd som ett tidigare hämtat mail.
        $ticketId = $this->findTicketId($subject) ?? $this->findTicketByThread($message['references'] ?? []);
        $ticket   = $ticketId ? Tickets::find($ticketId) : null;

        if ($ticket && $ticket['status'] === 'closed') {
            // Stängda ärenden öppnas inte igen: svaret blir ett nytt ärende med hänvisning
            $cleanSubject = trim(preg_replace('/\[(?:Ärende|Arende|Ticket)\s*#\d+\]/iu', '', $subject));
            $cleanSubject = preg_replace('/^((sv|re|vb|fw|fwd)\s*:\s*)+/iu', '', $cleanSubject);

            $message['body'] = t('Uppföljning av stängt ärende #') . $ticket['id'] . "\n\n"
                . self::stripReply((string) ($message['unique_body'] ?? $message['body']));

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
        $body = $message['unique_body'] ?? $message['body'];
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
        $subject = self::cleanSubject($subject);

        $body = trim(self::normalizeText($message['body']));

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

        foreach ($message['cc'] as $cc) {
            $email = mb_strtolower($cc['email']);

            if ($email === '' || $this->isOwnAddress($email)) {
                continue;
            }

            $ccUser = Users::findByEmail($email);

            if (!$ccUser && config('mail_fetch.create_unknown_users', true)) {
                $ccUser = Users::findOrCreate($email, $cc['name'], 'email');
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
        // Graph säger om det finns bilagor, så att vi slipper ett anrop per mail
        if (isset($message['has_files']) && !$message['has_files']) {
            return;
        }

        foreach ($this->source->attachments($message) as $file) {
            if ($file['inline'] && $file['size'] < 15000) {
                continue;
            }

            if ($file['content'] === '' || strlen($file['content']) > (int) config('uploads.max_size_mb', 15) * 1024 * 1024) {
                continue;
            }

            Attachments::store($file['name'], $file['content'], $ticketId, $commentId, $userId);
        }
    }

    /**
     * Spara att mailet är hanterat och markera det i brevlådan.
     */
    private function finish(array $message, ?int $ticketId, string $result): void
    {
        DB::query(
            'INSERT IGNORE INTO processed_mail (internet_message_id, ticket_id, result) VALUES (?, ?, ?)',
            [self::messageKey($message), $ticketId, $result]
        );

        $this->source->done($message);
    }

    /**
     * Message-ID, eller ett id från källan om mailet saknar ett.
     */
    private static function messageKey(array $message): string
    {
        $id = trim((string) $message['message_id']);

        if ($id === '') {
            $id = MailSources::method() . ':' . sha1($message['key'] . '|' . $message['subject'] . '|' . $message['from_email']);
        }

        return mb_substr($id, 0, 255);
    }

    private function isOwnAddress(string $email): bool
    {
        $own = array_merge($this->source->ownAddresses(), [mb_strtolower((string) config('mail.from_email'))]);

        return in_array($email, $own, true);
    }

    private function isAutoReply(string $subject): bool
    {
        return (bool) preg_match(
            '/^(automatiskt svar|autosvar|automatic reply|auto(matic)?[- ]?reply|out of office|frånvaro|undeliverable|olevererbart|delivery status notification)/i',
            $subject
        );
    }

    /**
     * "SV: SV: RE: Skrivaren" => "Skrivaren". Svars- och vidarebefordringsprefix på flera språk.
     */
    public static function cleanSubject(string $subject): string
    {
        $clean = preg_replace('/^\s*((sv|re|vb|fw|fwd|aw|wg|vs|tr|antw|rif|res)(\[\d+\])?\s*:\s*)+/iu', '', $subject);
        $clean = trim((string) $clean);

        return $clean !== '' ? $clean : $subject;
    }

    /**
     * Ärende för ett tidigare hämtat mail i samma tråd (In-Reply-To/References).
     */
    private function findTicketByThread(array $references): ?int
    {
        if (!$references) {
            return null;
        }

        $ticketId = DB::value(
            'SELECT ticket_id FROM processed_mail
             WHERE ticket_id IS NOT NULL AND internet_message_id IN (' . implode(',', array_fill(0, count($references), '?')) . ')
             ORDER BY id DESC LIMIT 1',
            array_values($references)
        );

        return $ticketId ? Tickets::resolveMerged((int) $ticketId) : null;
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

        // Platshållare för inbäddade bilder: "[image: bild.png]" (Gmail) och "[cid:image001.png@...]" (Outlook).
        // Bilderna sparas som bilagor.
        $text = preg_replace('/^[ \t]*\[(?:image: [^\]\n]*|cid:[^\]\n]*)\][ \t]*$\n?/mu', '', $text);
        $text = preg_replace('/[ \t]*\[(?:image: [^\]\n]*|cid:[^\]\n]*)\]/u', '', $text);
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
            '/^(On|Den|Am|Le)\s.+\b(wrote|skrev|schrieb|a écrit)\b.*:\s*$/iu',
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
