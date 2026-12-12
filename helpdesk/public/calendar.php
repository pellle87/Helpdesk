<?php
/**
 * Kalender: planerade tider där man är med. Operatörer kan även se allas.
 */
require __DIR__ . '/../src/bootstrap.php';

$user       = Auth::requireLogin();
$isOperator = Auth::isOperator($user);

// Vilken månad som visas (?month=2026-12), standard är denna månad
$month = (string) ($_GET['month'] ?? date('Y-m'));

if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = date('Y-m');
}

$showAll   = $isOperator && ($_GET['view'] ?? '') === 'all';
$firstDay  = strtotime($month . '-01');
$daysInMon = (int) date('t', $firstDay);

// Rutnätet börjar på måndagen före den första och slutar på söndagen efter den sista
$gridStart = strtotime('-' . ((int) date('N', $firstDay) - 1) . ' days', $firstDay);
$lastDay   = strtotime($month . '-' . $daysInMon);
$gridEnd   = strtotime('+' . (7 - (int) date('N', $lastDay)) . ' days', $lastDay);

$events = Schedules::between(date('Y-m-d', $gridStart), date('Y-m-d', $gridEnd), $showAll ? null : (int) $user['id']);
$byDay  = [];

foreach ($events as $event) {
    $byDay[substr($event['starts_at'], 0, 10)][] = $event;
}

// Gemensamma händelser (t.ex. patchdagar) syns för alla, alla dagar de pågår
$shared      = CalendarEvents::between(date('Y-m-d', $gridStart), date('Y-m-d', $gridEnd));
$sharedByDay = [];

foreach ($shared as $event) {
    foreach (CalendarEvents::days($event, date('Y-m-d', $gridStart), date('Y-m-d', $gridEnd)) as $date) {
        $sharedByDay[$date][] = $event;
    }
}

$sharedUpcoming = CalendarEvents::between(date('Y-m-d'), date('Y-m-d', strtotime('+30 days')));

// Kommande två veckor, oavsett vilken månad som visas
$upcoming = Schedules::between(date('Y-m-d'), date('Y-m-d', strtotime('+14 days')), $showAll ? null : (int) $user['id']);
$upcoming = array_values(array_filter($upcoming, fn ($e) => strtotime($e['ends_at'] ?? $e['starts_at']) >= time()));

$monthNames = [
    1 => t('januari'), 2 => t('februari'), 3 => t('mars'), 4 => t('april'), 5 => t('maj'), 6 => t('juni'),
    7 => t('juli'), 8 => t('augusti'), 9 => t('september'), 10 => t('oktober'), 11 => t('november'), 12 => t('december'),
];
$weekdays = [t('mån'), t('tis'), t('ons'), t('tor'), t('fre'), t('lör'), t('sön')];

$query = fn (array $extra) => url('calendar.php', array_filter(array_merge(
    ['month' => $month, 'view' => $showAll ? 'all' : null],
    $extra
)));

layout_header(t('Kalender'), 'calendar');
?>

<div class="page-head">
    <div>
        <h1><?= t('Kalender') ?></h1>
    </div>
    <div class="actions">
        <a class="btn" href="<?= h(url('calendar_ics.php')) ?>" title="<?= h(t('Gemensamma händelser och dina planerade tider som en .ics-fil, som Outlook kan importera')) ?>">
            <?= t('Exportera till Outlook (.ics)') ?>
        </a>
        <?php if ($isOperator): ?>
            <a class="btn" href="<?= h(url('calendar_events.php')) ?>"><?= t('Gemensamma händelser') ?></a>
        <?php endif; ?>
    </div>
    <?php if ($isOperator): ?>
        <div class="tabs">
            <a href="<?= h($query(['view' => null])) ?>" class="<?= $showAll ? '' : 'active' ?>"><?= t('Mina') ?></a>
            <a href="<?= h($query(['view' => 'all'])) ?>" class="<?= $showAll ? 'active' : '' ?>"><?= t('Alla') ?></a>
        </div>
    <?php endif; ?>
</div>

