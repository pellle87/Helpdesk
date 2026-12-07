<?php
/**
 * Rapporter för operatörer: statistik för en period med export till Excel och PDF.
 */
require __DIR__ . '/../src/bootstrap.php';

$user    = Auth::requireOperator();
$filters = Reports::filters($_GET);
$export  = (string) ($_GET['export'] ?? '');
$report  = Reports::build($filters);
$s       = $report['summary'];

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

    $xlsx->addSheet('Sammanfattning', [
        ['Nyckeltal', 'Värde'],
        ['Period', $filters['from'] . ' – ' . $filters['to']],
        ['Filter', Reports::describe($filters)],
        ['Inskickade ärenden', $s['created']],
        ['Varav klara', $s['done_of_created']],
        ['Klara under perioden (alla)', $s['done_in_period']],
        ['Öppna vid periodens slut', $s['open_at_end']],
        ['Snittid till klart (timmar)', report_hours($s['avg_hours'])],
        ['Mediantid till klart (timmar)', report_hours($s['median_hours'])],
        ['Snittid till första svar (timmar)', report_hours($s['avg_first_hours'])],
        ['Klara inom 24 timmar (%)', $s['within_24h_pct']],
        ['Beställningar', $s['orders']],
        ['Inkomna via mail', $s['via_email']],
        ['Skapad', date('Y-m-d H:i') . ' av ' . $user['name']],
    ], [38, 60]);

    $ticketRows = [[
        '#', 'Ämne', 'Typ', 'Kategori', 'Prioritet', 'Status', 'Rapportör', 'E-post', 'Handläggare',
        'Källa', 'Inskickat', 'Första svar', 'Klart', 'Timmar till första svar', 'Timmar till klart',
        'Orsak', 'Lösning', 'Inlägg',
    ]];

    foreach ($report['tickets'] as $t) {
        $ticketRows[] = [
            (int) $t['id'],
            $t['subject'],
            type_labels()[$t['ticket_type']] ?? $t['ticket_type'],
            $t['category_name'] ?? '',
            priority_label($t['priority']),
            status_label($t['status']),
            $t['requester_name'],
            $t['requester_email'],
            $t['assignee_name'] ?? '',
            ['web' => 'Webben', 'email' => 'Mail', 'operator' => 'Operatör', 'api' => 'API/larm'][$t['source']] ?? $t['source'],
            format_datetime($t['created_at']),
            format_datetime($t['first_response_at']),
            format_datetime($t['done_at']),
            report_hours($t['hours_to_first']),
            report_hours($t['hours_to_done']),
            resolution_label($t['resolution_code']),
            (string) $t['resolution_text'],
            (int) $t['comment_count'],
        ];
    }

    $xlsx->addSheet('Ärenden', $ticketRows, [7, 45, 12, 18, 10, 14, 20, 26, 18, 10, 16, 16, 16, 12, 12, 22, 50, 8]);

    $groupSheet = function (string $title, array $groups, string $label) use ($xlsx) {
        $rows = [[$label, 'Antal', 'Klara', 'Snittid till klart (timmar)']];

        foreach ($groups as $g) {
            $rows[] = [$g['name'], (int) $g['count'], (int) $g['done'], report_hours($g['avg_hours'])];
        }

        $xlsx->addSheet($title, $rows, [32, 10, 10, 26]);
    };

    $groupSheet('Per kategori', $report['by_category'], 'Kategori');
    $groupSheet('Per handläggare', $report['by_assignee'], 'Handläggare');
    $groupSheet('Per prioritet', $report['by_priority'], 'Prioritet');
    $groupSheet('Per orsak', $report['by_resolution'], 'Orsak');
    $groupSheet('Per källa', $report['by_source'], 'Källa');
    $groupSheet('Flest ärenden', $report['by_requester'], 'Rapportör');

    $dayRows = [['Dag/vecka', 'Inskickade', 'Klara']];

    foreach ($report['per_day'] as $d) {
        $dayRows[] = [$d['label'], (int) $d['created'], (int) $d['done']];
    }

    $xlsx->addSheet('Över tid', $dayRows, [14, 12, 10]);

    $orderRows = [['Grupp', 'Artikel', 'Antal', 'Beställningar']];

    foreach ($report['order_items'] as $o) {
        $orderRows[] = [$o['group_name'], $o['item_name'], (int) $o['quantity'], (int) $o['orders']];
    }

    $xlsx->addSheet('Beställda artiklar', $orderRows, [18, 34, 10, 14]);

    $xlsx->download('helpdesk-rapport-' . $filters['from'] . '-' . $filters['to'] . '.xlsx');
}

