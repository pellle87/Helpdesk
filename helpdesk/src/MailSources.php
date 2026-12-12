<?php
/**
 * Varifrån mailhämtningen läser: Microsoft 365 (Graph), IMAP eller POP3.
 *
 * Alla källor ger mail i samma form:
 *   key          källans eget id (Graph-id, IMAP-UID, POP3-nummer)
 *   message_id   Message-ID, för att känna igen redan hanterade mail
 *   subject, from_email, from_name, body (text), unique_body (bara nytt innehåll, eller null)
 *   cc           [['email' => ..., 'name' => ...], ...]
 *   auto         true för autosvar enligt rubrikerna
 */

interface MailSource
{
    public function fetch(int $limit): array;

    /** Antal olästa/ohämtade mail, utan att ladda ner dem */
    public function pending(): int;

    /** @return array<int, array{name:string, content:string, inline:bool, size:int}> */
    public function attachments(array $message): array;

    /** Markera som hanterat i brevlådan (läst, flyttat eller borttaget) */
    public function done(array $message): void;

    public function close(): void;

    /** Brevlådans egna adresser, för att undvika mailloopar */
    public function ownAddresses(): array;
}

class MailSources
{
    public const METHODS = ['imap', 'pop3', 'graph'];

    /** Valbara intervall i minuter */
    public const INTERVALS = [1, 2, 5, 10, 15, 30, 60];

    public static function interval(): int
    {
        $minutes = (int) config('mail_fetch.interval', 1);

        return in_array($minutes, self::INTERVALS, true) ? $minutes : 1;
    }

    /**
     * Är det dags att hämta? Cron körs varje minut. Några sekunders marginal,
     * så att en körning som startar lite tidigt inte hoppar över en hel period.
     */
    public static function due(?int $now = null): bool
    {
        $now  = $now ?? time();
        $last = (int) DB::getSetting('mail_fetch_last_run');

        return self::pushPending() || $now - $last >= self::interval() * 60 - 15;
    }

    /**
     * Har Microsoft 365 meddelat att nytt mail kommit sedan senaste hämtningen?
     */
    public static function pushPending(): bool
    {
        $push = (int) DB::getSetting('mail_fetch_push_at');

        return $push > 0 && $push >= (int) DB::getSetting('mail_fetch_last_run');
    }

    public static function markRun(?int $now = null): void
    {
        DB::setSetting('mail_fetch_last_run', (string) ($now ?? time()));
    }

    public static function method(): string
    {
        $method = (string) config('mail_fetch.method', 'graph');

        return in_array($method, self::METHODS, true) ? $method : 'graph';
    }

    /**
     * Går Microsoft 365 att välja? Kräver aktiverad modul och app-registrering.
     */
    public static function graphAvailable(): bool
    {
        return Modules::enabled('m365')
            && (string) config('m365.tenant_id', '') !== ''
            && (string) config('m365.client_id', '') !== ''
            && (string) config('m365.client_secret', '') !== '';
    }

    public static function create(): MailSource
    {
        return match (self::method()) {
            'imap'  => new ImapMailSource(),
            'pop3'  => new Pop3MailSource(),
            default => self::graphAvailable()
                ? new GraphMailSource()
                : throw new RuntimeException(t('Microsoft 365 är inte aktiverat eller konfigurerat. Välj IMAP eller POP3.')),
        };
    }

    /**
     * Testa anslutning och inloggning utan att hämta något.
     */
    public static function test(): string
    {
        $source = self::create();

        try {
            $count = $source->pending();
        } finally {
            $source->close();
        }

        return t('Anslutningen fungerar. {count} olästa mail väntar.', ['count' => $count]);
    }

    public static function server(): array
    {
        return [
            (string) config('mail_fetch.host', ''),
            (int) config('mail_fetch.port', 993),
            (string) config('mail_fetch.encryption', 'ssl'),
            (string) config('mail_fetch.username', ''),
            (string) config('mail_fetch.password', ''),
        ];
    }

    /**
     * Gemensam form för ett tolkat rått mail.
     */
    public static function fromRaw(string $key, string $raw): array
    {
        $parsed = MimeParser::parse($raw);

        return [
            'key'         => $key,
            'message_id'  => $parsed['message_id'],
            'subject'     => $parsed['subject'],
            'from_email'  => $parsed['from_email'],
            'from_name'   => $parsed['from_name'],
            'body'        => $parsed['body'],
            'unique_body' => null,
            'cc'          => $parsed['cc'],
            'auto'        => $parsed['auto_submitted'],
            'files'       => $parsed['attachments'],
            'references'  => $parsed['references'],
        ];
    }
}

/**
 * Microsoft 365-brevlåda via Graph.
 */
