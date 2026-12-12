<?php
/**
 * Gemensamma kalenderhändelser (t.ex. patchdagar) som alla användare ser i
 * kalendern, även de som skapas efteråt. Operatörer lägger till dem en och en
 * eller importerar från Excel/CSV. Användare kan exportera dem till .ics (Outlook).
 */

class CalendarEvents
{
    /** Kolumnnamn som känns igen i importfilen (gemener) */
    private const HEADERS = [
        'title'       => ['titel', 'rubrik', 'händelse', 'namn', 'ämne', 'title', 'subject', 'event', 'name'],
        'date'        => ['datum', 'startdatum', 'start', 'från', 'från datum', 'date', 'start date', 'startdate'],
        'start_time'  => ['starttid', 'tid', 'från tid', 'klockan', 'start time', 'starttime', 'time'],
        'end_date'    => ['slutdatum', 'till', 'till datum', 'slut', 'end date', 'enddate', 'end'],
        'end_time'    => ['sluttid', 'till tid', 'end time', 'endtime'],
        'description' => ['beskrivning', 'info', 'information', 'kommentar', 'anteckning', 'description', 'notes', 'note'],
    ];

    /** Påminnelse till alla användare: antal dagar före händelsen */
    public const REMINDERS = [
        'same_day'   => 0,
        'day_before' => 1,
        'two_days'   => 2,
        'week'       => 7,
    ];