// ---------------------------------------------------------
// PDF
// ---------------------------------------------------------
if ($export === 'pdf') {
    $pdf = new Pdf(
        config('app.name', 'Helpdesk') . ' – rapport ' . $filters['from'] . ' – ' . $filters['to'],
        Reports::describe($filters) . ' · Skapad ' . date('Y-m-d H:i') . ' av ' . $user['name']
    );

    $pdf->tiles([
        ['Inskickade', (string) $s['created']],
        ['Klara under perioden', (string) $s['done_in_period']],
        ['Öppna vid periodens slut', (string) $s['open_at_end']],
        ['Snittid till klart', Reports::duration($s['avg_hours'])],
        ['Median till klart', Reports::duration($s['median_hours'])],
        ['Snittid till första svar', Reports::duration($s['avg_first_hours'])],
        ['Klara inom 24 tim', $s['within_24h_pct'] === null ? '–' : $s['within_24h_pct'] . ' %'],
    ]);

    // Två diagram bredvid varandra
    $toBars = fn (array $groups) => array_map(fn ($g) => [$g['name'], (int) $g['count']], array_slice($groups, 0, 10));
    $half   = (Pdf::WIDTH - 2 * Pdf::MARGIN - 30) / 2;

    $pdf->ensureSpace(14 * 10 + 50);
    $pdf->heading('Per kategori och per handläggare');
    $leftH  = $pdf->bars($toBars($report['by_category']), $half);
    $pdf->moveDown(-$leftH);
    $rightH = $pdf->bars($toBars($report['by_assignee']), $half, Pdf::MARGIN + $half + 30);
    $pdf->moveDown(-$rightH);
    $pdf->moveDown(max($leftH, $rightH) + 14);

    $pdf->ensureSpace(14 * 10 + 50);
    $pdf->heading('Per prioritet och per orsak');
    $leftH  = $pdf->bars($toBars($report['by_priority']), $half);
    $pdf->moveDown(-$leftH);
    $rightH = $pdf->bars($toBars($report['by_resolution']), $half, Pdf::MARGIN + $half + 30);
    $pdf->moveDown(-$rightH);
    $pdf->moveDown(max($leftH, $rightH) + 14);

    if ($report['order_items']) {
        $pdf->heading('Beställda artiklar');
        $pdf->table(
            ['Grupp', 'Artikel', 'Antal', 'Beställningar'],
            array_map(fn ($o) => [$o['group_name'], $o['item_name'], $o['quantity'], $o['orders']], $report['order_items']),
            [140, 280, 70, 90]
        );
    }

    $pdf->heading('Ärenden (' . count($report['tickets']) . ')');
    $pdf->table(
        ['#', 'Ämne', 'Kategori', 'Prio', 'Status', 'Rapportör', 'Handläggare', 'Inskickat', 'Klart', 'Tid', 'Orsak'],
        array_map(fn ($t) => [
            $t['id'],
            $t['subject'],
            $t['category_name'] ?? '',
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
            <p class="muted">Inga ärenden.</p>
        <?php else: ?>
            <table class="table report-table">
                <thead>
                    <tr>
                        <th><?= h($label) ?></th>
                        <th class="num">Antal</th>
                        <th class="num">Klara</th>
                        <th class="num">Snittid</th>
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

layout_header('Rapporter', 'reports');
?>

<div class="page-head">
    <div>
        <h1>Rapporter</h1>
        <p class="muted"><?= h(Reports::describe($filters)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= h(url('reports.php', array_merge($query, ['export' => 'xlsx']))) ?>">&#128200; Excel</a>
        <a class="btn" href="<?= h(url('reports.php', array_merge($query, ['export' => 'pdf']))) ?>">&#128196; PDF</a>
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
            <label for="from">Från</label>
            <input type="date" id="from" name="from" value="<?= h($filters['from']) ?>">
        </div>
        <div>
            <label for="to">Till</label>
            <input type="date" id="to" name="to" value="<?= h($filters['to']) ?>">
        </div>
        <div>
            <label for="type">Typ</label>
            <select id="type" name="type">
                <option value="">Alla</option>
                <?php foreach (type_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $filters['type'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="category_id">Kategori</label>
            <select id="category_id" name="category_id">
                <option value="">Alla</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int) $cat['id'] ?>" <?= $filters['category_id'] === (int) $cat['id'] ? 'selected' : '' ?>><?= h($cat['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="assigned_to">Handläggare</label>
            <select id="assigned_to" name="assigned_to">
                <option value="">Alla</option>
                <?php foreach ($operators as $op): ?>
                    <option value="<?= (int) $op['id'] ?>" <?= $filters['assigned_to'] === (int) $op['id'] ? 'selected' : '' ?>><?= h($op['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="priority">Prioritet</label>
            <select id="priority" name="priority">
                <option value="">Alla</option>
                <?php foreach (priority_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $filters['priority'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="status">Status</label>
            <select id="status" name="status">
                <option value="">Alla</option>
                <option value="open" <?= $filters['status'] === 'open' ? 'selected' : '' ?>>Öppna</option>
                <option value="done" <?= $filters['status'] === 'done' ? 'selected' : '' ?>>Avklarade</option>
            </select>
        </div>
        <div class="report-filter-button">
            <button type="submit" class="btn btn-primary btn-block">Visa</button>
        </div>
    </div>
</form>

<div class="stats report-stats">
    <div class="stat"><span class="stat-value"><?= $s['created'] ?></span><span class="stat-label">Inskickade</span></div>
    <div class="stat"><span class="stat-value"><?= $s['done_in_period'] ?></span><span class="stat-label">Klara under perioden</span></div>
    <div class="stat"><span class="stat-value"><?= $s['open_at_end'] ?></span><span class="stat-label">Öppna vid periodens slut</span></div>
    <div class="stat"><span class="stat-value"><?= h(Reports::duration($s['avg_hours'])) ?></span><span class="stat-label">Snittid till klart</span></div>
    <div class="stat"><span class="stat-value"><?= h(Reports::duration($s['median_hours'])) ?></span><span class="stat-label">Median till klart</span></div>
    <div class="stat"><span class="stat-value"><?= h(Reports::duration($s['avg_first_hours'])) ?></span><span class="stat-label">Snittid till första svar</span></div>
    <div class="stat"><span class="stat-value"><?= $s['within_24h_pct'] === null ? '–' : $s['within_24h_pct'] . ' %' ?></span><span class="stat-label">Klara inom 24 tim</span></div>
    <div class="stat"><span class="stat-value"><?= $s['orders'] ?></span><span class="stat-label">Beställningar</span></div>
</div>

<div class="card">
    <h3>Inskickade och klara över tid</h3>
    <div class="report-timeline">
        <?php foreach ($report['per_day'] as $d): ?>
            <div class="report-day" title="<?= h($d['label']) ?>: <?= (int) $d['created'] ?> inskickade, <?= (int) $d['done'] ?> klara">
                <span class="bar-created" style="height: <?= round($d['created'] / $maxDay * 100) ?>%"></span>
                <span class="bar-done" style="height: <?= round($d['done'] / $maxDay * 100) ?>%"></span>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="report-legend small muted">
        <span><i class="legend-created"></i> Inskickade</span>
        <span><i class="legend-done"></i> Klara</span>
        <span><?= h($report['per_day'][0]['label'] ?? '') ?> – <?= h(end($report['per_day'])['label'] ?? '') ?></span>
    </div>
</div>

<div class="report-grid">
    <?php report_group_table('Per kategori', $report['by_category'], 'Kategori'); ?>
    <?php report_group_table('Per handläggare', $report['by_assignee'], 'Handläggare'); ?>
    <?php report_group_table('Per prioritet', $report['by_priority'], 'Prioritet'); ?>
    <?php report_group_table('Per orsak (avklarade)', $report['by_resolution'], 'Orsak'); ?>
    <?php report_group_table('Per källa', $report['by_source'], 'Källa'); ?>
    <?php report_group_table('Flest ärenden', $report['by_requester'], 'Rapportör'); ?>
</div>

<?php if ($report['order_items']): ?>
    <div class="card table-wrap">
        <h3>Beställda artiklar</h3>
        <table class="table">
            <thead>
                <tr>
                    <th>Grupp</th>
                    <th>Artikel</th>
                    <th class="num">Antal</th>
                    <th class="num">Beställningar</th>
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
    Underlaget är ärenden som skickades in under perioden. "Klara under perioden" räknar alla ärenden som blev
    lösta eller stängda under perioden, oavsett när de skickades in. Excel-filen innehåller alla ärenden med tider,
    orsak och lösning, och ett blad per gruppering.
</p>

<?php layout_footer(); ?>