class GraphMailSource implements MailSource
{
    private string $mailbox;

    public function __construct()
    {
        $this->mailbox = (string) config('mail_fetch.mailbox');

        if ($this->mailbox === '') {
            throw new RuntimeException(t('Ange vilken brevlåda som ska läsas.'));
        }
    }

    public function fetch(int $limit): array
    {
        // Graph kräver att fältet i $orderby också finns först i $filter
        $query = http_build_query([
            '$filter'  => 'receivedDateTime ge 1900-01-01T00:00:00Z and isRead eq false',
            '$orderby' => 'receivedDateTime asc',
            '$top'     => $limit,
            '$select'  => 'id,subject,from,body,uniqueBody,internetMessageId,hasAttachments,ccRecipients,toRecipients,internetMessageHeaders',
        ]);

        $result = Graph::call(
            'GET',
            $this->path('/mailFolders/inbox/messages?' . $query),
            null,
            ['Prefer' => 'outlook.body-content-type="text"']
        );

        $messages = [];

        foreach ($result['value'] ?? [] as $message) {
            $messages[] = [
                'key'         => (string) $message['id'],
                'message_id'  => (string) ($message['internetMessageId'] ?? $message['id']),
                'subject'     => (string) ($message['subject'] ?? ''),
                'from_email'  => mb_strtolower((string) ($message['from']['emailAddress']['address'] ?? '')),
                'from_name'   => (string) ($message['from']['emailAddress']['name'] ?? ''),
                'body'        => (string) ($message['body']['content'] ?? ''),
                'unique_body' => isset($message['uniqueBody']['content']) ? (string) $message['uniqueBody']['content'] : null,
                'cc'          => array_map(fn ($cc) => [
                    'email' => mb_strtolower((string) ($cc['emailAddress']['address'] ?? '')),
                    'name'  => (string) ($cc['emailAddress']['name'] ?? ''),
                ], $message['ccRecipients'] ?? []),
                'auto'        => false,
                'has_files'   => !empty($message['hasAttachments']),
                'references'  => self::threadIds($message['internetMessageHeaders'] ?? []),
            ];
        }

        return $messages;
    }

    /**
     * In-Reply-To och References ur Graphs rubriklista.
     */
    private static function threadIds(array $headers): array
    {
        $value = '';

        foreach ($headers as $header) {
            if (in_array(strtolower((string) ($header['name'] ?? '')), ['in-reply-to', 'references'], true)) {
                $value .= ' ' . (string) ($header['value'] ?? '');
            }
        }

        return MimeParser::messageIds($value);
    }

    public function pending(): int
    {
        $query  = http_build_query(['$filter' => 'isRead eq false', '$top' => 100, '$select' => 'id']);
        $result = Graph::call('GET', $this->path('/mailFolders/inbox/messages?' . $query));

        return count($result['value'] ?? []);
    }

    public function attachments(array $message): array
    {
        $result = Graph::call('GET', $this->path('/messages/' . rawurlencode($message['key']) . '/attachments'));
        $files  = [];

        foreach ($result['value'] ?? [] as $att) {
            if (($att['@odata.type'] ?? '') !== '#microsoft.graph.fileAttachment') {
                continue;
            }

            $content = base64_decode($att['contentBytes'] ?? '', true);

            if ($content === false || $content === '') {
                continue;
            }

            $files[] = [
                'name'    => (string) ($att['name'] ?? 'bilaga'),
                'content' => $content,
                'inline'  => !empty($att['isInline']),
                'size'    => (int) ($att['size'] ?? strlen($content)),
            ];
        }

        return $files;
    }

    public function done(array $message): void
    {
        $path = $this->path('/messages/' . rawurlencode($message['key']));

        Graph::call('PATCH', $path, ['isRead' => true]);

        $folderId = $this->processedFolderId();

        if ($folderId) {
            Graph::call('POST', $path . '/move', ['destinationId' => $folderId]);
        }
    }

    public function close(): void
    {
    }

    public function ownAddresses(): array
    {
        return [mb_strtolower($this->mailbox)];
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
        $result = Graph::call('GET', $this->path('/mailFolders?' . $filter));

        $folderId = $result['value'][0]['id'] ?? null;

        if (!$folderId) {
            $created  = Graph::call('POST', $this->path('/mailFolders'), ['displayName' => $name]);
            $folderId = $created['id'] ?? null;
        }

        if ($folderId) {
            DB::setSetting($cacheKey, $folderId);
        }

        return $folderId;
    }

    private function path(string $suffix): string
    {
        return '/users/' . rawurlencode($this->mailbox) . $suffix;
    }
}

