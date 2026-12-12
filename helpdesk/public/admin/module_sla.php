<?php
/**
 * Administration → Moduler → Svarstider (SLA).
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_modules.php';

Auth::requireAdmin();

module_toggle_handle('sla', 'admin/module_sla.php');

if (is_post() && ($_POST['action'] ?? '') === 'save_sla') {
    csrf_check();

    try {
        Sla::save($_POST);
        flash('success', t('Svarstiderna är sparade.'));
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }

    redirect('admin/module_sla.php');
}

module_page_start('sla', t('Svarstider (SLA)'));
?>

<?php
$slaTargets = Sla::targets();
$slaHours   = static fn (float $hours): string => rtrim(rtrim(number_format($hours, 2, ',', ''), '0'), ',');
?>
<form method="post" class="card form ticket-settings sla-settings">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_sla">

    <h3><?= t('Mål per prioritet') ?></h3>

    <table class="sla-targets">
        <thead>
            <tr>
                <th><?= t('Prioritet') ?></th>
                <th><?= t('Första svar (timmar)') ?></th>
                <th><?= t('Lösning (timmar)') ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($slaTargets as $priority => $target): ?>
                <tr>
                    <td><?= priority_badge($priority) ?></td>
                    <td>
                        <input type="text" inputmode="decimal" name="sla_first_<?= h($priority) ?>"
                               value="<?= h($slaHours($target['first'])) ?>" aria-label="<?= t('Första svar (timmar)') ?>">
                    </td>
                    <td>
                        <input type="text" inputmode="decimal" name="sla_resolve_<?= h($priority) ?>"
                               value="<?= h($slaHours($target['resolve'])) ?>" aria-label="<?= t('Lösning (timmar)') ?>">
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <p class="hint">
        <?= t('0 = inget mål. Första svar är operatörens första publika svar eller lösningen. Medan ärendet väntar på svar från användaren, eller ligger som löst, står klockan för lösning still.') ?>
    </p>

    <label class="checkbox">
        <input type="checkbox" name="sla_business_hours" value="1" <?= Sla::businessHoursOnly() ? 'checked' : '' ?>>
        <?= t('Räkna bara kontorstid (måndag–fredag)') ?>
    </label>

    <div class="sla-hours">
        <div>
            <label for="sla_day_start"><?= t('Från') ?></label>
            <input type="time" id="sla_day_start" name="sla_day_start" value="<?= h(Sla::clock(Sla::dayStart())) ?>">
        </div>
        <div>
            <label for="sla_day_end"><?= t('Till') ?></label>
            <input type="time" id="sla_day_end" name="sla_day_end" value="<?= h(Sla::clock(Sla::dayEnd())) ?>">
        </div>
    </div>

    <label class="checkbox">
        <input type="checkbox" name="sla_holidays" value="1" <?= Sla::skipHolidays() ? 'checked' : '' ?>>
        <?= t('Hoppa över svenska helgdagar (även midsommar-, jul- och nyårsafton)') ?>
    </label>

    <p class="hint">
        <?= t('När du sparar räknas målen om för alla ärenden som inte är klara.') ?>
    </p>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
    </div>
</form>

<?php layout_footer(); ?>
