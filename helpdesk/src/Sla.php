<?php
/**
 * Svarstider (SLA): mål för första svar och lösning per prioritet.
 *
 * Tiden räknas i kontorstid (vardagar, valda timmar, utan svenska helgdagar)
 * om det är påslaget, annars dygnet runt. Medan ärendet väntar på svar från
 * användaren står klockan för lösning still.
 *
 * Deadlines sparas på ärendet (sla_first_due, sla_resolve_due) så att listan
 * kan visa och sortera på dem. De räknas om när prioritet, status eller
 * inställningar ändras.
 */

class Sla
{
    /** Standardmål i timmar: [första svar, lösning] */
    public const DEFAULTS = [
        'urgent' => [1, 4],
        'high'   => [2, 8],
        'normal' => [4, 24],
        'low'    => [8, 40],
    ];

    /** Varning när mindre än denna andel av tiden är kvar */
    public const WARNING_SHARE = 0.25;

    // ---------------------------------------------------------
    // Inställningar
    // ---------------------------------------------------------

    public static function enabled(): bool
    {
        return DB::getSetting('sla_enabled') !== '0';
    }

    /**
     * Mål per prioritet i timmar. 0 = inget mål.
     */
    public static function targets(): array
    {
        $targets = [];

        foreach (self::DEFAULTS as $priority => [$first, $resolve]) {
            $targets[$priority] = [
                'first'   => self::hoursSetting('sla_first_' . $priority, $first),
                'resolve' => self::hoursSetting('sla_resolve_' . $priority, $resolve),
            ];
        }

        return $targets;
    }

    private static function hoursSetting(string $key, float $default): float
    {
        $value = DB::getSetting($key);

        return $value === null ? $default : max(0.0, (float) $value);
    }

    public static function businessHoursOnly(): bool
    {
        return DB::getSetting('sla_business_hours') !== '0';
    }

    public static function skipHolidays(): bool
    {
        return DB::getSetting('sla_holidays') !== '0';
    }

    /**
     * Kontorstidens start och slut i minuter efter midnatt.
     */
    public static function dayStart(): int
    {
        return self::minutes(DB::getSetting('sla_day_start') ?? '08:00', 8 * 60);
    }

    public static function dayEnd(): int
    {
        $end = self::minutes(DB::getSetting('sla_day_end') ?? '17:00', 17 * 60);

        return $end > self::dayStart() ? $end : self::dayStart() + 60;
    }

