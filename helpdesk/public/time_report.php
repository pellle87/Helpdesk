<?php
/**
 * Tidrapport: tid som operatörer lagt på ärenden, per bolag och operatör, med kommentarer.
 * Underlag för debitering, med export till Excel och PDF.
 */
require __DIR__ . '/../src/bootstrap.php';

$user = Auth::requireOperator();

if (!TimeEntries::enabled()) {
    http_response_code(404);
    layout_header(t('Tidrapport'), 'reports');
    echo '<div class="card empty"><p>' . h(t('Tidrapportering är avaktiverad under Administration → Moduler.')) . '</p></div>';
    layout_footer();
    exit;
}

$filters = TimeEntries::filters($_GET);
$report  = TimeEntries::report($filters);
$export  = (string) ($_GET['export'] ?? '');

// Beskrivning av urvalet, används på sidan och i exporterna
$describe = $filters['from'] . ' – ' . $filters['to'];

if ($filters['company'] !== '') {
    $describe .= ' · ' . ($filters['company'] === '-' ? t('Inget bolag') : $filters['company']);
}

if ($filters['user_id']) {
    $describe .= ' · ' . (string) DB::value('SELECT name FROM users WHERE id = ?', [$filters['user_id']]);
}

/**
 * Raderna grupperade per bolag.
 */
$groups = [];

foreach ($report['rows'] as $row) {
    $groups[$row['company'] ?: t('Inget bolag')][] = $row;
}

// ---------------------------------------------------------
// Excel
// ---------------------------------------------------------
if ($export === 'xlsx') {
    $xlsx = new Xlsx();

    $summary = [[t('Bolag'), t('Timmar')]];

    foreach ($report['by_company'] as $company => $minutes) {
        $summary[] = [$company, TimeEntries::hours($minutes)];
    }

    $summary[] = [t('Totalt'), TimeEntries::hours($report['total'])];
    $xlsx->addSheet(t('Per bolag'), $summary, [36, 12]);

    $details = [[t('Datum'), t('Bolag'), t('Ärende'), t('Ämne'), t('Rapportör'), t('Operatör'), t('Timmar'), t('Anteckning'), t('Faktura')]];

    foreach ($report['rows'] as $row) {
        $details[] = [
            $row['work_date'],
            $row['company'] ?: t('Inget bolag'),
            (int) $row['ticket_id'],
            $row['subject'],
            $row['requester_name'],
            $row['user_name'] ?? '',
            TimeEntries::hours((int) $row['minutes']),
            $row['note'],
            $row['fortnox_invoice'] === 'pending' ? '' : (string) $row['fortnox_invoice'],
        ];
    }

    $xlsx->addSheet(t('Detaljer'), $details, [12, 26, 9, 40, 22, 22, 9, 70, 10]);

    $people = [[t('Operatör'), t('Timmar')]];

    foreach ($report['by_user'] as $name => $minutes) {
        $people[] = [$name, TimeEntries::hours($minutes)];
    }

    $xlsx->addSheet(t('Per operatör'), $people, [30, 12]);
    $xlsx->download('tidrapport-' . $filters['from'] . '-' . $filters['to'] . '.xlsx');
}

// ---------------------------------------------------------
// PDF: ett avsnitt per bolag med summa
// ---------------------------------------------------------
if ($export === 'pdf') {
    $pdf = new Pdf(
        config('app.name', 'Helpdesk') . ' – ' . t('Tidrapport') . ' ' . $filters['from'] . ' – ' . $filters['to'],
        $describe . ' · ' . t('Skapad {date} av {name}', ['date' => date('Y-m-d H:i'), 'name' => $user['name']])
    );

    $tiles = [[t('Totalt'), TimeEntries::format($report['total'])]];

    foreach (array_slice($report['by_company'], 0, 6, true) as $company => $minutes) {
        $tiles[] = [$company, TimeEntries::format($minutes)];
    }

    $pdf->tiles($tiles);

    foreach ($groups as $company => $rows) {
        $minutes = array_sum(array_column($rows, 'minutes'));

        $pdf->heading($company . ' – ' . TimeEntries::format((int) $minutes));
        $pdf->table(
            [t('Datum'), '#', t('Ämne'), t('Operatör'), t('Tid'), t('Anteckning')],
            array_map(fn ($row) => [
                $row['work_date'],
                $row['ticket_id'],
                $row['subject'],
                $row['user_name'] ?? '',
                TimeEntries::format((int) $row['minutes']),
                $row['note'],
            ], $rows),
            [58, 32, 170, 90, 44, Pdf::WIDTH - 2 * Pdf::MARGIN - 394],
            8,
            [5]
        );
    }

    $pdf->download('tidrapport-' . $filters['from'] . '-' . $filters['to'] . '.pdf');
}

// ---------------------------------------------------------
// Sidan
// ---------------------------------------------------------
$query     = array_filter($filters, fn ($v) => $v !== '' && $v !== 0);
$operators = Users::operators();

layout_header(t('Tidrapport'), 'reports');
?>

