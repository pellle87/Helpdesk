<?php
/**
 * Skapa fakturautkast i Fortnox av ej fakturerad tid i en period, ett per bolag.
 */
require __DIR__ . '/../src/bootstrap.php';

$user = Auth::requireAdmin();

if (!Fortnox::ready()) {
    flash('error', t('Aktivera Fortnox, koppla och välj en artikel för tid under Administration → Moduler → Fortnox först.'));
    redirect('admin/fortnox.php');
}

// Samma datumkontroll som tidrapporten
$filters = TimeEntries::filters(is_post() ? $_POST : $_GET);
$from    = $filters['from'];
$to      = $filters['to'];
$results = null;

if (is_post()) {
    csrf_check();

    $selected = $_POST['companies'] ?? [];
    $selected = is_array($selected) ? array_values(array_map('strval', $selected)) : [];

    if (!$selected) {
        flash('error', t('Välj minst ett bolag.'));
        redirect('fortnox_invoice.php?' . http_build_query(['from' => $from, 'to' => $to]));
    }

    try {
        $results = Fortnox::createInvoices($from, $to, $selected);
    } catch (FortnoxException $e) {
        flash('error', $e->getMessage());
        redirect('fortnox_invoice.php?' . http_build_query(['from' => $from, 'to' => $to]));
    }
}

$billable       = Fortnox::billable($from, $to);
$withoutCompany = Fortnox::withoutCompany($from, $to);

layout_header(t('Fakturera i Fortnox'), 'reports');
?>

<div class="page-head">
    <div>
        <a href="<?= h(url('time_report.php', ['from' => $from, 'to' => $to])) ?>" class="back-link"><?= t('&larr; Tidrapport') ?></a>
        <h1><?= t('Fakturera i Fortnox') ?></h1>
        <p class="muted">
            <?= h($from . ' – ' . $to) ?>
            <?php if (Fortnox::companyName() !== ''): ?>
                &middot; <?= h(Fortnox::companyName()) ?>
            <?php endif; ?>
        </p>
    </div>
</div>

<?php if ($results !== null): ?>
    <div class="card table-wrap">
        <h3><?= t('Resultat') ?></h3>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Bolag') ?></th>
                    <th class="num"><?= t('Poster') ?></th>
                    <th class="num"><?= t('Tid') ?></th>
                    <th><?= t('Faktura') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($results as $result): ?>
                    <tr>
                        <td><?= h($result['company']) ?></td>
                        <td class="num"><?= (int) $result['count'] ?></td>
                        <td class="num"><?= h(TimeEntries::format((int) $result['minutes'])) ?></td>
                        <td>
                            <?php if ($result['invoice'] !== null): ?>
                                <span class="invoice-result-ok">&#10003; <?= h(t('Utkast {number} skapat', ['number' => $result['invoice']])) ?></span>
                            <?php else: ?>
                                <span class="invoice-result-error"><?= h((string) $result['error']) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="hint"><?= t('Utkasten ligger som ej bokförda fakturor i Fortnox. Granska och skicka dem därifrån.') ?></p>
    </div>
<?php endif; ?>

<form method="get" class="card form">
    <div class="row">
        <div>
            <label for="from"><?= t('Från') ?></label>
            <input type="date" id="from" name="from" value="<?= h($from) ?>">
        </div>
        <div>
            <label for="to"><?= t('Till') ?></label>
            <input type="date" id="to" name="to" value="<?= h($to) ?>">
        </div>
    </div>
    <div class="form-actions">
        <button type="submit" class="btn"><?= t('Visa') ?></button>
    </div>
</form>

<?php if ($withoutCompany > 0): ?>
    <div class="alert alert-info">
        <?= t('{count} tidposter i perioden saknar bolag och kan inte faktureras. Rapportören tillhör inget bolag.', ['count' => $withoutCompany]) ?>
    </div>
<?php endif; ?>

<?php if (!$billable): ?>
    <div class="card empty"><p><?= t('Ingen ofakturerad tid under perioden.') ?></p></div>
<?php else: ?>
    <form method="post" class="card table-wrap confirm"
          data-confirm="<?= h(t('Skapa fakturautkast i Fortnox för de valda bolagen?')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="from" value="<?= h($from) ?>">
        <input type="hidden" name="to" value="<?= h($to) ?>">

        <h3><?= t('Ofakturerad tid') ?></h3>
        <table class="table">
            <thead>
                <tr>
                    <th></th>
                    <th><?= t('Bolag') ?></th>
                    <th><?= t('Kund i Fortnox') ?></th>
                    <th class="num"><?= t('Poster') ?></th>
                    <th class="num"><?= t('Tid') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($billable as $company => $group): ?>
                    <tr>
                        <td>
                            <input type="checkbox" name="companies[]" value="<?= h($company) ?>"
                                   aria-label="<?= h($company) ?>"
                                   <?= $group['customer'] ? 'checked' : 'disabled' ?>>
                        </td>
                        <td><?= h($company) ?></td>
                        <td>
                            <?php if ($group['customer']): ?>
                                <?= h($group['customer']) ?>
                            <?php else: ?>
                                <a href="<?= h(url('admin/fortnox.php')) ?>"><?= t('Välj kund') ?></a>
                            <?php endif; ?>
                        </td>
                        <td class="num"><?= count($group['entries']) ?></td>
                        <td class="num"><?= h(TimeEntries::format((int) $group['minutes'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <p class="hint">
            <?= t('Ett utkast skapas per bolag, med en rad per tidpost: datum, ärendenummer och anteckning. Tidposterna markeras som fakturerade så att de inte kommer med igen.') ?>
        </p>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Skapa fakturautkast') ?></button>
        </div>
    </form>
<?php endif; ?>

<?php layout_footer(); ?>
