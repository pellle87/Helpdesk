<?php
/**
 * Ärenden: skapa, lista, kommentera, uppdatera och deltagare.
 */

class Tickets
{
    public const PER_PAGE = 20;

    /**
     * Alla kategorinamn för ärendet t, kommaseparerade och sorterade.
     */
    public const CATEGORY_NAMES_SQL = "(SELECT GROUP_CONCAT(cx.name ORDER BY cx.name SEPARATOR ', ')
                                          FROM ticket_categories tcx
                                          JOIN categories cx ON cx.id = tcx.category_id
                                         WHERE tcx.ticket_id = t.id)";

    public static function find(int $id): ?array
    {
        return DB::one(
            'SELECT t.*,
                    r.name  AS requester_name,
                    r.email AS requester_email,
                    a.name  AS assignee_name,
                    c.name  AS category_name,
                    ' . self::CATEGORY_NAMES_SQL . ' AS category_names
             FROM tickets t
             JOIN users r           ON r.id = t.requester_id
             LEFT JOIN users a      ON a.id = t.assigned_to
             LEFT JOIN categories c ON c.id = t.category_id
             WHERE t.id = ?',
            [$id]
        );
    }

    /**
     * Får användaren se ärendet? Operatörer ser allt, övriga bara ärenden de deltar i.
     */
    // Beställningar som väntar på chefens godkännande syns inte för supporten
    public const NOT_PENDING_SQL = "(t.approval_status IS NULL OR t.approval_status <> 'pending')";

    public static function canView(array $ticket, array $user): bool
    {
        if (Auth::isOperator($user)) {
            return true;
        }

        if (self::isParticipant((int) $ticket['id'], (int) $user['id'])) {
            return true;
        }

        // Chefer: medarbetarnas ärenden (om gruppen tillåter) och beställningar att godkänna
        $requesterId = (int) $ticket['requester_id'];

        if (in_array($requesterId, Groups::employeesOf((int) $user['id'], 'managers_see_tickets'), true)) {
            return true;
        }

        return Approvals::canDecide($ticket, $user);
    }

    public static function isParticipant(int $ticketId, int $userId): bool
    {
        return (bool) DB::value(
            'SELECT 1 FROM ticket_users WHERE ticket_id = ? AND user_id = ?',
            [$ticketId, $userId]
        );
    }

    /**
     * Lista ärenden med filter. Returnerar ['rows' => [...], 'total' => n].
     *
     * Filter: status (active|all|new|open|...), view (mine|unassigned|all|my_requests),
     *         q (fritext), type (incident|order), page
     */
    public static function listFor(array $user, array $filters): array
    {
        $where  = [];
        $params = [];

        // Vanliga användare ser sina egna ärenden. Chefer även medarbetarnas
        // (om gruppen tillåter) och beställningar som väntar på deras godkännande.
        if (!Auth::isOperator($user)) {
            $own       = ['t.id IN (SELECT ticket_id FROM ticket_users WHERE user_id = ?)'];
            $params[]  = $user['id'];
            $employees = Groups::employeesOf((int) $user['id'], 'managers_see_tickets');
            $approvees = Groups::employeesOf((int) $user['id'], 'order_approval');

            if ($employees) {
                $own[]  = 't.requester_id IN (' . implode(',', array_fill(0, count($employees), '?')) . ')';
                $params = array_merge($params, $employees);
            }

            if ($approvees) {
                $own[]  = "(t.approval_status = 'pending' AND t.requester_id IN (" . implode(',', array_fill(0, count($approvees), '?')) . '))';
                $params = array_merge($params, $approvees);
            }

            $where[] = '(' . implode(' OR ', $own) . ')';

            if (($filters['view'] ?? '') === 'own') {
                $where[]  = 't.requester_id = ?';
                $params[] = $user['id'];
            }

            if (($filters['view'] ?? '') === 'team') {
                $where[]  = 't.requester_id <> ?';
                $params[] = $user['id'];
            }
        } else {
            // Ärenden i inkorgen visas i inkorgen, och beställningar som väntar
            // på godkännande visas inte alls, i ärendelistan
            $where[] = 't.inbox_at IS NULL';

            // En operatör som också är chef ser beställningar som väntar på hens godkännande
            $approvees = Groups::employeesOf((int) $user['id'], 'order_approval');

            if (($filters['view'] ?? '') === 'approvals') {
                $where[]   = "t.approval_status = 'pending'";
                $approvees = $approvees ?: [0];
                $where[]   = 't.requester_id IN (' . implode(',', array_fill(0, count($approvees), '?')) . ')';
                $params    = array_merge($params, $approvees);
            } elseif ($approvees) {
                $where[] = '(' . self::NOT_PENDING_SQL . ' OR t.requester_id IN (' . implode(',', array_fill(0, count($approvees), '?')) . '))';
                $params  = array_merge($params, $approvees);
            } else {
                $where[] = self::NOT_PENDING_SQL;
            }

            switch ($filters['view'] ?? 'all') {
                case 'mine':
                    $where[]  = 't.assigned_to = ?';
                    $params[] = $user['id'];
                    break;
                case 'unassigned':
                    $where[] = 't.assigned_to IS NULL';
                    break;
                case 'my_requests':
                    $where[]  = 't.id IN (SELECT ticket_id FROM ticket_users WHERE user_id = ?)';
                    $params[] = $user['id'];
                    break;
            }
        }

        $status = $filters['status'] ?? 'active';

        if ($status === 'active') {
            $where[] = "t.status NOT IN ('resolved', 'closed')";
        } elseif ($status === 'done') {
            $where[] = "t.status IN ('resolved', 'closed')";
        } elseif (array_key_exists($status, status_labels())) {
            $where[]  = 't.status = ?';
            $params[] = $status;
        }

        $resolution = $filters['resolution'] ?? '';

        if (array_key_exists($resolution, resolution_labels())) {
            $where[]  = 't.resolution_code = ?';
            $params[] = $resolution;
        }

        $type = $filters['type'] ?? '';

        if (array_key_exists($type, type_labels())) {
            $where[]  = 't.ticket_type = ?';
            $params[] = $type;
        }

        $q = trim($filters['q'] ?? '');

        if ($q !== '') {
            if (preg_match('/^#?(\d+)$/', $q, $m)) {
                $where[]  = 't.id = ?';
                $params[] = (int) $m[1];
            } else {
                $like     = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
                // Rapportörens e-post är krypterad, så delsökning på adressen görs i PHP
                $where[]  = '(t.subject LIKE ? OR r.name LIKE ? OR ' . Users::idListSql('r.id', Users::idsWithEmailLike($q)) . '
                              OR t.id IN (SELECT ticket_id FROM comments WHERE body LIKE ?))';
                array_push($params, $like, $like, $like);
            }
        }

        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $orderBy = self::orderBy($filters['sort'] ?? '', $filters['dir'] ?? '', $status === 'done');

        $total = (int) DB::value(
            "SELECT COUNT(*) FROM tickets t JOIN users r ON r.id = t.requester_id {$whereSql}",
            $params
        );

        $page   = max(1, (int) ($filters['page'] ?? 1));
        $perPage = (int) ($filters['per_page'] ?? self::PER_PAGE);
        $perPage = $perPage > 0 ? min($perPage, 500) : self::PER_PAGE;
        $offset  = ($page - 1) * $perPage;

        $rows = DB::all(
            "SELECT t.*,
                    r.name AS requester_name,
                    a.name AS assignee_name,
                    c.name AS category_name,
                    " . self::CATEGORY_NAMES_SQL . " AS category_names,
                    (SELECT COUNT(*) FROM comments cm WHERE cm.ticket_id = t.id) AS comment_count
             FROM tickets t
             JOIN users r           ON r.id = t.requester_id
             LEFT JOIN users a      ON a.id = t.assigned_to
             LEFT JOIN categories c ON c.id = t.category_id
             {$whereSql}
             ORDER BY {$orderBy}
             LIMIT " . $perPage . " OFFSET " . $offset,
            $params
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Kolumner som ärendelistan kan sorteras på. Nyckeln kommer från
     * adressen och värdet är SQL, så bara de här värdena kan användas.
     */
    public const SORT_COLUMNS = [
        'id'        => 't.id',
        'subject'   => 't.subject',
        'status'    => "FIELD(t.status, 'new', 'open', 'pending', 'resolved', 'closed')",
        'priority'  => "FIELD(t.priority, 'low', 'normal', 'high', 'urgent')",
        'requester' => 'r.name',
        'assignee'  => "COALESCE(a.name, '')",
        'category'  => 'COALESCE(' . self::CATEGORY_NAMES_SQL . ", '')",
        'created'   => 't.created_at',
        'updated'   => 't.last_activity_at',
        'done'      => 'COALESCE(t.resolved_at, t.closed_at, t.last_activity_at)',
        // Närmaste deadline först: första svar om det inte kommit, annars lösning. Klara sist.
        'sla'       => "CASE WHEN t.status IN ('resolved', 'closed') THEN 1 ELSE 0 END ASC,
                        COALESCE(CASE WHEN t.first_response_at IS NULL THEN t.sla_first_due END, t.sla_resolve_due, '9999-12-31')",
    ];

    private static function orderBy(string $sort, string $dir, bool $done): string
    {
        if (!isset(self::SORT_COLUMNS[$sort])) {
            // Standard: avklarade på när de blev klara, övriga på prioritet och aktivitet
            return $done
                ? 'COALESCE(t.resolved_at, t.closed_at, t.last_activity_at) DESC'
                : "FIELD(t.priority, 'urgent', 'high', 'normal', 'low'), t.last_activity_at DESC";
        }

        $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';

        return self::SORT_COLUMNS[$sort] . ' ' . $direction . ', t.id DESC';
    }

    /**
     * Räknare till startsidan för operatörer.
     */
    public static function counters(array $user): array
    {
        return DB::one(
            "SELECT
                SUM(status = 'new')                                        AS new_count,
                SUM(status NOT IN ('resolved', 'closed') AND assigned_to IS NULL) AS unassigned_count,
                SUM(status NOT IN ('resolved', 'closed') AND assigned_to = ?)     AS mine_count,
                SUM(status = 'pending')                                    AS pending_count
             FROM tickets t
             WHERE t.inbox_at IS NULL AND " . self::NOT_PENDING_SQL,
            [$user['id']]
        ) ?? [];
    }

    /**
     * Skapa ett ärende. Returnerar ['ticket_id' => x, 'comment_id' => y].
     *
     * $data: subject, body, requester_id, created_by, category_id, priority, source, ticket_type
     */
    public static function create(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $ticketId = DB::insert('tickets', [
                'subject'      => mb_substr(trim($data['subject']), 0, 255),
                'status'       => 'new',
                'priority'     => $data['priority'] ?? 'normal',
                'category_id'  => ($data['category_id'] ?? null) ?: null,
                'requester_id' => $data['requester_id'],
                'ticket_type'  => $data['ticket_type'] ?? 'incident',
                'source'       => $data['source'] ?? 'web',
            ]);

            DB::insert('ticket_users', [
                'ticket_id' => $ticketId,
                'user_id'   => $data['requester_id'],
                'added_by'  => $data['created_by'] ?? null,
            ]);

            $commentId = DB::insert('comments', [
                'ticket_id' => $ticketId,
                'user_id'   => $data['created_by'] ?? $data['requester_id'],
                'body'      => $data['body'],
                'body_html' => $data['body_html'] ?? null,
                'source'    => ($data['source'] ?? 'web') === 'email' ? 'email' : 'web',
            ]);

            self::attachInlineImages($ticketId, $commentId, (int) ($data['created_by'] ?? $data['requester_id']), $data['body_html'] ?? null);

            self::logEvent($ticketId, $data['created_by'] ?? $data['requester_id'], 'created', null, $data['source'] ?? 'web');

            // Kategorier: category_ids (flera) eller category_id (en)
            $categoryIds = $data['category_ids'] ?? (!empty($data['category_id']) ? [$data['category_id']] : []);

            foreach (self::validCategoryIds($categoryIds) as $categoryId) {
                DB::insert('ticket_categories', ['ticket_id' => $ticketId, 'category_id' => $categoryId]);
            }

            if ($categoryIds && empty($data['category_id'])) {
                $first = self::validCategoryIds($categoryIds)[0] ?? null;
                DB::update('tickets', ['category_id' => $first], 'id = :id', ['id' => $ticketId]);
            }

            Sla::refresh($ticketId);

            return ['ticket_id' => $ticketId, 'comment_id' => $commentId];
        });
    }

    /**
     * Lägg till en kommentar och justera status automatiskt:
     *  - användare svarar på väntande/löst ärende  => Pågående
     *  - operatör svarar publikt på nytt ärende     => Pågående
     */
    public static function addComment(int $ticketId, ?int $userId, string $body, bool $internal = false, string $source = 'web', ?string $bodyHtml = null): int
    {
        $ticket = self::find($ticketId);
        $author = $userId ? Users::find($userId) : null;

        $commentId = DB::insert('comments', [
            'ticket_id'   => $ticketId,
            'user_id'     => $userId,
            'body'        => $body,
            'body_html'   => $bodyHtml,
            'is_internal' => $internal ? 1 : 0,
            'source'      => $source,
        ]);

        if ($userId) {
            self::attachInlineImages($ticketId, $commentId, $userId, $bodyHtml);
        }

        DB::update('tickets', ['last_activity_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $ticketId]);

        if (!$internal && $ticket) {
            $isOperator = $author && Auth::isOperator($author);

            // Första publika svaret från en operatör (inte rapportören själv) räknas för svarstiden
            if ($isOperator && (int) $userId !== (int) $ticket['requester_id']) {
                Sla::markResponded($ticketId);
            }

            if (!$isOperator && in_array($ticket['status'], ['pending', 'resolved'], true)) {
                self::setField($ticketId, 'status', 'open', $userId);
            } elseif ($isOperator && $ticket['status'] === 'new') {
                self::setField($ticketId, 'status', 'open', $userId);
            }
        }

        return $commentId;
    }

    /**
     * Ärendets beskrivning (den första kommentaren).
     */
    public static function description(int $ticketId): ?array
    {
        return DB::one('SELECT * FROM comments WHERE ticket_id = ? AND merged_from IS NULL ORDER BY id LIMIT 1', [$ticketId]);
    }

    /**
     * Den som skapade ärendet får redigera det tills någon har svarat eller kommenterat.
     */
    public static function canEdit(array $ticket, array $user): bool
    {
        $description = self::description((int) $ticket['id']);

        if (!$description || (int) $description['user_id'] !== (int) $user['id']) {
            return false;
        }

        $comments = (int) DB::value('SELECT COUNT(*) FROM comments WHERE ticket_id = ?', [(int) $ticket['id']]);

        return $comments === 1;
    }

    /**
     * Spara ändrat ämne och beskrivning.
     */
    public static function editDescription(int $ticketId, int $userId, string $subject, string $body, ?string $bodyHtml): void
    {
        $description = self::description($ticketId);

        if (!$description) {
            return;
        }

        DB::transaction(function () use ($ticketId, $userId, $subject, $body, $bodyHtml, $description) {
            self::setField($ticketId, 'subject', mb_substr(trim($subject), 0, 255), $userId);

            $changed = $body !== (string) $description['body']
                || (string) $bodyHtml !== (string) $description['body_html'];

            if (!$changed) {
                return;
            }

            DB::update('comments', [
                'body'      => $body,
                'body_html' => $bodyHtml,
                'edited_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => (int) $description['id']]);

            self::attachInlineImages($ticketId, (int) $description['id'], $userId, $bodyHtml);
            self::logEvent($ticketId, $userId, 'edited', null, null);

            DB::update('tickets', ['last_activity_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $ticketId]);
        });
    }

    /**
     * Får användaren redigera kommentaren? Bara egna kommentarer.
     * Beskrivningen (första kommentaren) redigeras via Redigera ärende.
     * Användare kan inte redigera i stängda ärenden.
     */
    public static function canEditComment(array $ticket, array $comment, array $user): bool
    {
        if ((int) $comment['user_id'] !== (int) $user['id'] || (int) $comment['ticket_id'] !== (int) $ticket['id']) {
            return false;
        }

        $description = self::description((int) $ticket['id']);

        if ($description && (int) $description['id'] === (int) $comment['id']) {
            return false;
        }

        return $ticket['status'] !== 'closed' || Auth::isOperator($user);
    }

    /**
     * Spara en redigerad kommentar. Returnerar id:n för nya @-taggningar.
     */
    public static function editComment(array $comment, int $userId, string $body, ?string $bodyHtml, array $mentionIds): array
    {
        $commentId = (int) $comment['id'];
        $ticketId  = (int) $comment['ticket_id'];

        if ($body === (string) $comment['body'] && (string) $bodyHtml === (string) $comment['body_html']) {
            return [];
        }

        DB::update('comments', [
            'body'      => $body,
            'body_html' => $bodyHtml,
            'edited_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', ['id' => $commentId]);

        self::attachInlineImages($ticketId, $commentId, $userId, $bodyHtml);

        // Bara personer som inte redan var taggade i kommentaren meddelas
        $already    = array_map('intval', array_column(
            DB::all('SELECT user_id FROM comment_mentions WHERE comment_id = ?', [$commentId]),
            'user_id'
        ));
        $mentionIds = array_values(array_diff(array_map('intval', $mentionIds), $already));

        return Mentions::process($ticketId, $commentId, $body, $mentionIds, (bool) $comment['is_internal'], $userId);
    }

    /**
     * Koppla inklistrade bilder till kommentaren och ta bort bilder ur texten
     * som inte hör dit (t.ex. ett id från ett annat ärende).
     */
    private static function attachInlineImages(int $ticketId, int $commentId, int $userId, ?string $bodyHtml): void
    {
        if ($bodyHtml === null || !str_contains($bodyHtml, 'data-attachment')) {
            return;
        }

        Attachments::claimInline(RichText::imageIds($bodyHtml), $userId, $ticketId, $commentId);

        $own = array_map('intval', array_column(
            DB::all('SELECT id FROM attachments WHERE comment_id = ?', [$commentId]),
            'id'
        ));

        DB::update('comments', ['body_html' => RichText::sanitize($bodyHtml, $own)], 'id = :id', ['id' => $commentId]);
    }

    /**
     * Ändra ett fält på ärendet och logga händelsen. Returnerar true om något ändrades.
     */
    public static function setField(int $ticketId, string $field, mixed $value, ?int $userId): bool
    {
        $allowed = ['status', 'priority', 'category_id', 'assigned_to', 'subject'];

        if (!in_array($field, $allowed, true)) {
            throw new InvalidArgumentException(t('Fältet kan inte ändras: ') . $field);
        }

        // En enda kategori är samma sak som att sätta listan till den kategorin
        if ($field === 'category_id') {
            return self::setCategories($ticketId, $value === '' || $value === null ? [] : [(int) $value], $userId);
        }

        $ticket = DB::one('SELECT * FROM tickets WHERE id = ?', [$ticketId]);

        if (!$ticket) {
            return false;
        }

        $value = ($value === '' || $value === null) ? null : $value;

        if ((string) $ticket[$field] === (string) $value) {
            return false;
        }

        $update = [$field => $value, 'last_activity_at' => date('Y-m-d H:i:s')];

        if ($field === 'status') {
            if ($value === 'resolved') {
                $update['resolved_at'] = date('Y-m-d H:i:s');
            }
            if ($value === 'closed') {
                $update['closed_at'] = date('Y-m-d H:i:s');
            }
            if (in_array($value, ['new', 'open', 'pending'], true)) {
                $update['resolved_at']     = null;
                $update['closed_at']       = null;
                $update['resolution_code'] = null;
                $update['resolution_text'] = null;
            }

            // Väntar på svar: påminnelserna räknas från nu. Annan status nollställer.
            $update['pending_since']     = $value === 'pending' ? date('Y-m-d H:i:s') : null;
            $update['pending_reminders'] = 0;
        }

        DB::update('tickets', $update, 'id = :id', ['id' => $ticketId]);

        // Svarstider: ny prioritet ger nya mål. Tiden som ärendet väntade på
        // användaren eller låg som löst läggs till lösningsmålet när det öppnas igen.
        if ($field === 'priority') {
            Sla::refresh($ticketId);
        } elseif ($field === 'status' && $value !== 'closed') {
            if ($ticket['status'] === 'pending' && $value !== 'pending') {
                Sla::resume($ticketId, $ticket['pending_since']);
            } elseif ($ticket['status'] === 'resolved' && $value !== 'resolved') {
                Sla::resume($ticketId, $ticket['resolved_at']);
            }
        }

        self::logEvent(
            $ticketId,
            $userId,
            $field,
            self::displayValue($field, $ticket[$field]),
            self::displayValue($field, $value)
        );

        // Ett nytt ärende som får en handläggare är påbörjat
        if ($field === 'assigned_to' && $value !== null && $ticket['status'] === 'new') {
            self::setField($ticketId, 'status', 'open', $userId);
        }

        return true;
    }

    /**
     * Ärendets kategorier: [['id' => 1, 'name' => 'Nätverk'], ...]
     */
    public static function categories(int $ticketId): array
    {
        return DB::all(
            'SELECT c.id, c.name
             FROM ticket_categories tc
             JOIN categories c ON c.id = tc.category_id
             WHERE tc.ticket_id = ?
             ORDER BY c.name',
            [$ticketId]
        );
    }

    /**
     * Sätt ärendets kategorier. Den första blir huvudkategori (tickets.category_id).
     * Returnerar true om något ändrades.
     */
    public static function setCategories(int $ticketId, array $categoryIds, ?int $userId): bool
    {
        $ids = self::validCategoryIds($categoryIds);
        $old = array_map('intval', array_column(self::categories($ticketId), 'id'));

        $sortedOld = $old;
        $sortedNew = $ids;
        sort($sortedOld);
        sort($sortedNew);

        if ($sortedOld === $sortedNew) {
            return false;
        }

        $oldNames = self::categoryNames($old);

        DB::transaction(function () use ($ticketId, $ids) {
            DB::query('DELETE FROM ticket_categories WHERE ticket_id = ?', [$ticketId]);

            foreach ($ids as $categoryId) {
                DB::insert('ticket_categories', ['ticket_id' => $ticketId, 'category_id' => $categoryId]);
            }

            DB::update('tickets', [
                'category_id'      => $ids[0] ?? null,
                'last_activity_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $ticketId]);
        });

        self::logEvent($ticketId, $userId, 'categories', $oldNames, self::categoryNames($ids));

        return true;
    }

    /**
     * Behåll bara id:n för kategorier som finns, i angiven ordning och utan dubbletter.
     *
     * @return int[]
     */
    private static function validCategoryIds(array $categoryIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $categoryIds), fn ($id) => $id > 0)));

        if (!$ids) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $existing     = array_map('intval', array_column(
            DB::all("SELECT id FROM categories WHERE id IN ({$placeholders})", $ids),
            'id'
        ));

        return array_values(array_filter($ids, fn ($id) => in_array($id, $existing, true)));
    }

    private static function categoryNames(array $ids): ?string
    {
        if (!$ids) {
            return null;
        }

        $names = array_column(DB::all(
            'SELECT name FROM categories WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY name',
            array_values($ids)
        ), 'name');

        return mb_substr(implode(', ', $names), 0, 255);
    }

    /**
     * Läsbar text för ett fältvärde i händelseloggen.
     */
    private static function displayValue(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // Etiketter sparas på svenska och översätts när tidslinjen visas
        return match ($field) {
            'status'      => I18n::with('sv', fn () => status_label((string) $value)),
            'priority'    => I18n::with('sv', fn () => priority_label((string) $value)),
            'assigned_to' => DB::value('SELECT name FROM users WHERE id = ?', [$value]),
            'category_id' => DB::value('SELECT name FROM categories WHERE id = ?', [$value]),
            default       => (string) $value,
        };
    }

    public static function logEvent(int $ticketId, ?int $userId, string $type, ?string $old, ?string $new): void
    {
        DB::insert('ticket_events', [
            'ticket_id'  => $ticketId,
            'user_id'    => $userId,
            'event_type' => $type,
            'old_value'  => $old !== null ? mb_substr($old, 0, 255) : null,
            'new_value'  => $new !== null ? mb_substr($new, 0, 255) : null,
        ]);
    }

    // ---------------------------------------------------------
    // Lösning och stängning
    // ---------------------------------------------------------

    /**
     * Markera ett ärende som löst eller stängt med orsak och lösning.
     * Lösningen läggs in som publik kommentar om $addComment är sant
     * (inte när svaret i kommentarsfältet redan är lösningen).
     */
    public static function resolve(int $ticketId, string $status, string $code, string $text, ?int $userId, bool $addComment = true): void
    {
        if (!in_array($status, ['resolved', 'closed'], true)) {
            throw new InvalidArgumentException(t('Ogiltig status.'));
        }

        if (!array_key_exists($code, resolution_labels())) {
            throw new InvalidArgumentException(t('Välj en orsak.'));
        }

        $text = trim($text);

        if ($text === '') {
            throw new InvalidArgumentException(t('Beskriv lösningen.'));
        }

        Checklist::assertComplete($ticketId);

        DB::transaction(function () use ($ticketId, $status, $code, $text, $userId, $addComment) {
            if ($addComment) {
                DB::insert('comments', [
                    'ticket_id' => $ticketId,
                    'user_id'   => $userId,
                    'body'      => 'Lösning (' . resolution_label($code) . "):\n" . $text,
                ]);
            }

            self::setField($ticketId, 'status', $status, $userId);

            Sla::markResponded($ticketId);

            DB::update('tickets', [
                'resolution_code'  => $code,
                'resolution_text'  => mb_substr($text, 0, 10000),
                'last_activity_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', ['id' => $ticketId]);

            self::logEvent($ticketId, $userId, 'resolution', null, I18n::with('sv', fn () => resolution_label($code)));
        });
    }

    /**
     * Stäng lösta ärenden som inte fått svar på X dagar. Körs av cron.
     * Returnerar antal stängda ärenden.
     */
    public static function autoClose(): int
    {
        $days = self::autoCloseDays();

        if ($days <= 0) {
            return 0;
        }

        $ids = DB::all(
            "SELECT id FROM tickets WHERE status = 'resolved' AND resolved_at IS NOT NULL AND resolved_at < ?",
            [date('Y-m-d H:i:s', time() - $days * 86400)]
        );

        foreach ($ids as $row) {
            // Lösningen ligger kvar, bara statusen ändras
            $ticket = DB::one('SELECT resolution_code, resolution_text FROM tickets WHERE id = ?', [$row['id']]);

            self::setField((int) $row['id'], 'status', 'closed', null);

            DB::update('tickets', [
                'resolution_code' => $ticket['resolution_code'],
                'resolution_text' => $ticket['resolution_text'],
            ], 'id = :id', ['id' => $row['id']]);

            self::logEvent((int) $row['id'], null, 'auto_closed', null, (string) $days);
        }

        return count($ids);
    }

    // ---------------------------------------------------------
    // Väntar på svar: påminnelser och stängning
    // ---------------------------------------------------------

    /**
     * Ska ett svar från en operatör sätta ärendet till Väntar på svar?
     */
    public static function pendingOnReply(): bool
    {
        return DB::getSetting('tickets_pending_on_reply') !== '0';
    }

    /**
     * Antal dagliga påminnelser innan ärendet stängs (0 = inga påminnelser, stängs inte).
     */
    public static function pendingReminderDays(): int
    {
        $value = DB::getSetting('tickets_pending_reminder_days');

        return $value === null || $value === '' ? 3 : max(0, min(14, (int) $value));
    }

    /**
     * Skicka dagens påminnelser och stäng ärenden som väntat för länge.
     * Körs av cron en gång per dag, första körningen från kl. 08:00.
     *
     * @return array{reminded:int, closed:int}
     */
    public static function processPending(?int $now = null): array
    {
        $now    = $now ?? time();
        $result = ['reminded' => 0, 'closed' => 0];
        $days   = self::pendingReminderDays();
        $today  = date('Y-m-d', $now);

        if ($days === 0 || date('H:i', $now) < '08:00' || DB::getSetting('tickets_pending_run') === $today) {
            return $result;
        }

        // Markera dagen först, så att ett fel längre ned inte ger påminnelser varje minut
        DB::setSetting('tickets_pending_run', $today);

        // Ärenden som började vänta i dag får sin första påminnelse i morgon
        $tickets = DB::all(
            "SELECT id, pending_reminders FROM tickets
             WHERE status = 'pending' AND merged_into IS NULL AND pending_since IS NOT NULL AND pending_since < ?",
            [$today . ' 00:00:00']
        );

        foreach ($tickets as $ticket) {
            $ticketId = (int) $ticket['id'];
            $sent     = (int) $ticket['pending_reminders'];

            if ($sent < $days) {
                DB::update('tickets', ['pending_reminders' => $sent + 1], 'id = :id', ['id' => $ticketId]);
                self::logEvent($ticketId, null, 'pending_reminder', null, (string) ($sent + 1));
                Notifier::pendingReminder($ticketId, $sent + 1 === $days);
                $result['reminded']++;
                continue;
            }

            self::closeUnanswered($ticketId, $days);
            Notifier::resolved($ticketId, null);
            $result['closed']++;
        }

        return $result;
    }

    /**
     * Stäng ett ärende som inte fått svar efter alla påminnelser.
     * Checklistan kontrolleras inte, eftersom ingen kan göra klart den åt användaren.
     */
    private static function closeUnanswered(int $ticketId, int $days): void
    {
        $text = I18n::with('sv', fn () => t('Stängdes automatiskt efter {days} påminnelser utan svar.', ['days' => $days]));

        self::setField($ticketId, 'status', 'closed', null);

        DB::update('tickets', [
            'resolution_code' => 'no_response',
            'resolution_text' => $text,
        ], 'id = :id', ['id' => $ticketId]);

        self::logEvent($ticketId, null, 'pending_closed', null, (string) $days);
    }

    public static function autoCloseDays(): int
    {
        $value = DB::getSetting('tickets_auto_close_days');

        return $value === null ? 7 : max(0, (int) $value);
    }

    // ---------------------------------------------------------
    // Slå ihop ärenden
    // ---------------------------------------------------------

    /**
     * Slå ihop ärendet $sourceId med $targetId.
     *
     * Kommentarer, bilagor, checklista, planerade tider, deltagare och kategorier flyttas
     * till målet. Det gamla ärendet stängs som dubblett och pekar på målet, så att länkar
     * och mailsvar hamnar rätt.
     */
    public static function merge(int $sourceId, int $targetId, int $userId): void
    {
        $source = DB::one('SELECT * FROM tickets WHERE id = ?', [$sourceId]);
        $target = DB::one('SELECT * FROM tickets WHERE id = ?', [$targetId]);

        if (!$source || !$target) {
            throw new InvalidArgumentException(t('Ärendet finns inte.'));
        }

        if ($sourceId === $targetId) {
            throw new InvalidArgumentException(t('Välj ett annat ärende än det här.'));
        }

        if ($source['merged_into'] !== null) {
            throw new InvalidArgumentException(t('Ärendet är redan sammanslaget med #{id}.', ['id' => (int) $source['merged_into']]));
        }

        if ($target['merged_into'] !== null) {
            throw new InvalidArgumentException(t('Ärende #{id} är redan sammanslaget med #{other}. Välj det ärendet i stället.', [
                'id'    => $targetId,
                'other' => (int) $target['merged_into'],
            ]));
        }

        if ($source['ticket_type'] === 'order') {
            throw new InvalidArgumentException(t('Beställningar kan inte slås ihop med andra ärenden.'));
        }

        DB::transaction(function () use ($source, $target, $sourceId, $targetId, $userId) {
            $now = date('Y-m-d H:i:s');

            // Kommentarerna märks med varifrån de kommer, så att målets beskrivning förblir dess egen
            DB::query('UPDATE comments SET merged_from = ?, ticket_id = ? WHERE ticket_id = ?', [$sourceId, $targetId, $sourceId]);

            foreach (['attachments', 'ticket_checklist', 'ticket_schedules', 'notifications', 'todo_items', 'time_entries'] as $table) {
                DB::query("UPDATE {$table} SET ticket_id = ? WHERE ticket_id = ?", [$targetId, $sourceId]);
            }

            // Beställaren och deltagarna i det gamla ärendet blir deltagare i målet
            $userIds = array_map('intval', array_column(
                DB::all('SELECT user_id FROM ticket_users WHERE ticket_id = ?', [$sourceId]),
                'user_id'
            ));
            $userIds[] = (int) $source['requester_id'];

            foreach (array_unique($userIds) as $participantId) {
                if ($participantId !== (int) $target['requester_id']) {
                    self::addParticipant($targetId, $participantId, $userId);
                }
            }

            // Kategorierna läggs ihop
            $categoryIds = array_unique(array_merge(
                array_column(self::categories($targetId), 'id'),
                array_column(self::categories($sourceId), 'id')
            ));

            if ($categoryIds) {
                self::setCategories($targetId, array_map('intval', $categoryIds), $userId);
            }

            DB::update('tickets', [
                'merged_into'      => $targetId,
                'status'           => 'closed',
                'closed_at'        => $now,
                'resolution_code'  => 'duplicate',
                'resolution_text'  => I18n::with('sv', fn () => t('Sammanslaget med ärende #{id}.', ['id' => $targetId])),
                'inbox_at'         => null,
                'last_activity_at' => $now,
            ], 'id = :id', ['id' => $sourceId]);

            DB::update('tickets', ['last_activity_at' => $now], 'id = :id', ['id' => $targetId]);

            self::logEvent($sourceId, $userId, 'merged_into', null, '#' . $targetId);
            self::logEvent($targetId, $userId, 'merged_from', null, '#' . $sourceId . ' ' . mb_substr((string) $source['subject'], 0, 200));
        });

        Notifier::merged($sourceId, $targetId, $userId);
    }

    /**
     * Ärendet som ett nummer leder till, efter eventuella sammanslagningar.
     */
    public static function resolveMerged(int $ticketId): int
    {
        // Högst tio steg, ifall något pekar i en ring
        for ($i = 0; $i < 10; $i++) {
            $next = DB::value('SELECT merged_into FROM tickets WHERE id = ?', [$ticketId]);

            if (!$next) {
                break;
            }

            $ticketId = (int) $next;
        }

        return $ticketId;
    }

    // ---------------------------------------------------------
    // Deltagare
    // ---------------------------------------------------------

    public static function participants(int $ticketId): array
    {
        return DB::all(
            'SELECT u.id, u.name, u.email, u.role, tu.created_at
             FROM ticket_users tu
             JOIN users u ON u.id = tu.user_id
             WHERE tu.ticket_id = ?
             ORDER BY tu.created_at',
            [$ticketId]
        );
    }

    public static function addParticipant(int $ticketId, int $userId, ?int $addedBy): bool
    {
        if (self::isParticipant($ticketId, $userId)) {
            return false;
        }

        DB::insert('ticket_users', [
            'ticket_id' => $ticketId,
            'user_id'   => $userId,
            'added_by'  => $addedBy,
        ]);

        $name = DB::value('SELECT name FROM users WHERE id = ?', [$userId]);
        self::logEvent($ticketId, $addedBy, 'participant_added', null, $name);

        return true;
    }

    public static function removeParticipant(int $ticketId, int $userId, ?int $removedBy): bool
    {
        $ticket = DB::one('SELECT requester_id FROM tickets WHERE id = ?', [$ticketId]);

        // Beställaren kan inte tas bort
        if (!$ticket || (int) $ticket['requester_id'] === $userId) {
            return false;
        }

        $name = DB::value('SELECT name FROM users WHERE id = ?', [$userId]);

        DB::query('DELETE FROM ticket_users WHERE ticket_id = ? AND user_id = ?', [$ticketId, $userId]);
        self::logEvent($ticketId, $removedBy, 'participant_removed', $name, null);

        return true;
    }

    // ---------------------------------------------------------
    // Tidslinje (kommentarer + händelser)
    // ---------------------------------------------------------

    public static function comments(int $ticketId, bool $includeInternal): array
    {
        $sql = 'SELECT c.*, u.name AS author_name, u.role AS author_role
                FROM comments c
                LEFT JOIN users u ON u.id = c.user_id
                WHERE c.ticket_id = ?';

        if (!$includeInternal) {
            $sql .= ' AND c.is_internal = 0';
        }

        return DB::all($sql . ' ORDER BY c.created_at, c.id', [$ticketId]);
    }

    public static function events(int $ticketId): array
    {
        return DB::all(
            "SELECT e.*, u.name AS user_name
             FROM ticket_events e
             LEFT JOIN users u ON u.id = e.user_id
             WHERE e.ticket_id = ? AND e.event_type <> 'created'
             ORDER BY e.created_at, e.id",
            [$ticketId]
        );
    }

    /**
     * Kommentarer och händelser sorterade efter tid.
     */
    public static function timeline(int $ticketId, bool $includeInternal): array
    {
        $items = [];

        foreach (self::comments($ticketId, $includeInternal) as $comment) {
            $items[] = ['kind' => 'comment', 'at' => $comment['created_at'], 'data' => $comment];
        }

        foreach (self::events($ticketId) as $event) {
            $items[] = ['kind' => 'event', 'at' => $event['created_at'], 'data' => $event];
        }

        usort($items, function ($a, $b) {
            return [$a['at'], $a['kind'] === 'event' ? 1 : 0] <=> [$b['at'], $b['kind'] === 'event' ? 1 : 0];
        });

        return $items;
    }

    /**
     * Text som beskriver en händelse i tidslinjen.
     */
    public static function describeEvent(array $event): string
    {
        $who = $event['user_name'] ?: t('Systemet');
        $old = $event['old_value'];
        $new = $event['new_value'];

        // Status, prioritet och orsak sparas som svenska etiketter
        $label = fn (?string $value) => $value === null ? '' : t($value);
        $vars  = ['who' => $who, 'old' => $old, 'new' => $new];

        return match ($event['event_type']) {
            'status'              => t('{who} ändrade status från {old} till {new}', ['old' => $label($old), 'new' => $label($new)] + $vars),
            'priority'            => t('{who} ändrade prioritet från {old} till {new}', ['old' => $label($old), 'new' => $label($new)] + $vars),
            'category_id'         => t('{who} ändrade kategori till {new}', ['new' => $new ?? t('ingen')] + $vars),
            'categories'          => t('{who} ändrade kategorier till {new}', ['new' => $new ?? t('ingen')] + $vars),
            'item_ordered'        => t('{who} markerade {new} som beställd', $vars),
            'scheduled'           => t('{who} planerade {new}', $vars),
            'unscheduled'         => t('{who} tog bort planerad tid {old}', $vars),
            'item_unordered'      => t('{who} ångrade beställd för {new}', $vars),
            'assigned_to'         => match (true) {
                $new === null => t('{who} tog bort tilldelningen', $vars),
                $new === $who => t('{who} tog ärendet', $vars),
                default       => t('{who} tilldelade ärendet till {new}', $vars),
            },
            'subject'             => t('{who} ändrade ämnet till "{new}"', $vars),
            'edited'              => t('{who} redigerade beskrivningen', $vars),
            'accepted'            => t('{who} tog emot ärendet', $vars),
            'approval_requested'  => t('Beställningen väntar på chefens godkännande', $vars),
            'approved'            => t('{who} godkände beställningen', $vars),
            'not_approved'        => t('{who} godkände inte beställningen', $vars),
            'rejected'            => t('{who} avvisade ärendet', $vars),
            'checklist_added'     => t('{who} lade till "{new}" i checklistan', $vars),
            'checklist_done'      => t('{who} bockade av "{new}"', $vars),
            'checklist_undone'    => t('{who} ångrade "{new}" i checklistan', $vars),
            'checklist_removed'   => t('{who} tog bort "{old}" från checklistan', $vars),
            'participant_added'   => t('{who} lade till {new} i ärendet', $vars),
            'participant_removed' => t('{who} tog bort {old} från ärendet', $vars),
            'resolution'          => t('{who} angav orsak: {new}', ['new' => $label($new)] + $vars),
            'auto_closed'         => t('Ärendet stängdes automatiskt efter {new} dagar utan svar', $vars),
            'pending_reminder'    => t('Påminnelse {new} om att ärendet väntar på svar skickades', $vars),
            'pending_closed'      => t('Ärendet stängdes automatiskt efter {new} påminnelser utan svar', $vars),
            'merged_into'         => t('{who} slog ihop ärendet med {new}', $vars),
            'merged_from'         => t('{who} slog ihop ärende {new} med det här', $vars),
            default               => $who . ': ' . $event['event_type'],
        };
    }
}