    /** Kolumnordning när filen saknar rubrikrad, och i mallen */
    public const COLUMNS = ['title', 'date', 'start_time', 'end_date', 'end_time', 'description'];

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM calendar_events WHERE id = ?', [$id]);
    }

    /**
     * Händelser som syns någon dag mellan $from och $to (Y-m-d).
     */
    public static function between(string $from, string $to): array
    {
        return DB::all(
            'SELECT * FROM calendar_events
             WHERE starts_at <= ? AND COALESCE(ends_at, starts_at) >= ?
             ORDER BY starts_at, title',
            [$to . ' 23:59:59', $from . ' 00:00:00']
        );
    }

    /**
     * Datum (Y-m-d) som händelsen syns på, i rutnätet $from–$to.
     */
    public static function days(array $event, string $from, string $to): array
    {
        $start = max(substr($event['starts_at'], 0, 10), $from);
        $end   = min(substr((string) ($event['ends_at'] ?? $event['starts_at']), 0, 10), $to);
        $days  = [];

        for ($day = strtotime($start); $day <= strtotime($end); $day = strtotime('+1 day', $day)) {
            $days[] = date('Y-m-d', $day);

            if (count($days) > 400) {
                break;
            }
        }

        return $days;
    }

    public static function formatRange(array $event): string
    {
        $startDate = substr($event['starts_at'], 0, 10);
        $endDate   = substr((string) ($event['ends_at'] ?? $event['starts_at']), 0, 10);

        if ($event['all_day']) {
            return $startDate === $endDate ? $startDate : $startDate . ' – ' . $endDate;
        }

        $text = date('Y-m-d H:i', strtotime($event['starts_at']));

        if ($event['ends_at']) {
            $text .= ' – ' . ($endDate === $startDate ? date('H:i', strtotime($event['ends_at'])) : date('Y-m-d H:i', strtotime($event['ends_at'])));
        }

        return $text;
    }

    /**
     * Spara en händelse. $event kommer från normalize().
     */
    public static function create(array $event, int $userId, ?string $importId = null, ?array $reminder = null): int
    {
        $notifyAt = $reminder ? self::notifyAt($event, $reminder['when'], $reminder['time']) : null;

        return DB::insert('calendar_events', [
            'notify_at'   => $notifyAt,
            'notify_mail' => $notifyAt !== null && !empty($reminder['mail']) ? 1 : 0,
            'title'       => $event['title'],
            'description' => $event['description'] !== '' ? $event['description'] : null,
            'starts_at'   => $event['starts_at'],
            'ends_at'     => $event['ends_at'],
            'all_day'     => $event['all_day'] ? 1 : 0,
            'import_id'   => $importId,
            'uid'         => bin2hex(random_bytes(12)),
            'created_by'  => $userId,
        ]);
    }

    /**
     * Påminnelseval från ett formulär: ['when' => 'day_before', 'time' => '08:00', 'mail' => bool], eller null.
     */
    public static function reminderFromInput(array $input): ?array
    {
        $when = (string) ($input['remind'] ?? '');

        if (!isset(self::REMINDERS[$when])) {
            return null;
        }

        $time = self::parseTime((string) ($input['remind_time'] ?? '')) ?? '08:00';

        return ['when' => $when, 'time' => $time, 'mail' => !empty($input['remind_mail'])];
    }

    /**
     * När påminnelsen skickas. Har tiden redan passerat skickas den så snart
     * som möjligt, så länge händelsen inte har börjat.
     */
    public static function notifyAt(array $event, string $when, string $time): ?string
    {
        $days = self::REMINDERS[$when] ?? null;

        if ($days === null) {
            return null;
        }

        $startDay = substr($event['starts_at'], 0, 10);
        $at       = date('Y-m-d', strtotime($startDay . ' -' . $days . ' days')) . ' ' . $time . ':00';
        $start    = $event['all_day'] ? $startDay . ' 23:59:59' : $event['starts_at'];

        // Påminnelsen ska aldrig komma efter att händelsen har börjat
        if ($at > $start) {
            $at = $event['all_day'] ? $startDay . ' 00:00:00' : $event['starts_at'];
        }

        if ($start < date('Y-m-d H:i:s')) {
            return null;
        }

        return max($at, date('Y-m-d H:i:s'));
    }

    public static function reminderLabel(string $when): string
    {
        return match ($when) {
            'same_day'   => t('Samma dag'),
            'day_before' => t('Dagen före'),
            'two_days'   => t('Två dagar före'),
            'week'       => t('En vecka före'),
            default      => t('Ingen påminnelse'),
        };
    }

    /**
     * Skicka påminnelser som är dags (körs av bakgrundsjobben).
     * Alla aktiva användare får en notis, och ett mail om det valts.
     */
    public static function sendDueReminders(?int $now = null): int
    {
        $now    = $now ?? time();
        $events = DB::all(
            'SELECT * FROM calendar_events WHERE notify_at IS NOT NULL AND notified_at IS NULL AND notify_at <= ? ORDER BY notify_at LIMIT 20',
            [date('Y-m-d H:i:s', $now)]
        );

        if (!$events) {
            return 0;
        }

        // Riktiga användare (inte API-konton)
        $users = DB::all(
            "SELECT id, name, email, language FROM users WHERE is_active = 1 AND email NOT LIKE ?",
            ['%@' . Users::SERVICE_DOMAIN]
        );
        $sent = 0;

        foreach ($events as $event) {
            // Markera först, så att påminnelsen aldrig skickas två gånger
            $claimed = DB::query(
                'UPDATE calendar_events SET notified_at = ? WHERE id = ? AND notified_at IS NULL',
                [date('Y-m-d H:i:s', $now), (int) $event['id']]
            )->rowCount();

            if ($claimed !== 1) {
                continue;
            }

            $end = $event['all_day'] ? substr((string) ($event['ends_at'] ?? $event['starts_at']), 0, 10) . ' 23:59:59' : ($event['ends_at'] ?? $event['starts_at']);

            // Händelsen är redan över, t.ex. om helpdesken stått still
            if ($end < date('Y-m-d H:i:s', $now)) {
                continue;
            }

            $mail = (int) $event['notify_mail'] === 1 && Mailer::configured();

            foreach ($users as $user) {
                Notifications::addEvent((int) $user['id'], (int) $event['id']);

                if ($mail && filter_var($user['email'], FILTER_VALIDATE_EMAIL)) {
                    $html = I18n::with(I18n::forUser($user), fn () => self::reminderMail($user, $event));
                    Mailer::queue($user['email'], $user['name'], t('Påminnelse: {title}', ['title' => $event['title']]), $html);
                }
            }

            $sent++;
        }

        return $sent;
    }

    private static function reminderMail(array $user, array $event): string
    {
        $appName = h(config('app.name', 'Helpdesk'));
        $lang    = h(I18n::locale());
        $title   = h($event['title']);
        $when    = h(self::formatRange($event));
        $hello   = h(t('Hej {name},', ['name' => $user['name']]));
        $intro   = h(t('Påminnelse om en händelse i kalendern:'));
        $link    = h(url('calendar.php', ['month' => substr($event['starts_at'], 0, 7)]));
        $view    = h(t('Visa kalendern'));
        $ics     = h(url('calendar_ics.php', ['event' => (int) $event['id']]));
        $add     = h(t('Lägg till i Outlook'));
        $details = $event['description'] ? '<p style="white-space:pre-line;">' . h($event['description']) . '</p>' : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<body style="margin:0;padding:0;background:#f1f5f9;font-family:Segoe UI,Arial,sans-serif;font-size:14px;color:#1f2937;">
    <div style="max-width:640px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;">
        <div style="font-size:12px;color:#64748b;margin-bottom:4px;">{$appName}</div>
        <p>{$hello}</p>
        <p>{$intro}</p>
        <div style="border-left:3px solid #f59e0b;padding:8px 14px;margin:16px 0;background:#fffbeb;">
            <div style="font-size:16px;font-weight:600;">{$title}</div>
            <div style="color:#64748b;">{$when}</div>
            {$details}
        </div>
        <p style="margin-top:24px;">
            <a href="{$link}" style="background:#2563eb;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;display:inline-block;">{$view}</a>
            &nbsp; <a href="{$ics}" style="color:#2563eb;">{$add}</a>
        </p>
    </div>
</body>
</html>
HTML;
    }

    public static function delete(int $id): void
    {
        DB::query('DELETE FROM calendar_events WHERE id = ?', [$id]);
    }

    public static function deleteImport(string $importId): int
    {
        return DB::query('DELETE FROM calendar_events WHERE import_id = ?', [$importId])->rowCount();
    }

    /**
     * Importer med antal händelser, senaste först.
     */
    public static function imports(): array
    {
        return DB::all(
            'SELECT e.import_id, MIN(e.created_at) AS created_at, COUNT(*) AS events,
                    MIN(e.starts_at) AS first_at, MAX(COALESCE(e.ends_at, e.starts_at)) AS last_at,
                    MAX(u.name) AS created_by_name
             FROM calendar_events e
             LEFT JOIN users u ON u.id = e.created_by
             WHERE e.import_id IS NOT NULL
             GROUP BY e.import_id
             ORDER BY MIN(e.created_at) DESC
             LIMIT 50'
        );
    }

    // ---------------------------------------------------------
    // Tolkning av fält och importfil
    // ---------------------------------------------------------

    /**
     * Gör om inmatade fält till en händelse, eller kasta ett fel med en begriplig text.
     *
     * @param array{title?:string, date?:string, start_time?:string, end_date?:string, end_time?:string, description?:string} $input
     */
    public static function normalize(array $input): array
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string) ($input['title'] ?? '')));

        if ($title === '') {
            throw new InvalidArgumentException(t('Titel saknas.'));
        }

        [$date, $dateTime] = self::parseDate((string) ($input['date'] ?? ''));

        if ($date === null) {
            throw new InvalidArgumentException(t('Datumet saknas eller går inte att läsa. Skriv det som ÅÅÅÅ-MM-DD.'));
        }

        $startTime = self::parseTime((string) ($input['start_time'] ?? '')) ?? $dateTime;
        $endTime   = self::parseTime((string) ($input['end_time'] ?? ''));

        if (trim((string) ($input['start_time'] ?? '')) !== '' && self::parseTime((string) $input['start_time']) === null) {
            throw new InvalidArgumentException(t('Starttiden går inte att läsa. Skriv den som TT:MM.'));
        }

        if (trim((string) ($input['end_time'] ?? '')) !== '' && $endTime === null) {
            throw new InvalidArgumentException(t('Sluttiden går inte att läsa. Skriv den som TT:MM.'));
        }

        $endDate = $date;

        if (trim((string) ($input['end_date'] ?? '')) !== '') {
            [$endDate] = self::parseDate((string) $input['end_date']);

            if ($endDate === null) {
                throw new InvalidArgumentException(t('Slutdatumet går inte att läsa. Skriv det som ÅÅÅÅ-MM-DD.'));
            }
        }

        $allDay = $startTime === null;

        if ($allDay) {
            $startsAt = $date . ' 00:00:00';
            $endsAt   = $endDate . ' 00:00:00';
        } else {
            $startsAt = $date . ' ' . $startTime . ':00';
            $endsAt   = $endTime !== null ? $endDate . ' ' . $endTime . ':00' : ($endDate !== $date ? $endDate . ' 23:59:00' : null);
        }

        if ($endsAt !== null && $endsAt < $startsAt) {
            throw new InvalidArgumentException(t('Slutet är före starten.'));
        }

        return [
            'title'       => mb_substr($title, 0, 200),
            'description' => mb_substr(trim((string) ($input['description'] ?? '')), 0, 2000),
            'starts_at'   => $startsAt,
            'ends_at'     => $endsAt,
            'all_day'     => $allDay,
        ];
    }

    /**
     * Tolka en importfil. Returnerar giltiga händelser och fel per rad (radnummer som i Excel).
     */
    public static function parseFile(string $path, string $originalName): array
    {
        $rows = SpreadsheetReader::read($path, $originalName);

        if (!$rows) {
            throw new InvalidArgumentException(t('Filen är tom.'));
        }

        $map      = self::headerMap($rows[0] ?? []);
        $firstRow = 0;

        if ($map !== null) {
            $firstRow = 1;
        } else {
            $map = array_flip(self::COLUMNS);
        }

        $events = [];
        $errors = [];

        for ($i = $firstRow; $i < count($rows); $i++) {
            $row = $rows[$i];

            // Tomma rader hoppas över
            if (!$row || implode('', $row) === '') {
                continue;
            }

            $input = [];

            foreach ($map as $field => $column) {
                $input[$field] = (string) ($row[$column] ?? '');
            }

            try {
                $event        = self::normalize($input);
                $event['row'] = $i + 1;
                $events[]     = $event;
            } catch (InvalidArgumentException $e) {
                $errors[$i + 1] = $e->getMessage();
            }
        }

        return ['events' => $events, 'errors' => $errors, 'has_header' => $firstRow === 1];
    }

    /**
     * Fält => kolumnindex om första raden är rubriker, annars null.
     */
    private static function headerMap(array $row): ?array
    {
        $map = [];

        foreach ($row as $index => $cell) {
            $name = mb_strtolower(trim((string) $cell));

            foreach (self::HEADERS as $field => $names) {
                if (!isset($map[$field]) && in_array($name, $names, true)) {
                    $map[$field] = $index;
                    break;
                }
            }
        }

        return isset($map['title']) && isset($map['date']) ? $map : null;
    }

    /**
     * Datum som text (2026-12-15, 2026/12/15, 20261215, 15.12.2026) eller Excels
     * serienummer (46371, ev. med klockslag som decimaler).
     * Returnerar [Y-m-d|null, H:i|null (klockslag om värdet hade ett)].
     */
    public static function parseDate(string $value): array
    {
        $value = trim($value);

        if ($value === '') {
            return [null, null];
        }

        // Excels serienummer: dagar sedan 1899-12-30
        if (is_numeric($value) && (float) $value > 20000 && (float) $value < 80000) {
            $serial  = (float) $value;
            $days    = (int) floor($serial);
            $minutes = (int) round(($serial - $days) * 1440);
            $date    = gmdate('Y-m-d', ($days - 25569) * 86400);

            return [$date, $minutes > 0 ? sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60) : null];
        }

        $time = null;

        // "2026-12-15 08:00" eller "2026-12-15T08:00"
        if (preg_match('/^(\S+)[ T](\d{1,2}[:.]\d{2})(?::\d{2})?$/', $value, $m)) {
            $value = $m[1];
            $time  = self::parseTime($m[2]);
        }

        if (preg_match('/^(\d{4})[-\/.]?(\d{1,2})[-\/.]?(\d{1,2})$/', $value, $m)) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $value, $m)) {
            [$year, $month, $day] = [(int) $m[3], (int) $m[2], (int) $m[1]];
        } else {
            return [null, null];
        }

        if (!checkdate($month, $day, $year)) {
            return [null, null];
        }

        return [sprintf('%04d-%02d-%02d', $year, $month, $day), $time];
    }

    /**
     * Klockslag som text (08:00, 8.30, 8, 0800) eller Excels del av dygn (0,375).
     */
    public static function parseTime(string $value): ?string
    {
        $value = trim(str_replace(',', '.', $value));

        if ($value === '') {
            return null;
        }

        if (is_numeric($value) && (float) $value > 0 && (float) $value < 1 && str_contains($value, '.')) {
            $minutes = (int) round((float) $value * 1440);

            return sprintf('%02d:%02d', intdiv($minutes, 60) % 24, $minutes % 60);
        }

        if (preg_match('/^(\d{1,2})(?:[:.]?(\d{2}))?(?::\d{2})?$/', $value, $m)) {
            $hour   = (int) $m[1];
            $minute = (int) ($m[2] ?? 0);

            if ($hour <= 23 && $minute <= 59) {
                return sprintf('%02d:%02d', $hour, $minute);
            }
        }

        return null;
    }

    /**
     * Finns en händelse med samma titel och start redan?
     */
    public static function exists(array $event): bool
    {
        return (bool) DB::value(
            'SELECT 1 FROM calendar_events WHERE title = ? AND starts_at = ? LIMIT 1',
            [$event['title'], $event['starts_at']]
        );
    }

    // ---------------------------------------------------------
    // Export till .ics (iCalendar, RFC 5545)
    // ---------------------------------------------------------

    /**
     * @param array $events Händelser från calendar_events
     * @param array $extra  Färdiga VEVENT som ska med (t.ex. planerade tider)
     */
    public static function ics(array $events, array $extra = [], string $name = 'Helpdesk'): string
    {
        $host  = parse_url(base_url(), PHP_URL_HOST) ?: 'helpdesk';
        $stamp = gmdate('Ymd\THis\Z');
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Helpdesk//Kalender//SV',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::escape($name),
        ];

        foreach ($events as $event) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:event-' . $event['uid'] . '@' . $host;
            $lines[] = 'DTSTAMP:' . $stamp;

            if ($event['all_day']) {
                $end     = substr((string) ($event['ends_at'] ?? $event['starts_at']), 0, 10);
                $lines[] = 'DTSTART;VALUE=DATE:' . str_replace('-', '', substr($event['starts_at'], 0, 10));
                // Slutdatumet är exklusivt i iCalendar
                $lines[] = 'DTEND;VALUE=DATE:' . date('Ymd', strtotime($end . ' +1 day'));
                $lines[] = 'TRANSP:TRANSPARENT';
            } else {
                $lines[] = 'DTSTART:' . gmdate('Ymd\THis\Z', strtotime($event['starts_at']));
                $lines[] = 'DTEND:' . gmdate('Ymd\THis\Z', strtotime($event['ends_at'] ?? $event['starts_at'] . ' +1 hour'));
            }

            $lines[] = 'SUMMARY:' . self::escape($event['title']);

            if (!empty($event['description'])) {
                $lines[] = 'DESCRIPTION:' . self::escape($event['description']);
            }

            $lines[] = 'END:VEVENT';
        }

        foreach ($extra as $vevent) {
            foreach ($vevent as $line) {
                $lines[] = $line;
            }
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    public static function escape(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $text);
    }

    /**
     * Rader längre än 75 byte viks (RFC 5545), utan att dela tecken.
     */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $result = '';
        $chunk  = '';

        foreach (mb_str_split($line) as $char) {
            if (strlen($chunk . $char) > ($result === '' ? 75 : 74)) {
                $result .= ($result === '' ? '' : "\r\n ") . $chunk;
                $chunk   = '';
            }

            $chunk .= $char;
        }

        return $result . "\r\n " . $chunk;
    }
}