<div class="calendar-layout">
    <div class="card calendar">
        <div class="calendar-head">
            <a class="btn btn-small" href="<?= h($query(['month' => date('Y-m', strtotime('-1 month', $firstDay))])) ?>" aria-label="<?= t('Föregående månad') ?>">&larr;</a>
            <h2><?= h(mb_convert_case($monthNames[(int) date('n', $firstDay)], MB_CASE_TITLE)) ?> <?= date('Y', $firstDay) ?></h2>
            <a class="btn btn-small" href="<?= h($query(['month' => date('Y-m', strtotime('+1 month', $firstDay))])) ?>" aria-label="<?= t('Nästa månad') ?>">&rarr;</a>
            <?php if ($month !== date('Y-m')): ?>
                <a class="btn btn-small" href="<?= h($query(['month' => date('Y-m')])) ?>"><?= t('Idag') ?></a>
            <?php endif; ?>
        </div>

        <div class="calendar-grid">
            <?php foreach ($weekdays as $weekday): ?>
                <div class="calendar-weekday"><?= h($weekday) ?></div>
            <?php endforeach; ?>

            <?php for ($day = $gridStart; $day <= $gridEnd; $day = strtotime('+1 day', $day)): ?>
                <?php
                $date    = date('Y-m-d', $day);
                $classes = ['calendar-day'];

                if (date('Y-m', $day) !== $month) {
                    $classes[] = 'other-month';
                }

                if ($date === date('Y-m-d')) {
                    $classes[] = 'today';
                }

                if ((int) date('N', $day) >= 6) {
                    $classes[] = 'weekend';
                }
                ?>
                <div class="<?= implode(' ', $classes) ?>">
                    <span class="calendar-date"><?= (int) date('j', $day) ?></span>
                    <?php foreach ($sharedByDay[$date] ?? [] as $event): ?>
                        <a class="calendar-event calendar-shared<?= $event['all_day'] ? ' all-day' : '' ?>"
                           href="<?= h(url('calendar_ics.php', ['event' => (int) $event['id']])) ?>"
                           title="<?= h(CalendarEvents::formatRange($event) . ' · ' . $event['title'] . ($event['description'] ? "\n" . $event['description'] : '') . "\n" . t('Klicka för att lägga till i Outlook')) ?>">
                            <?php if (!$event['all_day'] && substr($event['starts_at'], 0, 10) === $date): ?>
                                <span class="calendar-time"><?= date('H:i', strtotime($event['starts_at'])) ?></span>
                            <?php endif; ?>
                            <?= h($event['title']) ?>
                        </a>
                    <?php endforeach; ?>
                    <?php foreach ($byDay[$date] ?? [] as $event): ?>
                        <a class="calendar-event status-<?= h($event['ticket_status']) ?>"
                           href="<?= h(url('ticket.php', ['id' => $event['ticket_id']])) ?>"
                           title="<?= h(Schedules::formatRange($event['starts_at'], $event['ends_at']) . ' · #' . $event['ticket_id'] . ' ' . Schedules::title($event) . ' · ' . implode(', ', array_column($event['users'], 'name'))) ?>">
                            <span class="calendar-time"><?= date('H:i', strtotime($event['starts_at'])) ?></span>
                            <?= h(Schedules::title($event)) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endfor; ?>
        </div>
    </div>

    <div class="card calendar-upcoming">
        <?php if ($sharedUpcoming): ?>
            <h3><?= t('Gemensamma händelser') ?></h3>
            <ul class="schedule-list shared-list">
                <?php foreach ($sharedUpcoming as $event): ?>
                    <li class="schedule-item">
                        <div class="schedule-when">&#128204; <?= h(CalendarEvents::formatRange($event)) ?></div>
                        <div class="schedule-title"><?= h($event['title']) ?></div>
                        <?php if ($event['description']): ?>
                            <div class="muted small"><?= nl2br(h($event['description'])) ?></div>
                        <?php endif; ?>
                        <a class="small" href="<?= h(url('calendar_ics.php', ['event' => (int) $event['id']])) ?>"><?= t('Lägg till i Outlook') ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <h3><?= t('Kommande två veckor') ?></h3>

        <?php if (!$upcoming): ?>
            <p class="muted"><?= t('Inget planerat.') ?></p>
        <?php else: ?>
            <ul class="schedule-list">
                <?php foreach ($upcoming as $event): ?>
                    <li class="schedule-item">
                        <div class="schedule-when">&#128197; <?= h(Schedules::formatRange($event['starts_at'], $event['ends_at'])) ?></div>
                        <a class="schedule-title" href="<?= h(url('ticket.php', ['id' => $event['ticket_id']])) ?>">
                            #<?= (int) $event['ticket_id'] ?> <?= h(Schedules::title($event)) ?>
                        </a>
                        <div class="schedule-users">
                            <?php foreach ($event['users'] as $scheduledUser): ?>
                                <span class="tag"><?= (int) $scheduledUser['id'] === (int) $user['id'] ? t('Jag') : h($scheduledUser['name']) ?></span>
                            <?php endforeach; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($isOperator): ?>
            <p class="hint"><?= t('Planera en tid från ett ärende med knappen "+ Planera".') ?></p>
        <?php endif; ?>
    </div>
</div>

<?php layout_footer(); ?>