    /**
     * "08:30" => 510. Ogiltigt värde ger $default.
     */
    public static function minutes(string $time, int $default): int
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($time), $m)) {
            return $default;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    public static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * Spara inställningarna från adminsidan och räkna om öppna ärenden.
     */
    public static function save(array $input): void
    {
        DB::setSetting('sla_enabled', empty($input['sla_enabled']) ? '0' : '1');
        DB::setSetting('sla_business_hours', empty($input['sla_business_hours']) ? '0' : '1');
        DB::setSetting('sla_holidays', empty($input['sla_holidays']) ? '0' : '1');

        $start = self::minutes((string) ($input['sla_day_start'] ?? ''), 8 * 60);
        $end   = self::minutes((string) ($input['sla_day_end'] ?? ''), 17 * 60);

        if ($end <= $start) {
            throw new InvalidArgumentException(t('Kontorstiden måste sluta efter att den börjar.'));
        }

        DB::setSetting('sla_day_start', self::clock($start));
        DB::setSetting('sla_day_end', self::clock($end));

        foreach (array_keys(self::DEFAULTS) as $priority) {
            foreach (['first', 'resolve'] as $kind) {
                $raw   = str_replace(',', '.', trim((string) ($input['sla_' . $kind . '_' . $priority] ?? '0')));
                $hours = is_numeric($raw) ? max(0.0, min(2000.0, round((float) $raw, 2))) : 0.0;

                DB::setSetting('sla_' . $kind . '_' . $priority, (string) $hours);
            }
        }

        self::refreshOpen();
    }

    // ---------------------------------------------------------
    // Kontorstid
    // ---------------------------------------------------------

    /**
     * Svenska helgdagar som infaller på vardagar och inte är arbetsdagar,
     * inklusive midsommarafton, julafton och nyårsafton. Y-m-d => true.
     */
    public static function holidays(int $year): array
    {
        static $cache = [];

        if (isset($cache[$year])) {
            return $cache[$year];
        }

        $easter = self::easter($year);
        $days   = [
            "$year-01-01",
            "$year-01-06",
            date('Y-m-d', strtotime('-2 days', $easter)),
            date('Y-m-d', strtotime('+1 day', $easter)),
            "$year-05-01",
            date('Y-m-d', strtotime('+39 days', $easter)),
            "$year-06-06",
            "$year-12-24",
            "$year-12-25",
            "$year-12-26",
            "$year-12-31",
        ];

        // Midsommarafton: fredagen mellan 19 och 25 juni
        for ($day = 19; $day <= 25; $day++) {
            $date = sprintf('%d-06-%02d', $year, $day);

            if (date('N', strtotime($date)) === '5') {
                $days[] = $date;
                break;
            }
        }

        return $cache[$year] = array_fill_keys($days, true);
    }

    /**
     * Påskdagen (gregoriansk kalender) som tidsstämpel kl. 12, utan calendar-tillägget.
     */
    private static function easter(int $year): int
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);

        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day   = (($h + $l - 7 * $m + 114) % 31) + 1;

        return mktime(12, 0, 0, $month, $day, $year);
    }

    public static function isWorkday(int $timestamp): bool
    {
        if ((int) date('N', $timestamp) >= 6) {
            return false;
        }

        if (self::skipHolidays()) {
            $holidays = self::holidays((int) date('Y', $timestamp));

            return !isset($holidays[date('Y-m-d', $timestamp)]);
        }

        return true;
    }

    /**
     * Kontorstidens fönster [start, slut] för dagen som $timestamp ligger i,
     * eller null om dagen inte är en arbetsdag.
     */
    private static function window(int $timestamp): ?array
    {
        if (!self::isWorkday($timestamp)) {
            return null;
        }

        $midnight = strtotime(date('Y-m-d 00:00:00', $timestamp));

        return [
            $midnight + self::dayStart() * 60,
            $midnight + self::dayEnd() * 60,
        ];
    }

    private static function nextMidnight(int $timestamp): int
    {
        return strtotime(date('Y-m-d 00:00:00', $timestamp) . ' +1 day');
    }

    /**
     * Antal sekunder som räknas mellan två tidpunkter.
     */
    public static function seconds(int $from, int $to): int
    {
        if ($to <= $from) {
            return 0;
        }

        if (!self::businessHoursOnly()) {
            return $to - $from;
        }

        $total  = 0;
        $cursor = $from;

        while ($cursor < $to) {
            $window = self::window($cursor);

            if ($window) {
                $start = max($cursor, $window[0]);
                $end   = min($to, $window[1]);

                if ($end > $start) {
                    $total += $end - $start;
                }
            }

            $cursor = self::nextMidnight($cursor);
        }

        return $total;
    }

    /**
     * Tidpunkten när $seconds räknade sekunder har gått efter $from.
     */
    public static function add(int $from, int $seconds): int
    {
        if (!self::businessHoursOnly()) {
            return $from + $seconds;
        }

        $cursor    = $from;
        $remaining = $seconds;

        // Skydd mot oändlig loop om inga arbetsdagar finns (kan inte hända, men ändå)
        for ($guard = 0; $guard < 3700; $guard++) {
            $window = self::window($cursor);

            if ($window) {
                $start     = max($cursor, $window[0]);
                $available = max(0, $window[1] - $start);

                if ($remaining <= $available && $start < $window[1]) {
                    return $start + $remaining;
                }

                $remaining -= $available;
            }

            $cursor = self::nextMidnight($cursor);
        }

        return $cursor;
    }

    // ---------------------------------------------------------
    // Ärenden
    // ---------------------------------------------------------

    /**
     * Gäller svarstider för ärendet? Beställningar har egna flöden och räknas inte.
     */
    public static function applies(array $ticket): bool
    {
        return ($ticket['ticket_type'] ?? 'incident') !== 'order' && empty($ticket['merged_into']);
    }

    /**
     * Räkna om och spara ärendets deadlines.
     */
    public static function refresh(int $ticketId): void
    {
        $ticket = DB::one('SELECT * FROM tickets WHERE id = ?', [$ticketId]);

        if (!$ticket) {
            return;
        }

        $targets = self::targets()[$ticket['priority']] ?? ['first' => 0, 'resolve' => 0];
        $created = strtotime($ticket['created_at']);
        $first   = null;
        $resolve = null;

        if (self::applies($ticket)) {
            if ($targets['first'] > 0) {
                $first = date('Y-m-d H:i:s', self::add($created, (int) round($targets['first'] * 3600)));
            }

            if ($targets['resolve'] > 0) {
                $seconds = (int) round($targets['resolve'] * 3600) + (int) $ticket['sla_paused_seconds'];
                $resolve = date('Y-m-d H:i:s', self::add($created, $seconds));
            }
        }

        DB::update('tickets', [
            'sla_first_due'   => $first,
            'sla_resolve_due' => $resolve,
        ], 'id = :id', ['id' => $ticketId]);
    }

    /**
     * Räkna om alla ärenden som inte är klara (efter ändrade inställningar).
     */
    public static function refreshOpen(): void
    {
        $ids = DB::all("SELECT id FROM tickets WHERE status NOT IN ('resolved', 'closed')");

        foreach ($ids as $row) {
            self::refresh((int) $row['id']);
        }
    }

    /**
     * Ärendet lämnar Väntar på svar eller Löst: tiden sedan $since
     * läggs till lösningsmålet.
     */
    public static function resume(int $ticketId, ?string $since): void
    {
        if (!$since) {
            return;
        }

        $paused = self::seconds(strtotime($since), time());

        DB::query(
            'UPDATE tickets SET sla_paused_seconds = sla_paused_seconds + ? WHERE id = ?',
            [$paused, $ticketId]
        );

        self::refresh($ticketId);
    }

    /**
     * Räkna fram deadlines för alla ärenden en gång efter uppgraderingen. Körs av cron.
     */
    public static function backfill(): int
    {
        if (DB::getSetting('sla_backfilled') === '1') {
            return 0;
        }

        $ids = DB::all('SELECT id FROM tickets WHERE sla_first_due IS NULL AND sla_resolve_due IS NULL');

        foreach ($ids as $row) {
            self::refresh((int) $row['id']);
        }

        DB::setSetting('sla_backfilled', '1');

        return count($ids);
    }

    /**
     * Första svaret från en operatör.
     */
    public static function markResponded(int $ticketId): void
    {
        DB::query(
            'UPDATE tickets SET first_response_at = ? WHERE id = ? AND first_response_at IS NULL',
            [date('Y-m-d H:i:s'), $ticketId]
        );
    }

    /**
     * Läget för båda målen:
     * ['first' => [...], 'resolve' => [...]] där varje del har
     *   state: none | met | breached | running | warning | paused
     *   due:   tidsstämpel för deadline (null om inget mål)
     *   done:  tidsstämpel när målet uppfylldes (null om inte än)
     *   left:  sekunder kvar (räknad tid), negativt om försenat
     */
    public static function status(array $ticket, ?int $now = null): array
    {
        $now = $now ?? time();

        $doneAt = null;

        if (in_array($ticket['status'], ['resolved', 'closed'], true)) {
            $doneValue = $ticket['resolved_at'] ?: $ticket['closed_at'];
            $doneAt    = $doneValue ? strtotime($doneValue) : $now;
        }

        $firstAt = $ticket['first_response_at'] ? strtotime($ticket['first_response_at']) : null;

        // Ett ärende som löstes utan svar har ändå fått ett svar (lösningen)
        if ($firstAt === null && $doneAt !== null) {
            $firstAt = $doneAt;
        }

        $paused = $ticket['status'] === 'pending';

        return [
            'first'   => self::part($ticket['sla_first_due'] ?? null, $firstAt, false, $ticket['priority'], 'first', $now),
            'resolve' => self::part($ticket['sla_resolve_due'] ?? null, $doneAt, $paused, $ticket['priority'], 'resolve', $now),
        ];
    }

    private static function part(?string $dueValue, ?int $doneAt, bool $paused, string $priority, string $kind, int $now): array
    {
        if (!$dueValue || !self::enabled()) {
            return ['state' => 'none', 'due' => null, 'done' => null, 'left' => null];
        }

        $due = strtotime($dueValue);

        if ($doneAt !== null) {
            return [
                'state' => $doneAt <= $due ? 'met' : 'breached',
                'due'   => $due,
                'done'  => $doneAt,
                'left'  => $doneAt <= $due ? self::seconds($doneAt, $due) : -self::seconds($due, $doneAt),
            ];
        }

        if ($now > $due) {
            return ['state' => 'breached', 'due' => $due, 'done' => null, 'left' => -self::seconds($due, $now)];
        }

        $left   = self::seconds($now, $due);
        $target = (self::targets()[$priority][$kind] ?? 0) * 3600;
        $state  = $paused ? 'paused' : ($target > 0 && $left < $target * self::WARNING_SHARE ? 'warning' : 'running');

        return ['state' => $state, 'due' => $due, 'done' => null, 'left' => $left];
    }

    /**
     * Den del som är viktigast att visa i listan: först det som är försenat,
     * sedan det som pågår (första svar före lösning), annars lösningen.
     */
    public static function headline(array $status): ?array
    {
        foreach (['first', 'resolve'] as $kind) {
            if ($status[$kind]['state'] === 'breached' && $status[$kind]['done'] === null) {
                return ['kind' => $kind] + $status[$kind];
            }
        }

        foreach (['first', 'resolve'] as $kind) {
            if (in_array($status[$kind]['state'], ['running', 'warning', 'paused'], true)) {
                return ['kind' => $kind] + $status[$kind];
            }
        }

        foreach (['resolve', 'first'] as $kind) {
            if ($status[$kind]['state'] !== 'none') {
                return ['kind' => $kind] + $status[$kind];
            }
        }

        return null;
    }

    /**
     * "45 min", "2 h 15 min", "35 h". Med dygnet runt blir långa tider "3 d 2 h".
     * Med kontorstid visas timmar, eftersom ett dygn inte är 24 räknade timmar.
     */
    public static function duration(int $seconds): string
    {
        $minutes = (int) ceil(abs($seconds) / 60);

        if ($minutes < 60) {
            return $minutes . ' min';
        }

        $hours = intdiv($minutes, 60);
        $rest  = $minutes % 60;

        if ($hours >= 48 && !self::businessHoursOnly()) {
            return intdiv($hours, 24) . ' d ' . ($hours % 24) . ' h';
        }

        if ($hours >= 10) {
            return (int) round($minutes / 60) . ' h';
        }

        return $rest ? $hours . ' h ' . $rest . ' min' : $hours . ' h';
    }

    /**
     * Liten etikett till ärendelistan.
     */
    public static function badge(array $ticket): string
    {
        if (!self::enabled() || !self::applies($ticket)) {
            return '';
        }

        $part = self::headline(self::status($ticket));

        if (!$part) {
            return '';
        }

        $label = $part['kind'] === 'first' ? t('Första svar') : t('Lösning');
        $title = $label . ': ' . t('senast') . ' ' . date('Y-m-d H:i', $part['due']);

        switch ($part['state']) {
            case 'met':
                $text = '&#10003; ' . t('Inom tid');
                break;
            case 'breached':
                $text = $part['done'] === null
                    ? t('Försenat {time}', ['time' => self::duration($part['left'])])
                    : '&#10007; ' . t('Försenat');
                break;
            case 'paused':
                $text = '&#10074;&#10074; ' . t('Pausad');
                break;
            default:
                $text = t('{time} kvar', ['time' => self::duration($part['left'])]);
        }

        $prefix = $part['done'] === null && $part['state'] !== 'met' ? h($label) . ' · ' : '';

        return '<span class="sla-badge sla-' . h($part['state']) . '" title="' . h($title) . '">'
            . '<span class="sla-kind">' . $prefix . '</span>' . $text . '</span>';
    }

    // ---------------------------------------------------------
    // Rapporter
    // ---------------------------------------------------------

    /**
     * Andel uppfyllda mål för ärenden som skapades under perioden.
     * Ärenden utan mål räknas inte. Pågående som redan är försenade räknas som missade.
     */
    public static function summary(array $tickets): array
    {
        $empty  = ['met' => 0, 'breached' => 0, 'open' => 0];
        $result = ['first' => $empty, 'resolve' => $empty, 'priorities' => []];

        foreach (array_keys(self::DEFAULTS) as $priority) {
            $result['priorities'][$priority] = ['first' => $empty, 'resolve' => $empty];
        }

        foreach ($tickets as $ticket) {
            if (!self::applies($ticket)) {
                continue;
            }

            $status = self::status($ticket);

            foreach (['first', 'resolve'] as $kind) {
                $state = $status[$kind]['state'];

                if ($state === 'none') {
                    continue;
                }

                $bucket = in_array($state, ['met', 'breached'], true) ? $state : 'open';

                $result[$kind][$bucket]++;

                if (isset($result['priorities'][$ticket['priority']])) {
                    $result['priorities'][$ticket['priority']][$kind][$bucket]++;
                }
            }
        }

        return $result;
    }

    /**
     * "92 % (23 av 25)" eller "–".
     */
    public static function rateText(array $counts): string
    {
        $rate = self::rate($counts);

        if ($rate === null) {
            return '–';
        }

        return $rate . ' % (' . $counts['met'] . ' ' . t('av') . ' ' . ($counts['met'] + $counts['breached']) . ')';
    }

    /**
     * Ja / Nej / Pågår / tomt för ett mål på ett ärende (till exporten).
     */
    public static function stateText(string $state): string
    {
        return match ($state) {
            'met'      => t('Ja'),
            'breached' => t('Nej'),
            'none'     => '',
            default    => t('Pågår'),
        };
    }

    /**
     * Andel uppfyllda av de avgjorda, i procent. null om inget är avgjort.
     */
    public static function rate(array $counts): ?int
    {
        $decided = $counts['met'] + $counts['breached'];

        return $decided > 0 ? (int) round($counts['met'] * 100 / $decided) : null;
    }
}
