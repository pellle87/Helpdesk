<?php
/**
 * Rapporter för administratörer: statistik för en period med export till Excel och PDF.
 */
require __DIR__ . '/../src/bootstrap.php';

$user = Auth::requireLogin();

if (!Access::can($user, 'reports')) {
    http_response_code(403);
    layout_header(t('Rapporter'));
    echo '<div class="card empty"><p>' . h(t('Du har inte behörighet till rapporterna.')) . '</p></div>';
    layout_footer();
    exit;
}

$filters = Reports::filters($_GET);

// Chefer och andra utan supportroll ser bara sina medarbetares ärenden
$filters['requesters'] = Access::reportScope($user);
$export  = (string) ($_GET['export'] ?? '');
$report  = Reports::build($filters);
$s       = $report['summary'];
$sla     = $report['sla'];

/**
 * Tid i timmar som tal med en decimal (för Excel), eller tomt.
 */
function report_hours(?float $hours): ?float
{
    return $hours === null ? null : round($hours, 1);
}

// ---------------------------------------------------------
// Excel
// ---------------------------------------------------------
if ($export === 'xlsx') {
    $xlsx = new Xlsx();

    $xlsx->addSheet(t('Sammanfattning'), [
        [t('Nyckeltal'), t('Värde')],
        [t('Period'), $filters['from'] . ' – ' . $filters['to']],
        [t('Filter'), Reports::describe($filters)],
        [t('Inskickade ärenden'), $s['created']],
        [t('Varav klara'), $s['done_of_created']],
        [t('Klara under perioden (alla)'), $s['done_in_period']],
        [t('Öppna vid periodens slut'), $s['open_at_end']],
        [t('Snittid till klart (timmar)'), report_hours($s['avg_hours'])],
        [t('Mediantid till klart (timmar)'), report_hours($s['median_hours'])],
        [t('Snittid till första svar (timmar)'), report_hours($s['avg_first_hours'])],
        [t('Klara inom 24 timmar (%)'), $s['within_24h_pct']],
        [t('Beställningar'), $s['orders']],
        [t('Inkomna via mail'), $s['via_email']],
        ...($sla ? [
            [t('Första svar inom mål'), Sla::rateText($sla['first'])],
            [t('Löst inom mål'), Sla::rateText($sla['resolve'])],
        ] : []),
        [t('Skapad'), date('Y-m-d H:i') . ' av ' . $user['name']],
    ], [38, 60]);

    $ticketRows = [[
        '#', t('Ämne'), t('Typ'), t('Kategori'), t('Prioritet'), t('Status'), t('Rapportör'), t('E-post'), t('Handläggare'),
        t('Källa'), t('Inskickat'), t('Första svar'), t('Klart'), t('Timmar till första svar'), t('Timmar till klart'),
        t('Orsak'), t('Lösning'), t('Inlägg'), t('Första svar inom mål'), t('Löst inom mål'),
    ]];

    foreach ($report['tickets'] as $t) {
        $ticketRows[] = [
            (int) $t['id'],
            $t['subject'],
            type_labels()[$t['ticket_type']] ?? $t['ticket_type'],
            $t['category_names'] ?? '',
            priority_label($t['priority']),
            status_label($t['status']),
            $t['requester_name'],
            $t['requester_email'],
            $t['assignee_name'] ?? '',
            ['web' => t('Webben'), 'email' => t('Mail'), 'operator' => t('Operatör'), 'api' => 'API/larm'][$t['source']] ?? $t['source'],
            format_datetime($t['created_at']),
            format_datetime($t['first_response_at']),
            format_datetime($t['done_at']),
            report_hours($t['hours_to_first']),
            report_hours($t['hours_to_done']),
            resolution_label($t['resolution_code']),
            (string) $t['resolution_text'],
            (int) $t['comment_count'],
            $sla && Sla::applies($t) ? Sla::stateText(Sla::status($t)['first']['state']) : '',
            $sla && Sla::applies($t) ? Sla::stateText(Sla::status($t)['resolve']['state']) : '',
        ];
    }

    $xlsx->addSheet(t('Ärenden'), $ticketRows, [7, 45, 12, 18, 10, 14, 20, 26, 18, 10, 16, 16, 16, 12, 12, 22, 50, 8, 14, 14]);

    if ($sla) {
        $slaRows = [[t('Prioritet'), t('Första svar inom mål'), t('Första svar pågår'), t('Löst inom mål'), t('Lösning pågår')]];

        foreach ($sla['priorities'] as $priority => $counts) {
            $slaRows[] = [
                priority_label($priority),
                Sla::rateText($counts['first']),
                $counts['first']['open'],
                Sla::rateText($counts['resolve']),
                $counts['resolve']['open'],
            ];
        }

        $slaRows[] = [t('Totalt'), Sla::rateText($sla['first']), $sla['first']['open'], Sla::rateText($sla['resolve']), $sla['resolve']['open']];

        $xlsx->addSheet(t('Svarstider'), $slaRows, [14, 22, 16, 22, 16]);
    }

    $groupSheet = function (string $title, array $groups, string $label) use ($xlsx) {
        $rows = [[$label, t('Antal'), t('Klara'), t('Snittid till klart (timmar)')]];

        foreach ($groups as $g) {
            $rows[] = [$g['name'], (int) $g['count'], (int) $g['done'], report_hours($g['avg_hours'])];
        }

        $xlsx->addSheet($title, $rows, [32, 10, 10, 26]);
    };

    $groupSheet(t('Per kategori'), $report['by_category'], t('Kategori'));
    $groupSheet(t('Per handläggare'), $report['by_assignee'], t('Handläggare'));
    $groupSheet(t('Per prioritet'), $report['by_priority'], t('Prioritet'));
    $groupSheet(t('Per orsak'), $report['by_resolution'], t('Orsak'));
    $groupSheet(t('Per källa'), $report['by_source'], t('Källa'));
    $groupSheet(t('Flest ärenden'), $report['by_requester'], t('Rapportör'));

    $dayRows = [['Dag/vecka', t('Inskickade'), t('Klara')]];

    foreach ($report['per_day'] as $d) {
        $dayRows[] = [$d['label'], (int) $d['created'], (int) $d['done']];
    }

    $xlsx->addSheet(t('Över tid'), $dayRows, [14, 12, 10]);

    $orderRows = [[t('Grupp'), t('Artikel'), t('Antal'), t('Beställningar')]];

    foreach ($report['order_items'] as $o) {
        $orderRows[] = [$o['group_name'], $o['item_name'], (int) $o['quantity'], (int) $o['orders']];
    }

    $xlsx->addSheet(t('Beställda artiklar'), $orderRows, [18, 34, 10, 14]);

    $xlsx->download('helpdesk-rapport-' . $filters['from'] . '-' . $filters['to'] . '.xlsx');
}

