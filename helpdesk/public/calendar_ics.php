<?php
/**
 * Exportera kalendern som .ics, som Outlook, Google och telefoner kan importera.
 *   ?event=ID  en gemensam händelse
 *   annars     alla gemensamma händelser (senaste 90 dagarna och två år framåt)
 *              plus mina planerade tider
 */
require __DIR__ . '/../src/bootstrap.php';

$user = Auth::requireLogin();

$eventId = (int) ($_GET['event'] ?? 0);
$extra   = [];

if ($eventId > 0) {
    $event = CalendarEvents::find($eventId);

    if (!$event) {
        http_response_code(404);
        exit(t('Händelsen finns inte.'));
    }

    $events   = [$event];
    $filename = 'handelse-' . $eventId . '.ics';
} else {
    $events   = CalendarEvents::between(date('Y-m-d', strtotime('-90 days')), date('Y-m-d', strtotime('+2 years')));
    $filename = 'helpdesk-kalender.ics';
    $host     = parse_url(base_url(), PHP_URL_HOST) ?: 'helpdesk';

    // Mina planerade tider i ärenden
    foreach (Schedules::between(date('Y-m-d', strtotime('-90 days')), date('Y-m-d', strtotime('+2 years')), (int) $user['id']) as $schedule) {
        $end   = $schedule['ends_at'] ?: date('Y-m-d H:i:s', strtotime($schedule['starts_at'] . ' +1 hour'));
        $title = '#' . $schedule['ticket_id'] . ' ' . Schedules::title($schedule);

        $extra[] = [
            'BEGIN:VEVENT',
            'UID:schedule-' . (int) $schedule['id'] . '@' . $host,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART:' . gmdate('Ymd\THis\Z', strtotime($schedule['starts_at'])),
            'DTEND:' . gmdate('Ymd\THis\Z', strtotime($end)),
            'SUMMARY:' . CalendarEvents::escape($title),
            'URL:' . url('ticket.php', ['id' => (int) $schedule['ticket_id']]),
            'END:VEVENT',
        ];
    }
}

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, no-store');

echo CalendarEvents::ics($events, $extra, (string) config('app.name', 'Helpdesk'));
