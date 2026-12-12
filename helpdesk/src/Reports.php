<?php
/**
 * Rapporter: statistik och listor för en period.
 *
 * Underlaget är ärenden som skickades in under perioden (med valda filter).
 * Dessutom räknas ärenden som blev klara under perioden och ärenden som var öppna vid periodens slut.
 * Beräkningarna görs i PHP så att SQL:en fungerar på både MariaDB och MySQL.
 */

class Reports
{
    /**
     * Läs och kontrollera filter från GET.
     */
    public static function filters(array $input): array
    {
        $preset = (string) ($input['preset'] ?? '');
        [$from, $to] = self::presetRange($preset);

        $from = self::date((string) ($input['from'] ?? '')) ?? $from;
        $to   = self::date((string) ($input['to'] ?? '')) ?? $to;

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $type     = (string) ($input['type'] ?? '');
        $priority = (string) ($input['priority'] ?? '');
        $status   = (string) ($input['status'] ?? '');

        return [
            'preset'      => $preset,
            'from'        => $from,
            'to'          => $to,
            'type'        => array_key_exists($type, type_labels()) ? $type : '',
            'priority'    => array_key_exists($priority, priority_labels()) ? $priority : '',
            'status'      => in_array($status, ['open', 'done'], true) ? $status : '',
            'category_id' => max(0, (int) ($input['category_id'] ?? 0)),
            'assigned_to' => max(0, (int) ($input['assigned_to'] ?? 0)),
        ];
    }