// ---------------------------------------------------------
// PDF
// ---------------------------------------------------------
if ($export === 'pdf') {
    $pdf = new Pdf(
        config('app.name', 'Helpdesk') . t(' – rapport ') . $filters['from'] . ' – ' . $filters['to'],
        Reports::describe($filters) . t(' · Skapad ') . date('Y-m-d H:i') . ' av ' . $user['name']
    );

    $pdf->tiles([
        [t('Inskickade'), (string) $s['created']],
        [t('Klara under perioden'), (string) $s['done_in_period']],
        [t('Öppna vid periodens slut'), (string) $s['open_at_end']],
        [t('Snittid till klart'), Reports::duration($s['avg_hours'])],
        [t('Median till klart'), Reports::duration($s['median_hours'])],
        [t('Snittid till första svar'), Reports::duration($s['avg_first_hours'])],
        [t('Klara inom 24 tim'), $s['within_24h_pct'] === null ? '–' : $s['within_24h_pct'] . ' %'],
    ]);

    if ($sla) {
        $pdf->heading(t('Svarstider (SLA)'));
        $pdf->tiles([
            [t('Första svar inom mål'), Sla::rate($sla['first']) === null ? '–' : Sla::rate($sla['first']) . ' %'],
            [t('Löst inom mål'), Sla::rate($sla['resolve']) === null ? '–' : Sla::rate($sla['resolve']) . ' %'],
        ]);
        $pdf->table(
            [t('Prioritet'), t('Första svar inom mål'), t('Pågår'), t('Löst inom mål'), t('Pågår')],
            array_merge(
                array_map(fn ($priority, $counts) => [
                    priority_label($priority),
                    Sla::rateText($counts['first']),
                    $counts['first']['open'],
                    Sla::rateText($counts['resolve']),
                    $counts['resolve']['open'],
                ], array_keys($sla['priorities']), $sla['priorities']),
                [[t('Totalt'), Sla::rateText($sla['first']), $sla['first']['open'], Sla::rateText($sla['resolve']), $sla['resolve']['open']]]
            ),
            [120, 150, 70, 150, 70]
        );
    }

    // Två diagram bredvid varandra
    $toBars = fn (array $groups) => array_map(fn ($g) => [$g['name'], (int) $g['count']], array_slice($groups, 0, 10));
    $half   = (Pdf::WIDTH - 2 * Pdf::MARGIN - 30) / 2;

    $pdf->ensureSpace(14 * 10 + 50);
    $pdf->heading(t('Per kategori och per handläggare'));
    $leftH  = $pdf->bars($toBars($report['by_category']), $half);
    $pdf->moveDown(-$leftH);
    $rightH = $pdf->bars($toBars($report['by_assignee']), $half, Pdf::MARGIN + $half + 30);
    $pdf->moveDown(-$rightH);
    $pdf->moveDown(max($leftH, $rightH) + 14);

    $pdf->ensureSpace(14 * 10 + 50);
    $pdf->heading(t('Per prioritet och per orsak'));
    $leftH  = $pdf->bars($toBars($report['by_priority']), $half);
    $pdf->moveDown(-$leftH);
    $rightH = $pdf->bars($toBars($report['by_resolution']), $half, Pdf::MARGIN + $half + 30);
    $pdf->moveDown(-$rightH);
    $pdf->moveDown(max($leftH, $rightH) + 14);

    if ($report['order_items']) {
        $pdf->heading(t('Beställda artiklar'));
        $pdf->table(
            [t('Grupp'), t('Artikel'), t('Antal'), t('Beställningar')],
            array_map(fn ($o) => [$o['group_name'], $o['item_name'], $o['quantity'], $o['orders']], $report['order_items']),
            [140, 280, 70, 90]
        );
    }

    $pdf->heading(t('Ärenden (') . count($report['tickets']) . ')');
    $pdf->table(
        ['#', t('Ämne'), t('Kategori'), t('Prio'), t('Status'), t('Rapportör'), t('Handläggare'), t('Inskickat'), t('Klart'), t('Tid'), t('Orsak')],
        array_map(fn ($t) => [
            $t['id'],
            $t['subject'],
            $t['category_names'] ?? '',
            priority_label($t['priority']),
            status_label($t['status']),
            $t['requester_name'],
            $t['assignee_name'] ?? '',
            date('Y-m-d', strtotime($t['created_at'])),
            $t['done_at'] ? date('Y-m-d', strtotime($t['done_at'])) : '',
            Reports::duration($t['hours_to_done']),
            resolution_label($t['resolution_code']),
        ], $report['tickets']),
        [30, 170, 80, 44, 58, 76, 72, 56, 56, 52, 76]
    );

    $pdf->download('helpdesk-rapport-' . $filters['from'] . '-' . $filters['to'] . '.pdf');
}

