<?php
/**
 * Administration → Moduler → Tidrapportering.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_modules.php';

Auth::requireAdmin();

module_toggle_handle('time', 'admin/module_time.php');

module_page_start('time', t('Tidrapportering'));

$minutesThisMonth = (int) DB::value(
    'SELECT COALESCE(SUM(minutes), 0) FROM time_entries WHERE work_date >= ?',
    [date('Y-m-01')]
);
?>

<div class="card">
    <h3><?= t('Så fungerar det') ?></h3>
    <dl class="details">
        <dt><?= t('På ärendet') ?></dt>
        <dd><?= t('Operatörer lägger till en eller flera tidrader med tid, datum och anteckning i kortet Tid.') ?></dd>
        <dt><?= t('Bolag') ?></dt>
        <dd><?= t('Tiden kopplas till rapportörens bolag när den registreras.') ?></dd>
        <dt><?= t('Rapport') ?></dt>
        <dd>
            <?= t('Rapporter → Tidrapport visar tid per bolag och operatör med anteckningar, och kan exporteras till Excel och PDF.') ?>
            <?php if (TimeEntries::enabled()): ?>
                <a href="<?= h(url('time_report.php')) ?>"><?= t('Öppna tidrapporten') ?></a>
            <?php endif; ?>
        </dd>
        <dt><?= t('Denna månad') ?></dt>
        <dd><?= h(TimeEntries::format($minutesThisMonth)) ?></dd>
    </dl>
    <p class="hint">
        <?= t('När modulen är avaktiverad döljs tidkortet och tidrapporten, men redan registrerad tid finns kvar.') ?>
    </p>
</div>

<?php layout_footer(); ?>