<div class="page-head">
    <div>
        <a href="<?= h(url('reports.php')) ?>" class="back-link"><?= t('&larr; Rapporter') ?></a>
        <h1><?= t('Tidrapport') ?></h1>
        <p class="muted"><?= h($describe) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= h(url('time_report.php', array_merge($query, ['export' => 'xlsx']))) ?>"><?= t('&#128200; Excel') ?></a>
        <a class="btn" href="<?= h(url('time_report.php', array_merge($query, ['export' => 'pdf']))) ?>"><?= t('&#128196; PDF') ?></a>
        <?php if ($user['role'] === 'admin' && Fortnox::ready()): ?>
            <a class="btn btn-primary" href="<?= h(url('fortnox_invoice.php', ['from' => $filters['from'], 'to' => $filters['to']])) ?>">
                <?= t('Fakturera i Fortnox') ?>
            </a>
        <?php endif; ?>
    </div>
</div>

<form method="get" class="card form report-filters">
    <div class="report-presets">
        <?php foreach (Reports::presets() as $key => $label): ?>
            <a href="<?= h(url('time_report.php', array_merge(array_diff_key($query, ['from' => 1, 'to' => 1]), ['preset' => $key]))) ?>"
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
            <label for="company"><?= t('Bolag') ?></label>
            <select id="company" name="company">
                <option value=""><?= t('Alla') ?></option>
                <?php foreach (TimeEntries::companies() as $company): ?>
                    <option value="<?= h($company) ?>" <?= $filters['company'] === $company ? 'selected' : '' ?>><?= h($company) ?></option>
                <?php endforeach; ?>
                <option value="-" <?= $filters['company'] === '-' ? 'selected' : '' ?>><?= t('Inget bolag') ?></option>
            </select>
        </div>
        <div>
            <label for="user_id"><?= t('Operatör') ?></label>
            <select id="user_id" name="user_id">
                <option value=""><?= t('Alla') ?></option>
                <?php foreach ($operators as $op): ?>
                    <option value="<?= (int) $op['id'] ?>" <?= $filters['user_id'] === (int) $op['id'] ? 'selected' : '' ?>><?= h($op['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="report-filter-button">
            <button type="submit" class="btn btn-primary btn-block"><?= t('Visa') ?></button>
        </div>
    </div>
</form>

<div class="stats report-stats">
    <div class="stat"><span class="stat-value"><?= h(TimeEntries::format($report['total'])) ?></span><span class="stat-label"><?= t('Totalt') ?></span></div>
    <div class="stat"><span class="stat-value"><?= count($report['rows']) ?></span><span class="stat-label"><?= t('Poster') ?></span></div>
    <div class="stat"><span class="stat-value"><?= count(array_unique(array_column($report['rows'], 'ticket_id'))) ?></span><span class="stat-label"><?= t('Ärenden') ?></span></div>
</div>

<?php if (!$report['rows']): ?>
    <div class="card empty"><p><?= t('Ingen tid registrerad under perioden.') ?></p></div>
<?php else: ?>
    <div class="grid-2">
        <div class="card table-wrap">
            <h3><?= t('Per bolag') ?></h3>
            <table class="table">
                <thead>
                    <tr>
                        <th><?= t('Bolag') ?></th>
                        <th class="num"><?= t('Tid') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($report['by_company'] as $company => $minutes): ?>
                        <tr>
                            <td><?= h($company) ?></td>
                            <td class="num"><?= h(TimeEntries::format($minutes)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="card table-wrap">
            <h3><?= t('Per operatör') ?></h3>
            <table class="table">
                <thead>
                    <tr>
                        <th><?= t('Operatör') ?></th>
                        <th class="num"><?= t('Tid') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($report['by_user'] as $name => $minutes): ?>
                        <tr>
                            <td><?= h($name) ?></td>
                            <td class="num"><?= h(TimeEntries::format($minutes)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php foreach ($groups as $company => $rows): ?>
        <div class="card table-wrap time-group">
            <div class="card-head">
                <h3><?= h($company) ?></h3>
                <strong><?= h(TimeEntries::format((int) array_sum(array_column($rows, 'minutes')))) ?></strong>
            </div>
            <table class="table">
                <thead>
                    <tr>
                        <th><?= t('Datum') ?></th>
                        <th><?= t('Ärende') ?></th>
                        <th><?= t('Operatör') ?></th>
                        <th class="num"><?= t('Tid') ?></th>
                        <th><?= t('Anteckning') ?></th>
                        <th><?= t('Faktura') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td class="nowrap"><?= h($row['work_date']) ?></td>
                            <td>
                                <a href="<?= h(url('ticket.php', ['id' => (int) $row['ticket_id']])) ?>">#<?= (int) $row['ticket_id'] ?></a>
                                <?= h($row['subject']) ?>
                                <div class="muted small"><?= h($row['requester_name']) ?></div>
                            </td>
                            <td><?= h($row['user_name'] ?? '') ?></td>
                            <td class="num nowrap"><?= h(TimeEntries::format((int) $row['minutes'])) ?></td>
                            <td><?= h($row['note']) ?></td>
                            <td class="nowrap">
                                <?php if ($row['fortnox_invoice'] === null): ?>
                                    <span class="muted">–</span>
                                <?php elseif ($row['fortnox_invoice'] === 'pending'): ?>
                                    <?= t('Pågår') ?>
                                <?php else: ?>
                                    <?= h($row['fortnox_invoice']) ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php layout_footer(); ?>
