<?php
/**
 * Allmänt REST-API för andra system (rest.php).
 *
 * Varje anrop görs med en API-token och kontrolleras mot tokens behörigheter
 * (se ApiTokens::scopes). Allt svarar med JSON:
 *   {"ok": true, "data": ...}           lyckat anrop
 *   {"ok": false, "error": "..."}       fel, med HTTP-status 4xx/5xx
 *
 * Listor har dessutom "page", "per_page" och "total".
 */

class RestApi
{
    public const DEFAULT_PER_PAGE = 50;
    public const MAX_PER_PAGE     = 200;

    /** Högst så här många anrop respektive ändringar per token och 10 minuter */
    public const LIMIT_REQUESTS = 1200;
    public const LIMIT_WRITES   = 120;

    private array $token;
    private string $method;
    private array $input = [];

    public function __construct(array $token, string $method)
    {
        $this->token  = $token;
        $this->method = strtoupper($method);
    }

    // ---------------------------------------------------------
    // Routning
    // ---------------------------------------------------------

    /**
     * Hantera anropet för sökvägen $path, t.ex. "tickets/12/comments".
     */
    public function handle(string $path): never
    {
        $parts = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));

        // Valfritt versionsprefix: v1/tickets
        if (($parts[0] ?? '') === 'v1') {
            array_shift($parts);
        }

        $write = in_array($this->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true);

        if (self::throttled((int) $this->token['id'], $write)) {
            header('Retry-After: 60');
            self::error(t('För många anrop. Vänta en stund.'), 429);
        }

        if ($write) {
            $this->input = self::readJson();
        }

        $resource = $parts[0] ?? '';
        $id       = $parts[1] ?? null;
        $sub      = $parts[2] ?? null;
        $subId    = $parts[3] ?? null;

        if ($id !== null && !ctype_digit($id) && !($resource === 'inbox' && $id === 'count')) {
            self::error(t('Hittades inte.'), 404);
        }

        match (true) {
            $resource === '' || $resource === 'me'          => $this->me(),
            $resource === 'tickets' && $id === null         => $this->method === 'POST' ? $this->createTicket() : $this->listTickets(),
            $resource === 'tickets' && $sub === null        => in_array($this->method, ['PATCH', 'POST', 'PUT'], true)
                                                                ? $this->updateTicket((int) $id)
                                                                : $this->showTicket((int) $id),
            $resource === 'tickets' && $sub === 'comments'  => $this->method === 'POST'
                                                                ? $this->addComment((int) $id)
                                                                : $this->listComments((int) $id),
            $resource === 'tickets' && $sub === 'attachments' && $subId !== null && ctype_digit($subId)
                                                            => $this->downloadAttachment((int) $id, (int) $subId),
            $resource === 'tickets' && $sub === 'time'      => $this->ticketTime((int) $id),
            $resource === 'inbox'                           => $this->inbox($id === 'count'),
            $resource === 'stats'                           => $this->stats(),
            $resource === 'categories'                      => $this->categories(),
            $resource === 'users' && $id === null           => $this->listUsers(),
            $resource === 'users'                           => $this->showUser((int) $id),
            $resource === 'operators'                       => $this->operators(),
            $resource === 'kb' && $id === null              => $this->listKb(),
            $resource === 'kb'                              => $this->showKb((int) $id),
            $resource === 'calendar'                        => $this->calendar(),
            $resource === 'time'                            => $this->time(),
            default                                         => self::error(t('Hittades inte.'), 404),
        };
    }

    // ---------------------------------------------------------
    // Gemensamt
    // ---------------------------------------------------------

    public static function error(string $message, int $status): never
    {
        json_response(['ok' => false, 'error' => $message], $status);
    }

    private static function ok(mixed $data, array $extra = [], int $status = 200): never
    {
        json_response(array_merge(['ok' => true, 'data' => $data], $extra), $status);
    }

    private function require(string $scope): void
    {
        if (!ApiTokens::can($this->token, $scope)) {
            self::error(t('Token saknar behörigheten {scope}.', ['scope' => $scope]), 403);
        }
    }

    private function requireMethod(string ...$methods): void
    {
        if (!in_array($this->method, $methods, true)) {
            header('Allow: ' . implode(', ', $methods));
            self::error(t('Fel metod.'), 405);
        }
    }

    private function userId(): int
    {
        return (int) $this->token['user_id'];
    }

    private static function readJson(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, 262145);

        if ($raw === false || strlen($raw) > 262144) {
            self::error(t('För stor begäran.'), 413);
        }

        if (trim($raw) === '') {
            return [];
        }

        $data = json_decode($raw, true);

        if (!is_array($data)) {
            self::error(t('Skicka JSON.'), 400);
        }

        return $data;
    }

    /**
     * Sidindelning från ?page= och ?per_page=. Returnerar [sida, per sida, offset].
     */
    private static function paging(): array
    {
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = (int) ($_GET['per_page'] ?? self::DEFAULT_PER_PAGE);
        $perPage = $perPage > 0 ? min($perPage, self::MAX_PER_PAGE) : self::DEFAULT_PER_PAGE;

        return [$page, $perPage, ($page - 1) * $perPage];
    }

    /**
     * Datum eller datum och tid från frågan, som 'Y-m-d H:i:s'. Null om tomt.
     */
    private static function dateParam(string $name, bool $endOfDay = false): ?string
    {
        $value = trim((string) ($_GET[$name] ?? ''));

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $value .= $endOfDay ? ' 23:59:59' : ' 00:00:00';
        }

        $time = strtotime($value);

        if ($time === false) {
            self::error(t('Ogiltigt datum i {name}.', ['name' => $name]), 422);
        }

        return date('Y-m-d H:i:s', $time);
    }

    /**
     * Enkel gräns per token: anrop och ändringar de senaste 10 minuterna.
     */
    private static function throttled(int $tokenId, bool $write): bool
    {
        $file   = sys_get_temp_dir() . '/helpdesk-rest-' . $tokenId . '.json';
        $handle = @fopen($file, 'c+');

        if (!$handle) {
            return false;
        }

        flock($handle, LOCK_EX);

        $data   = json_decode((string) stream_get_contents($handle), true);
        $now    = time();
        $recent = fn ($list) => array_values(array_filter(
            is_array($list) ? $list : [],
            fn ($t) => is_int($t) && $t > $now - 600
        ));

        $requests = $recent($data['r'] ?? []);
        $writes   = $recent($data['w'] ?? []);
        $limited  = count($requests) >= self::LIMIT_REQUESTS || ($write && count($writes) >= self::LIMIT_WRITES);

        if (!$limited) {
            $requests[] = $now;

            if ($write) {
                $writes[] = $now;
            }
        }

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode(['r' => $requests, 'w' => $writes]));
        flock($handle, LOCK_UN);
        fclose($handle);

        return $limited;
    }

    // ---------------------------------------------------------
    // Utdata
    // ---------------------------------------------------------

    private static function ticketOut(array $row): array
    {
        return [
            'id'              => (int) $row['id'],
            'subject'         => $row['subject'],
            'status'          => $row['status'],
            'priority'        => $row['priority'],
            'type'            => $row['ticket_type'],
            'source'          => $row['source'],
            'requester'       => [
                'id'    => (int) $row['requester_id'],
                'name'  => $row['requester_name'] ?? null,
                'email' => $row['requester_email'] ?? null,
            ],
            'assignee'        => $row['assigned_to'] !== null
                ? ['id' => (int) $row['assigned_to'], 'name' => $row['assignee_name'] ?? null]
                : null,
            'categories'      => $row['category_names'] !== null && $row['category_names'] !== ''
                ? explode(', ', (string) $row['category_names'])
                : [],
            'in_inbox'        => $row['inbox_at'] !== null,
            'approval_status' => $row['approval_status'],
            'merged_into'     => $row['merged_into'] !== null ? (int) $row['merged_into'] : null,
            'external_ref'    => $row['external_ref'],
            'resolution_code' => $row['resolution_code'],
            'resolution_text' => $row['resolution_text'],
            'created_at'      => $row['created_at'],
            'updated_at'      => $row['last_activity_at'],
            'resolved_at'     => $row['resolved_at'],
            'closed_at'       => $row['closed_at'],
            'sla'             => [
                'first_response_due' => $row['sla_first_due'],
                'first_response_at'  => $row['first_response_at'],
                'resolve_due'        => $row['sla_resolve_due'],
            ],
            'url'             => url('ticket.php', ['id' => (int) $row['id']]),
        ];
    }

    private static function userOut(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'name'          => $row['name'],
            'email'         => $row['email'],
            'role'          => $row['role'],
            'is_active'     => (bool) $row['is_active'],
            'company'       => $row['order_company'],
            'manager_id'    => $row['manager_id'] !== null ? (int) $row['manager_id'] : null,
            'auth_source'   => $row['auth_source'],
            'last_login_at' => $row['last_login_at'],
            'created_at'    => $row['created_at'],
        ];
    }

    private const TICKET_SELECT = 'SELECT t.*,
                    r.name  AS requester_name,
                    r.email AS requester_email,
                    a.name  AS assignee_name,
                    ' . Tickets::CATEGORY_NAMES_SQL . ' AS category_names
             FROM tickets t
             JOIN users r      ON r.id = t.requester_id
             LEFT JOIN users a ON a.id = t.assigned_to';

    private function loadTicket(int $id): array
    {
        $row = DB::one(self::TICKET_SELECT . ' WHERE t.id = ?', [$id]);

        if (!$row) {
            self::error(t('Ärendet hittades inte.'), 404);
        }

        return $row;
    }

    // ---------------------------------------------------------
    // Token
    // ---------------------------------------------------------

    private function me(): never
    {
        $this->requireMethod('GET');

        self::ok([
            'name'       => $this->token['name'],
            'scopes'     => ApiTokens::scopeList($this->token),
            'expires_at' => $this->token['expires_at'],
            'version'    => APP_VERSION,
        ]);
    }

    // ---------------------------------------------------------
    // Ärenden
    // ---------------------------------------------------------

    private function listTickets(): never
    {
        $this->requireMethod('GET', 'POST');
        $this->require('tickets.read');

        $where  = [];
        $params = [];

        $status = (string) ($_GET['status'] ?? 'all');

        if ($status === 'active') {
            $where[] = "t.status NOT IN ('resolved', 'closed')";
        } elseif ($status === 'done') {
            $where[] = "t.status IN ('resolved', 'closed')";
        } elseif (array_key_exists($status, status_labels())) {
            $where[]  = 't.status = ?';
            $params[] = $status;
        } elseif ($status !== 'all') {
            self::error(t('Ogiltigt värde i {name}.', ['name' => 'status']), 422);
        }

        $filters = [
            'priority' => ['t.priority', priority_labels()],
            'type'     => ['t.ticket_type', type_labels()],
        ];

        foreach ($filters as $name => [$column, $valid]) {
            $value = (string) ($_GET[$name] ?? '');

            if ($value === '') {
                continue;
            }

            if (!array_key_exists($value, $valid)) {
                self::error(t('Ogiltigt värde i {name}.', ['name' => $name]), 422);
            }

            $where[]  = $column . ' = ?';
            $params[] = $value;
        }

        if (isset($_GET['assigned_to'])) {
            $value = (string) $_GET['assigned_to'];

            if ($value === 'none' || $value === '') {
                $where[] = 't.assigned_to IS NULL';
            } else {
                $where[]  = 't.assigned_to = ?';
                $params[] = (int) $value;
            }
        }

        if (!empty($_GET['requester_id'])) {
            $where[]  = 't.requester_id = ?';
            $params[] = (int) $_GET['requester_id'];
        }

        if (!empty($_GET['category_id'])) {
            $where[]  = 't.id IN (SELECT ticket_id FROM ticket_categories WHERE category_id = ?)';
            $params[] = (int) $_GET['category_id'];
        }

        if (isset($_GET['in_inbox']) && $_GET['in_inbox'] !== '') {
            $where[] = $_GET['in_inbox'] ? 't.inbox_at IS NOT NULL' : 't.inbox_at IS NULL';
        }

        if (!empty($_GET['external_ref'])) {
            $where[]  = 't.external_ref = ?';
            $params[] = mb_substr((string) $_GET['external_ref'], 0, 190);
        }

        $dates = [
            'created_since' => ['t.created_at >= ?', false],
            'created_until' => ['t.created_at <= ?', true],
            'updated_since' => ['t.last_activity_at >= ?', false],
        ];

        foreach ($dates as $name => [$sql, $endOfDay]) {
            $value = self::dateParam($name, $endOfDay);

            if ($value !== null) {
                $where[]  = $sql;
                $params[] = $value;
            }
        }

        $q = trim((string) ($_GET['q'] ?? ''));

        if ($q !== '') {
            $like     = '%' . str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($q, 0, 200)) . '%';
            $where[]  = '(t.subject LIKE ? OR t.id IN (SELECT ticket_id FROM comments WHERE body LIKE ? AND is_internal = 0))';
            array_push($params, $like, $like);
        }

        $sorts = [
            'id'      => 't.id',
            'created' => 't.created_at',
            'updated' => 't.last_activity_at',
        ];

        $sort = $sorts[(string) ($_GET['sort'] ?? 'id')] ?? 't.id';
        $dir  = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        [$page, $perPage, $offset] = self::paging();

        $total = (int) DB::value('SELECT COUNT(*) FROM tickets t' . $whereSql, $params);
        $rows  = DB::all(
            self::TICKET_SELECT . $whereSql . " ORDER BY {$sort} {$dir}, t.id {$dir} LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        self::ok(array_map([self::class, 'ticketOut'], $rows), [
            'page'     => $page,
            'per_page' => $perPage,
            'total'    => $total,
        ]);
    }

    private function showTicket(int $id): never
    {
        $this->requireMethod('GET');
        $this->require('tickets.read');

        $row  = $this->loadTicket($id);
        $data = self::ticketOut($row);

        $data['description'] = Tickets::description($id)['body'] ?? '';
        $data['participants'] = array_map(
            fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name']],
            Tickets::participants($id)
        );
        $data['comments']    = $this->comments($id);
        $data['attachments'] = $this->attachments($id);
        $data['checklist']   = array_map(fn ($item) => [
            'title'   => $item['title'],
            'done_at' => $item['done_at'],
        ], DB::all('SELECT title, done_at FROM ticket_checklist WHERE ticket_id = ? ORDER BY sort_order, id', [$id]));

        if (ApiTokens::can($this->token, 'time.read') && Modules::enabled('time')) {
            $data['time_minutes'] = (int) DB::value('SELECT COALESCE(SUM(minutes), 0) FROM time_entries WHERE ticket_id = ?', [$id]);
        }

        self::ok($data);
    }

    private function comments(int $ticketId): array
    {
        $internal = ApiTokens::can($this->token, 'tickets.internal');

        return array_map(fn ($c) => [
            'id'          => (int) $c['id'],
            'author'      => $c['user_id'] !== null ? ['id' => (int) $c['user_id'], 'name' => $c['author_name']] : null,
            'body'        => $c['body'],
            'is_internal' => (bool) $c['is_internal'],
            'source'      => $c['source'],
            'created_at'  => $c['created_at'],
            'edited_at'   => $c['edited_at'],
        ], Tickets::comments($ticketId, $internal));
    }

    private function attachments(int $ticketId): array
    {
        $sql = 'SELECT a.id, a.comment_id, a.original_name, a.mime_type, a.size_bytes, a.created_at
                FROM attachments a
                LEFT JOIN comments c ON c.id = a.comment_id
                WHERE a.ticket_id = ?';

        if (!ApiTokens::can($this->token, 'tickets.internal')) {
            $sql .= ' AND (c.id IS NULL OR c.is_internal = 0)';
        }

        return array_map(fn ($a) => [
            'id'         => (int) $a['id'],
            'comment_id' => $a['comment_id'] !== null ? (int) $a['comment_id'] : null,
            'name'       => $a['original_name'],
            'mime_type'  => $a['mime_type'],
            'size'       => (int) $a['size_bytes'],
            'created_at' => $a['created_at'],
        ], DB::all($sql . ' ORDER BY a.id', [$ticketId]));
    }

    private function listComments(int $id): never
    {
        $this->requireMethod('GET');
        $this->require('tickets.read');
        $this->loadTicket($id);

        self::ok($this->comments($id));
    }

    private function downloadAttachment(int $ticketId, int $attachmentId): never
    {
        $this->requireMethod('GET');
        $this->require('tickets.read');

        $attachment = Attachments::find($attachmentId);

        // Bilagan måste höra till ärendet i adressen
        if (!$attachment || (int) $attachment['ticket_id'] !== $ticketId) {
            self::error(t('Bilagan hittades inte.'), 404);
        }

        if ($attachment['comment_id'] && !ApiTokens::can($this->token, 'tickets.internal')) {
            $internal = DB::value('SELECT is_internal FROM comments WHERE id = ?', [(int) $attachment['comment_id']]);

            if ($internal) {
                self::error(t('Bilagan hittades inte.'), 404);
            }
        }

        $path = Attachments::fullPath($attachment);

        if (!is_file($path)) {
            self::error(t('Filen saknas på disken.'), 404);
        }

        $filename = (string) $attachment['original_name'];

        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header(sprintf(
            'Content-Disposition: attachment; filename="%s"; filename*=UTF-8\'\'%s',
            preg_replace('/[^\x20-\x7E]/', '_', str_replace('"', '', $filename)),
            rawurlencode($filename)
        ));

        readfile($path);
        exit;
    }

    private function createTicket(): never
    {
        $this->require('tickets.write');

        $in      = $this->input;
        $subject = trim(preg_replace('/\s+/', ' ', (string) ($in['subject'] ?? '')));
        $body    = trim((string) ($in['body'] ?? ''));

        if ($subject === '') {
            self::error(t('Fältet {name} saknas.', ['name' => 'subject']), 422);
        }

        $priority = (string) ($in['priority'] ?? $this->token['priority'] ?? 'normal');

        if (!array_key_exists($priority, priority_labels())) {
            self::error(t('Ogiltigt värde i {name}.', ['name' => 'priority']), 422);
        }

        $type = (string) ($in['type'] ?? 'incident');

        if (!array_key_exists($type, type_labels())) {
            self::error(t('Ogiltigt värde i {name}.', ['name' => 'type']), 422);
        }

        $categoryIds = $in['category_ids'] ?? (isset($in['category_id']) ? [$in['category_id']] : []);
        $categoryIds = is_array($categoryIds) ? array_map('intval', $categoryIds) : [];

        if (!$categoryIds && $this->token['category_id']) {
            $categoryIds = [(int) $this->token['category_id']];
        }

        // Beställare: en befintlig eller ny person med e-postadressen, annars tjänstekontot
        $requester = null;
        $email     = trim((string) ($in['requester_email'] ?? ''));

        if ($email !== '') {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || Users::isServiceAccount($email)) {
                self::error(t('Ogiltigt värde i {name}.', ['name' => 'requester_email']), 422);
            }

            $requester = Users::findOrCreate($email, mb_substr(trim((string) ($in['requester_name'] ?? '')), 0, 255), 'email');

            if (!(int) $requester['is_active']) {
                self::error(t('Beställaren är inaktiverad.'), 422);
            }
        }

        $requesterId = $requester ? (int) $requester['id'] : $this->userId();

        try {
            $created = Tickets::create([
                'subject'      => mb_substr($subject, 0, 255),
                'body'         => mb_substr($body !== '' ? $body : $subject, 0, 60000),
                'requester_id' => $requesterId,
                'created_by'   => $this->userId(),
                'category_ids' => $categoryIds,
                'priority'     => $priority,
                'source'       => 'api',
                'ticket_type'  => $type,
            ]);
        } catch (InvalidArgumentException $e) {
            self::error($e->getMessage(), 422);
        }

        $ticketId = (int) $created['ticket_id'];

        if (!empty($in['external_ref'])) {
            DB::update('tickets', ['external_ref' => mb_substr((string) $in['external_ref'], 0, 190)], 'id = :id', ['id' => $ticketId]);
        }

        // Ärenden för en verklig person går via inkorgen (om den används), som i webben,
        // om inte anropet ber att hoppa över den
        if (!empty($in['skip_inbox'])) {
            Notifier::ticketCreated($ticketId, (int) $created['comment_id']);
        } else {
            Inbox::afterCreate($ticketId, (int) $created['comment_id'], $requester);
        }

        self::ok(self::ticketOut($this->loadTicket($ticketId)), [], 201);
    }

    private function updateTicket(int $id): never
    {
        $this->require('tickets.write');

        $ticket = $this->loadTicket($id);
        $in     = $this->input;
        $userId = $this->userId();

        if ($ticket['merged_into'] !== null) {
            self::error(t('Ärendet har slagits ihop med #{id}.', ['id' => (int) $ticket['merged_into']]), 409);
        }

        // Kontrollera allt först, så att inget ändras om något är fel
        if (array_key_exists('priority', $in) && !array_key_exists((string) $in['priority'], priority_labels())) {
            self::error(t('Ogiltigt värde i {name}.', ['name' => 'priority']), 422);
        }

        if (array_key_exists('assigned_to', $in) && $in['assigned_to'] !== null && $in['assigned_to'] !== '') {
            $isOperator = (bool) DB::value(
                "SELECT 1 FROM users WHERE id = ? AND role IN ('operator', 'admin') AND is_active = 1",
                [(int) $in['assigned_to']]
            );

            if (!$isOperator) {
                self::error(t('Ogiltigt värde i {name}.', ['name' => 'assigned_to']), 422);
            }
        }

        $status = array_key_exists('status', $in) ? (string) $in['status'] : null;

        if ($status !== null && !array_key_exists($status, status_labels())) {
            self::error(t('Ogiltigt värde i {name}.', ['name' => 'status']), 422);
        }

        $resolving = $status !== null && in_array($status, ['resolved', 'closed'], true) && $status !== $ticket['status'];

        if ($resolving) {
            if (!array_key_exists((string) ($in['resolution_code'] ?? ''), resolution_labels())) {
                self::error(t('Ange resolution_code: {codes}', ['codes' => implode(', ', array_keys(resolution_labels()))]), 422);
            }

            if (trim((string) ($in['resolution_text'] ?? '')) === '') {
                self::error(t('Fältet {name} saknas.', ['name' => 'resolution_text']), 422);
            }

            if (!Checklist::isComplete($id)) {
                self::error(Checklist::blockedMessage(Checklist::openCount($id)), 422);
            }
        }

        try {
            // Ett ärende i inkorgen tas emot när någon ändrar status eller handläggare
            // (eller ber om det med "accept"), så att beställaren får sin bekräftelse
            $accept = !empty($in['accept']) || $status !== null || array_key_exists('assigned_to', $in);

            if ($ticket['inbox_at'] !== null && $accept) {
                Inbox::accept($id, $userId);
            }

            if (array_key_exists('subject', $in)) {
                $subject = mb_substr(trim(preg_replace('/\s+/', ' ', (string) $in['subject'])), 0, 255);

                if ($subject === '') {
                    self::error(t('Fältet {name} saknas.', ['name' => 'subject']), 422);
                }

                Tickets::setField($id, 'subject', $subject, $userId);
            }

            if (array_key_exists('priority', $in)) {
                Tickets::setField($id, 'priority', (string) $in['priority'], $userId);
            }

            if (array_key_exists('category_ids', $in) && is_array($in['category_ids'])) {
                Tickets::setCategories($id, array_map('intval', $in['category_ids']), $userId);
            }

            if (array_key_exists('assigned_to', $in)) {
                $assignee = $in['assigned_to'] === null || $in['assigned_to'] === '' ? null : (int) $in['assigned_to'];

                if (Tickets::setField($id, 'assigned_to', $assignee, $userId) && $assignee) {
                    Notifier::assigned($id, $assignee, $userId);
                }
            }

            if ($resolving) {
                Tickets::resolve($id, $status, (string) $in['resolution_code'], (string) $in['resolution_text'], $userId, true);
                Notifier::resolved($id, $userId);
            } elseif ($status !== null && Tickets::setField($id, 'status', $status, $userId)) {
                Notifier::statusChanged($id, $status, $userId);
            }
        } catch (InvalidArgumentException $e) {
            self::error($e->getMessage(), 422);
        }

        self::ok(self::ticketOut($this->loadTicket($id)));
    }

    private function addComment(int $id): never
    {
        $this->require('tickets.write');

        $ticket   = $this->loadTicket($id);
        $body     = trim((string) ($this->input['body'] ?? ''));
        $internal = !empty($this->input['internal']);

        if ($body === '') {
            self::error(t('Fältet {name} saknas.', ['name' => 'body']), 422);
        }

        if ($internal && !ApiTokens::can($this->token, 'tickets.internal')) {
            self::error(t('Token saknar behörigheten {scope}.', ['scope' => 'tickets.internal']), 403);
        }

        if ($ticket['merged_into'] !== null) {
            self::error(t('Ärendet har slagits ihop med #{id}.', ['id' => (int) $ticket['merged_into']]), 409);
        }

        $commentId = Tickets::addComment($id, $this->userId(), mb_substr($body, 0, 60000), $internal, 'web');
        Notifier::commentAdded($id, $commentId);

        self::ok(['id' => $commentId, 'ticket_id' => $id], [], 201);
    }

    private function ticketTime(int $id): never
    {
        $this->requireMethod('GET');
        $this->require('time.read');
        $this->requireTimeModule();
        $this->loadTicket($id);

        self::ok(array_map([self::class, 'timeOut'], TimeEntries::forTicket($id)));
    }

    // ---------------------------------------------------------
    // Inkorg och statistik
    // ---------------------------------------------------------

    private function inbox(bool $countOnly): never
    {
        $this->requireMethod('GET');
        $this->require('inbox.read');

        if ($countOnly) {
            self::ok(['count' => Inbox::count(), 'enabled' => Inbox::enabled()]);
        }

        $items = array_map(function ($row) {
            $out                = self::ticketOut($row);
            $out['inbox_at']    = $row['inbox_at'];
            $out['description'] = $row['description'];

            return $out;
        }, Inbox::items());

        self::ok($items, ['total' => count($items), 'enabled' => Inbox::enabled()]);
    }

    private function stats(): never
    {
        $this->requireMethod('GET');
        $this->require('stats.read');

        $group = function (string $column): array {
            $rows = DB::all("SELECT {$column} AS k, COUNT(*) AS n FROM tickets GROUP BY {$column}");
            $out  = [];

            foreach ($rows as $row) {
                $out[(string) $row['k']] = (int) $row['n'];
            }

            return $out;
        };

        $now   = date('Y-m-d H:i:s');
        $today = date('Y-m-d 00:00:00');
        $week  = date('Y-m-d H:i:s', strtotime('-7 days'));

        $active = DB::one(
            "SELECT
                COUNT(*)                                       AS active,
                SUM(assigned_to IS NULL)                       AS unassigned,
                SUM(priority = 'urgent')                       AS urgent,
                SUM(sla_resolve_due IS NOT NULL AND sla_resolve_due < ?) AS sla_overdue
             FROM tickets
             WHERE status NOT IN ('resolved', 'closed') AND merged_into IS NULL",
            [$now]
        ) ?? [];

        self::ok([
            'by_status'         => $group('status'),
            'by_priority'       => $group('priority'),
            'by_type'           => $group('ticket_type'),
            'active'            => (int) ($active['active'] ?? 0),
            'active_unassigned' => (int) ($active['unassigned'] ?? 0),
            'active_urgent'     => (int) ($active['urgent'] ?? 0),
            'sla_overdue'       => (int) ($active['sla_overdue'] ?? 0),
            'inbox'             => Inbox::count(),
            'created_today'     => (int) DB::value('SELECT COUNT(*) FROM tickets WHERE created_at >= ?', [$today]),
            'created_7_days'    => (int) DB::value('SELECT COUNT(*) FROM tickets WHERE created_at >= ?', [$week]),
            'resolved_today'    => (int) DB::value('SELECT COUNT(*) FROM tickets WHERE resolved_at >= ?', [$today]),
            'resolved_7_days'   => (int) DB::value('SELECT COUNT(*) FROM tickets WHERE resolved_at >= ?', [$week]),
            'generated_at'      => $now,
        ]);
    }

    private function categories(): never
    {
        $this->requireMethod('GET');

        if (!ApiTokens::can($this->token, 'tickets.read') && !ApiTokens::can($this->token, 'tickets.write')) {
            self::error(t('Token saknar behörigheten {scope}.', ['scope' => 'tickets.read']), 403);
        }

        $rows = DB::all('SELECT id, name, is_active FROM categories ORDER BY sort_order, name');

        self::ok(array_map(fn ($c) => [
            'id'        => (int) $c['id'],
            'name'      => $c['name'],
            'is_active' => (bool) $c['is_active'],
        ], $rows));
    }

    // ---------------------------------------------------------
    // Användare
    // ---------------------------------------------------------

    private function listUsers(): never
    {
        $this->requireMethod('GET');
        $this->require('users.read');

        $where  = ["u.email NOT LIKE ?"];
        $params = ['%@' . Users::SERVICE_DOMAIN];

        $role = (string) ($_GET['role'] ?? '');

        if ($role !== '') {
            if (!in_array($role, ['user', 'manager', 'operator', 'admin'], true)) {
                self::error(t('Ogiltigt värde i {name}.', ['name' => 'role']), 422);
            }

            $where[]  = 'u.role = ?';
            $params[] = $role;
        }

        if (!isset($_GET['active']) || $_GET['active'] !== 'all') {
            $where[]  = 'u.is_active = ?';
            $params[] = isset($_GET['active']) && $_GET['active'] === '0' ? 0 : 1;
        }

        $q = trim((string) ($_GET['q'] ?? ''));

        if ($q !== '') {
            // E-posten är krypterad, så delsökning på adressen görs i PHP
            $like     = '%' . str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($q, 0, 200)) . '%';
            $where[]  = '(u.name LIKE ? OR ' . Users::idListSql('u.id', Users::idsWithEmailLike($q)) . ')';
            $params[] = $like;
        }

        $whereSql = ' WHERE ' . implode(' AND ', $where);

        [$page, $perPage, $offset] = self::paging();

        $total = (int) DB::value('SELECT COUNT(*) FROM users u' . $whereSql, $params);
        $rows  = DB::all("SELECT u.* FROM users u{$whereSql} ORDER BY u.name, u.id LIMIT {$perPage} OFFSET {$offset}", $params);

        self::ok(array_map([self::class, 'userOut'], $rows), [
            'page'     => $page,
            'per_page' => $perPage,
            'total'    => $total,
        ]);
    }

    private function showUser(int $id): never
    {
        $this->requireMethod('GET');
        $this->require('users.read');

        $user = Users::find($id);

        if (!$user || Users::isServiceAccount($user)) {
            self::error(t('Användaren hittades inte.'), 404);
        }

        self::ok(self::userOut($user));
    }

    private function operators(): never
    {
        $this->requireMethod('GET');

        if (!ApiTokens::can($this->token, 'users.read') && !ApiTokens::can($this->token, 'tickets.write')) {
            self::error(t('Token saknar behörigheten {scope}.', ['scope' => 'users.read']), 403);
        }

        self::ok(array_map(fn ($u) => [
            'id'   => (int) $u['id'],
            'name' => $u['name'],
            'role' => $u['role'],
        ], Users::operators()));
    }

    // ---------------------------------------------------------
    // Instruktioner, kalender och tid
    // ---------------------------------------------------------

    /**
     * Tjänstekontot är en vanlig användare utan grupper, så det ser
     * bara instruktioner som alla får läsa.
     */
    private function serviceUser(): array
    {
        $user = Users::find($this->userId());

        if (!$user) {
            self::error(t('Tjänstekontot saknas.'), 500);
        }

        return $user;
    }

    private function listKb(): never
    {
        $this->requireMethod('GET');
        $this->require('kb.read');

        $rows = Kb::search(
            $this->serviceUser(),
            mb_substr((string) ($_GET['q'] ?? ''), 0, 200),
            mb_substr((string) ($_GET['category'] ?? ''), 0, 100)
        );

        self::ok(array_map(fn ($a) => [
            'id'         => (int) $a['id'],
            'title'      => $a['title'],
            'category'   => $a['category'],
            'excerpt'    => Kb::excerpt((string) $a['body']),
            'updated_at' => $a['updated_at'],
            'url'        => url('kb_article.php', ['id' => (int) $a['id']]),
        ], $rows));
    }

    private function showKb(int $id): never
    {
        $this->requireMethod('GET');
        $this->require('kb.read');

        $article = Kb::find($id);

        if (!$article || !Kb::canRead($article, $this->serviceUser())) {
            self::error(t('Instruktionen hittades inte.'), 404);
        }

        self::ok([
            'id'         => (int) $article['id'],
            'title'      => $article['title'],
            'category'   => $article['category'],
            'body'       => $article['body'],
            'html'       => Kb::render((string) $article['body']),
            'created_at' => $article['created_at'],
            'updated_at' => $article['updated_at'],
            'url'        => url('kb_article.php', ['id' => (int) $article['id']]),
        ]);
    }

    private function calendar(): never
    {
        $this->requireMethod('GET');
        $this->require('calendar.read');

        $from = substr(self::dateParam('from') ?? date('Y-m-d 00:00:00'), 0, 10);
        $to   = substr(self::dateParam('to', true) ?? date('Y-m-d', strtotime('+90 days')), 0, 10);

        if ($to < $from || strtotime($to) - strtotime($from) > 366 * 86400 * 2) {
            self::error(t('Välj högst två år åt gången.'), 422);
        }

        self::ok(array_map(fn ($e) => [
            'id'          => (int) $e['id'],
            'title'       => $e['title'],
            'description' => $e['description'],
            'starts_at'   => $e['starts_at'],
            'ends_at'     => $e['ends_at'],
            'all_day'     => (bool) $e['all_day'],
        ], CalendarEvents::between($from, $to)), ['from' => $from, 'to' => $to]);
    }

    private function requireTimeModule(): void
    {
        if (!Modules::enabled('time')) {
            self::error(t('Tidrapportering är avstängd.'), 404);
        }
    }

    private static function timeOut(array $e): array
    {
        return [
            'id'              => (int) $e['id'],
            'ticket_id'       => (int) $e['ticket_id'],
            'user'            => $e['user_id'] !== null ? ['id' => (int) $e['user_id'], 'name' => $e['user_name'] ?? null] : null,
            'date'            => $e['work_date'],
            'minutes'         => (int) $e['minutes'],
            'note'            => $e['note'],
            'company'         => $e['company'],
            'invoiced_at'     => $e['invoiced_at'],
            'fortnox_invoice' => $e['fortnox_invoice'],
        ];
    }

    private function time(): never
    {
        $this->requireMethod('GET');
        $this->require('time.read');
        $this->requireTimeModule();

        $from = substr(self::dateParam('from') ?? date('Y-m-01 00:00:00'), 0, 10);
        $to   = substr(self::dateParam('to', true) ?? date('Y-m-d'), 0, 10);

        $where  = ['e.work_date BETWEEN ? AND ?'];
        $params = [$from, $to];

        if (!empty($_GET['user_id'])) {
            $where[]  = 'e.user_id = ?';
            $params[] = (int) $_GET['user_id'];
        }

        if (isset($_GET['invoiced']) && $_GET['invoiced'] !== '') {
            $where[] = $_GET['invoiced'] ? 'e.invoiced_at IS NOT NULL' : 'e.invoiced_at IS NULL';
        }

        $whereSql = ' WHERE ' . implode(' AND ', $where);

        [$page, $perPage, $offset] = self::paging();

        $total = (int) DB::value('SELECT COUNT(*) FROM time_entries e' . $whereSql, $params);
        $rows  = DB::all(
            "SELECT e.*, u.name AS user_name
             FROM time_entries e
             LEFT JOIN users u ON u.id = e.user_id
             {$whereSql}
             ORDER BY e.work_date, e.id
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        self::ok(array_map([self::class, 'timeOut'], $rows), [
            'from'     => $from,
            'to'       => $to,
            'page'     => $page,
            'per_page' => $perPage,
            'total'    => $total,
        ]);
    }
}