// ---------------------------------------------------------
// Sidan
// ---------------------------------------------------------
$categories = DB::all('SELECT id, name FROM categories ORDER BY sort_order, name');
$operators  = Users::operators();
$query      = array_filter($filters, fn ($v) => $v !== '' && $v !== 0);

/**
 * Tabell med staplar för en gruppering.
 */
function report_group_table(string $title, array $groups, string $label): void
{
    $max = max(1, ...array_map(fn ($g) => $g['count'], $groups ?: [['count' => 1]]));
    ?>
    <div class="card report-group">
        <h3><?= h($title) ?></h3>
        <?php if (!$groups): ?>
            <p class="muted"><?= t('Inga ärenden.') ?></p>
        <?php else: ?>
            <table class="table report-table">
                <thead>
                    <tr>
                        <th><?= h($label) ?></th>
                        <th class="num"><?= t('Antal') ?></th>
                        <th class="num"><?= t('Klara') ?></th>
                        <th class="num"><?= t('Snittid') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($groups as $g): ?>
                        <tr>
                            <td>
                                <?= h($g['name']) ?>
                                <div class="report-bar"><span style="width: <?= round($g['count'] / $max * 100) ?>%"></span></div>
                            </td>
                            <td class="num"><?= (int) $g['count'] ?></td>
                            <td class="num"><?= (int) $g['done'] ?></td>
                            <td class="num nowrap" data-sort="<?= h((string) ($g['avg_hours'] ?? '')) ?>"><?= h(Reports::duration($g['avg_hours'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}

$maxDay = max(1, ...array_map(fn ($d) => max($d['created'], $d['done']), $report['per_day'] ?: [['created' => 1, 'done' => 0]]));

layout_header(t('Rapporter'), 'reports');
?>

<div class="page-head">
    <div>
        <h1><?= t('Rapporter') ?></h1>
        <p class="muted"><?= h(Reports::describe($filters)) ?></p>
    </div>
    <div class="actions">
        <?php if (Auth::isOperator($user) && TimeEntries::enabled()): ?>
            <a class="btn" href="<?= h(url('time_report.php', array_intersect_key($query, ['preset' => 1, 'from' => 1, 'to' => 1]))) ?>"><?= t('&#9201; Tidrapport') ?></a>
        <?php endif; ?>
        <a class="btn" href="<?= h(url('reports.php', array_merge($query, ['export' => 'xlsx']))) ?>"><?= t('&#128200; Excel') ?></a>
        <a class="btn" href="<?= h(url('reports.php', array_merge($query, ['export' => 'pdf']))) ?>"><?= t('&#128196; PDF') ?></a>
    </div>
</div>

<form method="get" class="card form report-filters">
    <div class="report-presets">
        <?php foreach (Reports::presets() as $key => $label): ?>
            <a href="<?= h(url('reports.php', array_merge(array_diff_key($query, ['from' => 1, 'to' => 1]), ['preset' => $key]))) ?>"
               class="chip <?= $filters['preset'] === $key ? 'active' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </div>

    <div class="report-filter-grid">
        <div>
            <label for="from"><?= t('Från') ?></label>
            <input type="date" id="from" name="from" value="<?= h($filters['from']) ?>">
        </div>
        <div>
            <label for="to"><?= t('Till') ?></label>
            <input type="date" id="to" name="to" value="<?= h($filters['to']) ?>">
        </div>
        <div>
            <label for="type"><?= t('Typ') ?></label>
            <select id="type" name="type">
                <option value=""><?= t('Alla') ?></option>
                <?php foreach (type_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $filters['type'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="category_id"><?= t('Kategori') ?></label>
            <select id="category_id" name="category_id">
                <option value=""><?= t('Alla') ?></option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int) $cat['id'] ?>" <?= $filters['category_id'] === (int) $cat['id'] ? 'selected' : '' ?>><?= h($cat['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="assigned_to"><?= t('Handläggare') ?></label>
            <select id="assigned_to" name="assigned_to">
                <option value=""><?= t('Alla') ?></option>
                <?php foreach ($operators as $op): ?>
                    <option value="<?= (int) $op['id'] ?>" <?= $filters['assigned_to'] === (int) $op['id'] ? 'selected' : '' ?>><?= h($op['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="priority"><?= t('Prioritet') ?></label>
            <select id="priority" name="priority">
                <option value=""><?= t('Alla') ?></option>
                <?php foreach (priority_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $filters['priority'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="status"><?= t('Status') ?></label>
            <select id="status" name="status">
                <option value=""><?= t('Alla') ?></option>
                <option value="open" <?= $filters['status'] === 'open' ? 'selected' : '' ?>><?= t('Öppna') ?></option>
                <option value="done" <?= $filters['status'] === 'done' ? 'selected' : '' ?>><?= t('Avklarade') ?></option>
            </select>
        </div>
        <div class="report-filter-button">
            <button type="submit" class="btn btn-primary btn-block"><?= t('Visa') ?></button>
        </div>
    </div>
</form>

<div class="stats report-stats">
    <div class="stat"><span class="stat-value"><?= $s['created'] ?></span><span class="stat-label"><?= t('Inskickade') ?></span></div>
    <div class="stat"><span class="stat-value"><?= $s['done_in_period'] ?></span><span class="stat-label"><?= t('Klara under perioden') ?></span></div>
    <div class="stat"><span class="stat-value"><?= $s['open_at_end'] ?></span><span class="stat-label"><?= t('Öppna vid periodens slut') ?></span></div>
    <div class="stat"><span class="stat-value"><?= h(Reports::duration($s['avg_hours'])) ?></span><span class="stat-label"><?= t('Snittid till klart') ?></span></div>
    <div class="stat"><span class="stat-value"><?= h(Reports::duration($s['median_hours'])) ?></span><span class="stat-label"><?= t('Median till klart') ?></span></div>
    <div class="stat"><span class="stat-value"><?= h(Reports::duration($s['avg_first_hours'])) ?></span><span class="stat-label"><?= t('Snittid till första svar') ?></span></div>
    <div class="stat"><span class="stat-value"><?= $s['within_24h_pct'] === null ? '–' : $s['within_24h_pct'] . ' %' ?></span><span class="stat-label"><?= t('Klara inom 24 tim') ?></span></div>
    <div class="stat"><span class="stat-value"><?= $s['orders'] ?></span><span class="stat-label"><?= t('Beställningar') ?></span></div>
    <?php if ($sla): ?>
        <div class="stat"><span class="stat-value"><?= Sla::rate($sla['first']) === null ? '–' : Sla::rate($sla['first']) . ' %' ?></span><span class="stat-label"><?= t('Första svar inom mål') ?></span></div>
        <div class="stat"><span class="stat-value"><?= Sla::rate($sla['resolve']) === null ? '–' : Sla::rate($sla['resolve']) . ' %' ?></span><span class="stat-label"><?= t('Löst inom mål') ?></span></div>
    <?php endif; ?>
</div>

<?php if ($sla): ?>
    <div class="card table-wrap">
        <h3><?= t('Svarstider (SLA)') ?></h3>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Prioritet') ?></th>
                    <th><?= t('Första svar inom mål') ?></th>
                    <th class="num"><?= t('Pågår') ?></th>
                    <th><?= t('Löst inom mål') ?></th>
                    <th class="num"><?= t('Pågår') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($sla['priorities'] as $priority => $counts): ?>
                    <tr>
                        <td><?= priority_badge($priority) ?></td>
                        <td><?= h(Sla::rateText($counts['first'])) ?></td>
                        <td class="num"><?= (int) $counts['first']['open'] ?></td>
                        <td><?= h(Sla::rateText($counts['resolve'])) ?></td>
                        <td class="num"><?= (int) $counts['resolve']['open'] ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td><strong><?= t('Totalt') ?></strong></td>
                    <td><strong><?= h(Sla::rateText($sla['first'])) ?></strong></td>
                    <td class="num"><?= (int) $sla['first']['open'] ?></td>
                    <td><strong><?= h(Sla::rateText($sla['resolve'])) ?></strong></td>
                    <td class="num"><?= (int) $sla['resolve']['open'] ?></td>
                </tr>
            </tbody>
        </table>
        <p class="hint"><?= t('Ärenden som skickades in under perioden. Pågående som redan passerat målet räknas som missade.') ?></p>
    </div>
<?php endif; ?>

<div class="card">
    <h3><?= t('Inskickade och klara över tid') ?></h3>
    <div class="report-timeline">
        <?php foreach ($report['per_day'] as $d): ?>
            <div class="report-day" title="<?= h($d['label']) ?>: <?= h(t('{created} inskickade, {done} klara', ['created' => (int) $d['created'], 'done' => (int) $d['done']])) ?>">
                <span class="bar-created" style="height: <?= round($d['created'] / $maxDay * 100) ?>%"></span>
                <span class="bar-done" style="height: <?= round($d['done'] / $maxDay * 100) ?>%"></span>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="report-legend small muted">
        <span><i class="legend-created"></i> <?= t('Inskickade') ?></span>
        <span><i class="legend-done"></i> <?= t('Klara') ?></span>
        <span><?= h($report['per_day'][0]['label'] ?? '') ?> – <?= h(end($report['per_day'])['label'] ?? '') ?></span>
    </div>
</div>

<div class="report-grid">
    <?php report_group_table(t('Per kategori'), $report['by_category'], t('Kategori')); ?>
    <?php report_group_table(t('Per handläggare'), $report['by_assignee'], t('Handläggare')); ?>
    <?php report_group_table(t('Per prioritet'), $report['by_priority'], t('Prioritet')); ?>
    <?php report_group_table(t('Per orsak (avklarade)'), $report['by_resolution'], t('Orsak')); ?>
    <?php report_group_table(t('Per källa'), $report['by_source'], t('Källa')); ?>
    <?php report_group_table(t('Flest ärenden'), $report['by_requester'], t('Rapportör')); ?>
</div>

<?php if ($report['order_items']): ?>
    <div class="card table-wrap">
        <h3><?= t('Beställda artiklar') ?></h3>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Grupp') ?></th>
                    <th><?= t('Artikel') ?></th>
                    <th class="num"><?= t('Antal') ?></th>
                    <th class="num"><?= t('Beställningar') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($report['order_items'] as $o): ?>
                    <tr>
                        <td class="muted"><?= h($o['group_name']) ?></td>
                        <td><?= h($o['item_name']) ?></td>
                        <td class="num"><?= (int) $o['quantity'] ?></td>
                        <td class="num"><?= (int) $o['orders'] ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<p class="hint">
    <?= t('Underlaget är ärenden som skickades in under perioden. "Klara under perioden" räknar alla ärenden som blev
    lösta eller stängda under perioden, oavsett när de skickades in. Excel-filen innehåller alla ärenden med tider,
    orsak och lösning, och ett blad per gruppering.') ?>
</p>

<?php layout_footer(); ?>