    private static function date(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    /**
     * Förvalda perioder.
     */
    public static function presets(): array
    {
        return [
            'this_month'   => t('Denna månad'),
            'last_month'   => t('Förra månaden'),
            'last_30'      => t('Senaste 30 dagarna'),
            'this_quarter' => t('Detta kvartal'),
            'last_quarter' => t('Förra kvartalet'),
            'this_year'    => t('I år'),
            'last_year'    => t('Förra året'),
        ];
    }

    private static function presetRange(string $preset): array
    {
        $today   = new DateTimeImmutable('today');
        $quarter = (int) ceil((int) $today->format('n') / 3);
        $qStart  = $today->setDate((int) $today->format('Y'), ($quarter - 1) * 3 + 1, 1);

        [$from, $to] = match ($preset) {
            'last_month'   => [$today->modify('first day of last month'), $today->modify('last day of last month')],
            'last_30'      => [$today->modify('-29 days'), $today],
            'this_quarter' => [$qStart, $qStart->modify('+3 months -1 day')],
            'last_quarter' => [$qStart->modify('-3 months'), $qStart->modify('-1 day')],
            'this_year'    => [$today->setDate((int) $today->format('Y'), 1, 1), $today->setDate((int) $today->format('Y'), 12, 31)],
            'last_year'    => [$today->setDate((int) $today->format('Y') - 1, 1, 1), $today->setDate((int) $today->format('Y') - 1, 12, 31)],
            default        => [$today->modify('first day of this month'), $today->modify('last day of this month')],
        };

        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }

    /**
     * Beskrivning av filtren, för rubriker i Excel och PDF.
     */
    public static function describe(array $f): string
    {
        $parts = [t('Period ') . $f['from'] . ' – ' . $f['to']];

        if (isset($f['requesters']) && is_array($f['requesters'])) {
            $parts[] = t('dina medarbetares ärenden');
        }

        if ($f['type'] !== '') {
            $parts[] = type_labels()[$f['type']];
        }
        if ($f['category_id']) {
            $parts[] = t('Kategori: ') . (string) DB::value('SELECT name FROM categories WHERE id = ?', [$f['category_id']]);
        }
        if ($f['assigned_to']) {
            $parts[] = t('Handläggare: ') . (string) DB::value('SELECT name FROM users WHERE id = ?', [$f['assigned_to']]);
        }
        if ($f['priority'] !== '') {
            $parts[] = t('Prioritet: ') . priority_label($f['priority']);
        }
        if ($f['status'] !== '') {
            $parts[] = $f['status'] === 'open' ? t('Bara öppna') : t('Bara avklarade');
        }

        return implode(' · ', $parts);
    }

    // ---------------------------------------------------------
    // Data
    // ---------------------------------------------------------

    /**
     * Gemensamma villkor för filtren (utom perioden).
     */
    private static function filterSql(array $f, array &$params): string
    {
        // Beställningar som väntar på chefens godkännande räknas inte
        $where = [Tickets::NOT_PENDING_SQL];

        // Chefer ser bara sina medarbetares ärenden (null = alla)
        if (isset($f['requesters']) && is_array($f['requesters'])) {
            if (!$f['requesters']) {
                $where[] = '1 = 0';
            } else {
                $where[] = 't.requester_id IN (' . implode(',', array_map('intval', $f['requesters'])) . ')';
            }
        }

        if ($f['type'] !== '') {
            $where[]  = 't.ticket_type = ?';
            $params[] = $f['type'];
        }
        if ($f['priority'] !== '') {
            $where[]  = 't.priority = ?';
            $params[] = $f['priority'];
        }
        if ($f['category_id']) {
            $where[]  = 'EXISTS (SELECT 1 FROM ticket_categories tcf WHERE tcf.ticket_id = t.id AND tcf.category_id = ?)';
            $params[] = $f['category_id'];
        }
        if ($f['assigned_to']) {
            $where[]  = 't.assigned_to = ?';
            $params[] = $f['assigned_to'];
        }
        if ($f['status'] === 'open') {
            $where[] = "t.status NOT IN ('resolved', 'closed')";
        }
        if ($f['status'] === 'done') {
            $where[] = "t.status IN ('resolved', 'closed')";
        }

        return $where ? ' AND ' . implode(' AND ', $where) : '';
    }

    /**
     * Ärenden som skickades in under perioden, med beräknade tider.
     */
    public static function tickets(array $f): array
    {
        $params = [$f['from'] . ' 00:00:00', $f['to'] . ' 23:59:59'];
        $extra  = self::filterSql($f, $params);

        $rows = DB::all(
            "SELECT t.id, t.subject, t.status, t.priority, t.ticket_type, t.source,
                    t.created_at, t.resolved_at, t.closed_at, t.resolution_code, t.resolution_text,
                    t.sla_first_due, t.sla_resolve_due, t.merged_into,
                    c.name AS category_name,
                    " . Tickets::CATEGORY_NAMES_SQL . " AS category_names,
                    r.name AS requester_name, r.email AS requester_email,
                    a.name AS assignee_name,
                    (SELECT MIN(cm.created_at)
                       FROM comments cm
                       JOIN users u ON u.id = cm.user_id
                      WHERE cm.ticket_id = t.id
                        AND cm.is_internal = 0
                        AND u.role IN ('operator', 'admin')
                        AND cm.user_id <> t.requester_id) AS first_response_at,
                    (SELECT COUNT(*) FROM comments cm2 WHERE cm2.ticket_id = t.id) AS comment_count
             FROM tickets t
             JOIN users r           ON r.id = t.requester_id
             LEFT JOIN users a      ON a.id = t.assigned_to
             LEFT JOIN categories c ON c.id = t.category_id
             WHERE t.created_at BETWEEN ? AND ? AND t.inbox_at IS NULL {$extra}
             ORDER BY t.created_at",
            $params
        );

        foreach ($rows as &$row) {
            $created = strtotime($row['created_at']);
            $doneAt  = $row['resolved_at'] ?: $row['closed_at'];

            $row['done_at']        = in_array($row['status'], ['resolved', 'closed'], true) ? $doneAt : null;
            $row['hours_to_done']  = $row['done_at'] ? round((strtotime($row['done_at']) - $created) / 3600, 1) : null;
            $row['hours_to_first'] = $row['first_response_at'] ? round((strtotime($row['first_response_at']) - $created) / 3600, 1) : null;
        }

        return $rows;
    }

    /**
     * All statistik för rapportsidan, Excel och PDF.
     */
    public static function build(array $f): array
    {
        $tickets = self::tickets($f);
        $done    = array_filter($tickets, fn ($t) => $t['done_at'] !== null);

        $doneHours  = array_values(array_filter(array_column($tickets, 'hours_to_done'), fn ($v) => $v !== null));
        $firstHours = array_values(array_filter(array_column($tickets, 'hours_to_first'), fn ($v) => $v !== null));

        // Klara under perioden, oavsett när de skickades in
        $params = [$f['from'] . ' 00:00:00', $f['to'] . ' 23:59:59', $f['from'] . ' 00:00:00', $f['to'] . ' 23:59:59'];
        $extra  = self::filterSql(array_merge($f, ['status' => '']), $params);

        $doneInPeriod = (int) DB::value(
            "SELECT COUNT(*) FROM tickets t
             WHERE t.status IN ('resolved', 'closed') AND t.inbox_at IS NULL
               AND ((t.resolved_at BETWEEN ? AND ?) OR (t.resolved_at IS NULL AND t.closed_at BETWEEN ? AND ?)) {$extra}",
            $params
        );

        // Öppna vid periodens slut
        $end    = $f['to'] . ' 23:59:59';
        $params = [$end, $end, $end];
        $extra  = self::filterSql(array_merge($f, ['status' => '']), $params);

        $openAtEnd = (int) DB::value(
            "SELECT COUNT(*) FROM tickets t
             WHERE t.inbox_at IS NULL AND t.created_at <= ?
               AND NOT (t.status IN ('resolved', 'closed') AND COALESCE(t.resolved_at, t.closed_at, ?) <= ?) {$extra}",
            $params
        );

        $within24 = count(array_filter($doneHours, fn ($h) => $h <= 24));

        return [
            'filters'  => $f,
            'tickets'  => $tickets,
            'summary'  => [
                'created'         => count($tickets),
                'done_of_created' => count($done),
                'done_in_period'  => $doneInPeriod,
                'open_at_end'     => $openAtEnd,
                'avg_hours'       => self::avg($doneHours),
                'median_hours'    => self::median($doneHours),
                'avg_first_hours' => self::avg($firstHours),
                'within_24h_pct'  => $doneHours ? round($within24 / count($doneHours) * 100) : null,
                'orders'          => count(array_filter($tickets, fn ($t) => $t['ticket_type'] === 'order')),
                'via_email'       => count(array_filter($tickets, fn ($t) => $t['source'] === 'email')),
            ],
            // Ett ärende med flera kategorier räknas i varje kategori
            'by_category'   => self::group($tickets, fn ($t) => $t['category_names'] !== null && $t['category_names'] !== ''
                ? explode(', ', $t['category_names'])
                : t('Ingen kategori')),
            'by_assignee'   => self::group($tickets, fn ($t) => $t['assignee_name'] ?: t('Ej tilldelad')),
            'by_priority'   => self::group($tickets, fn ($t) => priority_label($t['priority']), array_values(priority_labels())),
            'by_status'     => self::group($tickets, fn ($t) => status_label($t['status']), array_values(status_labels())),
            'by_resolution' => self::group($done, fn ($t) => resolution_label($t['resolution_code']) ?: t('Utan orsak')),
            'by_source'     => self::group($tickets, fn ($t) => ['web' => t('Webben'), 'email' => t('Mail'), 'operator' => t('Operatör'), 'api' => 'API/larm'][$t['source']] ?? $t['source']),
            'by_requester'  => array_slice(self::group($tickets, fn ($t) => $t['requester_name']), 0, 10),
            'per_day'       => self::perDay($tickets, $f),
            'order_items'   => self::orderItems($f),
            'sla'           => Sla::enabled() ? Sla::summary($tickets) : null,
        ];
    }

    /**
     * Gruppera: antal, antal klara och snittid till klart per grupp. Sorterat på antal.
     */
    private static function group(array $tickets, callable $key, ?array $order = null): array
    {
        $groups = [];

        foreach ($tickets as $t) {
            // Nyckeln kan vara en lista, t.ex. flera kategorier
            foreach ((array) $key($t) as $name) {
                $name = (string) $name;
                $groups[$name]['name']    = $name;
                $groups[$name]['count']   = ($groups[$name]['count'] ?? 0) + 1;
                $groups[$name]['done']    = ($groups[$name]['done'] ?? 0) + ($t['done_at'] ? 1 : 0);
                $groups[$name]['hours'][] = $t['hours_to_done'];
            }
        }

        foreach ($groups as &$g) {
            $g['avg_hours'] = self::avg(array_values(array_filter($g['hours'], fn ($v) => $v !== null)));
            unset($g['hours']);
        }

        if ($order) {
            $sorted = [];
            foreach ($order as $name) {
                if (isset($groups[$name])) {
                    $sorted[$name] = $groups[$name];
                }
            }
            return array_values($sorted);
        }

        uasort($groups, fn ($a, $b) => $b['count'] <=> $a['count']);

        return array_values($groups);
    }

    /**
     * Inskickade och klara per dag (per vecka om perioden är längre än 62 dagar).
     */
    private static function perDay(array $tickets, array $f): array
    {
        $days   = (strtotime($f['to']) - strtotime($f['from'])) / 86400 + 1;
        $weekly = $days > 62;
        $format = $weekly ? 'o-\VW' : 'Y-m-d';
        $series = [];

        for ($ts = strtotime($f['from']); $ts <= strtotime($f['to']); $ts += 86400) {
            $series[date($format, $ts)] = ['label' => date($format, $ts), 'created' => 0, 'done' => 0];
        }

        foreach ($tickets as $t) {
            $k = date($format, strtotime($t['created_at']));
            if (isset($series[$k])) {
                $series[$k]['created']++;
            }
            if ($t['done_at']) {
                $k = date($format, strtotime($t['done_at']));
                if (isset($series[$k])) {
                    $series[$k]['done']++;
                }
            }
        }

        return array_values($series);
    }

    /**
     * Beställda artiklar under perioden.
     */
    private static function orderItems(array $f): array
    {
        $params = [$f['from'] . ' 00:00:00', $f['to'] . ' 23:59:59'];
        $extra  = self::filterSql(array_merge($f, ['type' => '']), $params);

        return DB::all(
            "SELECT ol.group_name, ol.item_name,
                    SUM(ol.quantity) AS quantity,
                    COUNT(DISTINCT ol.ticket_id) AS orders
             FROM order_lines ol
             JOIN tickets t ON t.id = ol.ticket_id
             WHERE t.created_at BETWEEN ? AND ? {$extra}
             GROUP BY ol.group_name, ol.item_name
             ORDER BY SUM(ol.quantity) DESC",
            $params
        );
    }

    private static function avg(array $values): ?float
    {
        return $values ? round(array_sum($values) / count($values), 1) : null;
    }

    private static function median(array $values): ?float
    {
        if (!$values) {
            return null;
        }

        sort($values);
        $mid = intdiv(count($values), 2);

        return round(count($values) % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2, 1);
    }

    /**
     * Timmar som läsbar text: "3,5 tim" eller "2,1 dagar".
     */
    public static function duration(?float $hours): string
    {
        if ($hours === null) {
            return '–';
        }

        if ($hours < 48) {
            return number_format($hours, 1, ',', ' ') . ' tim';
        }

        return number_format($hours / 24, 1, ',', ' ') . ' dagar';
    }
}