/**
 * IMAP: läser olästa mail i vald mapp, markerar som lästa och flyttar eventuellt.
 */
class ImapMailSource implements MailSource
{
    private ImapClient $client;
    private bool $connected = false;

    public function __construct()
    {
        [$host, $port, $encryption, $username, $password] = MailSources::server();

        if ($host === '' || $username === '') {
            throw new RuntimeException(t('Fyll i server och användarnamn för IMAP.'));
        }

        $this->client = new ImapClient($host, $port, $encryption, $username, $password);
    }

    private function ensureConnected(): void
    {
        if (!$this->connected) {
            $this->client->connect((string) config('mail_fetch.folder', 'INBOX') ?: 'INBOX');
            $this->connected = true;
        }
    }

    public function pending(): int
    {
        $this->ensureConnected();

        return count($this->client->unseen(PHP_INT_MAX));
    }

    public function fetch(int $limit): array
    {
        $this->ensureConnected();

        $messages = [];

        foreach ($this->client->unseen($limit) as $uid) {
            $messages[] = MailSources::fromRaw((string) $uid, $this->client->fetch($uid));
        }

        return $messages;
    }

    public function attachments(array $message): array
    {
        return $message['files'] ?? [];
    }

    public function done(array $message): void
    {
        $uid = (int) $message['key'];

        $this->client->markSeen($uid);

        $folder = trim((string) config('mail_fetch.processed_folder', ''));

        if ($folder !== '') {
            $this->client->move($uid, $folder);
        }
    }

    public function close(): void
    {
        $this->client->logout();
        $this->connected = false;
    }

    public function ownAddresses(): array
    {
        $username = mb_strtolower((string) config('mail_fetch.username', ''));

        return str_contains($username, '@') ? [$username] : [];
    }
}

/**
 * POP3: hämtar mail och tar bort dem från servern, eller lämnar dem kvar
 * och kommer ihåg vilka som redan hämtats.
 */
class Pop3MailSource implements MailSource
{
    private Pop3Client $client;
    private bool $connected = false;

    public function __construct()
    {
        [$host, $port, $encryption, $username, $password] = MailSources::server();

        if ($host === '' || $username === '') {
            throw new RuntimeException(t('Fyll i server och användarnamn för POP3.'));
        }

        $this->client = new Pop3Client($host, $port, $encryption, $username, $password);
    }

    private function ensureConnected(): void
    {
        if (!$this->connected) {
            $this->client->connect();
            $this->connected = true;
        }
    }

    public function pending(): int
    {
        return count($this->unseenList());
    }

    /**
     * Meddelandenummer => unikt id för mail som inte hämtats än.
     */
    private function unseenList(): array
    {
        $this->ensureConnected();

        // Hoppa över mail som redan hämtats (när de lämnas kvar på servern)
        $all  = $this->client->list(PHP_INT_MAX);
        $seen = [];

        if ($all) {
            $keys = array_map(fn ($uid) => self::seenKey($uid), $all);
            $rows = DB::all(
                'SELECT internet_message_id FROM processed_mail WHERE internet_message_id IN (' . implode(',', array_fill(0, count($keys), '?')) . ')',
                array_values($keys)
            );
            $seen = array_flip(array_column($rows, 'internet_message_id'));
        }

        return array_filter($all, fn ($uid) => !isset($seen[self::seenKey($uid)]));
    }

    public function fetch(int $limit): array
    {
        $messages = [];

        foreach ($this->unseenList() as $number => $uid) {
            $message        = MailSources::fromRaw((string) $number, $this->client->retrieve($number));
            $message['uid'] = $uid;
            $messages[]     = $message;

            if (count($messages) >= $limit) {
                break;
            }
        }

        return $messages;
    }

    public function attachments(array $message): array
    {
        return $message['files'] ?? [];
    }

    public function done(array $message): void
    {
        if (config('mail_fetch.pop3_delete', true)) {
            $this->client->delete((int) $message['key']);
            return;
        }

        DB::query(
            'INSERT IGNORE INTO processed_mail (internet_message_id, ticket_id, result) VALUES (?, NULL, ?)',
            [self::seenKey((string) ($message['uid'] ?? '')), 'pop3_seen']
        );
    }

    public function close(): void
    {
        $this->client->quit();
        $this->connected = false;
    }

    public function ownAddresses(): array
    {
        $username = mb_strtolower((string) config('mail_fetch.username', ''));

        return str_contains($username, '@') ? [$username] : [];
    }

    private static function seenKey(string $uid): string
    {
        return mb_substr('pop3:' . sha1((string) config('mail_fetch.host') . '|' . (string) config('mail_fetch.username')) . ':' . $uid, 0, 255);
    }
}
