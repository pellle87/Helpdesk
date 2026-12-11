<?php
/**
 * Administration: inställningar för ärenden.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

if (is_post()) {
    csrf_check();

    $days = max(0, min(365, (int) ($_POST['auto_close_days'] ?? 7)));
    DB::setSetting('tickets_auto_close_days', (string) $days);
    DB::setSetting('tickets_inbox', empty($_POST['inbox']) ? '0' : '1');
    DB::setSetting('tickets_pending_on_reply', empty($_POST['pending_on_reply']) ? '0' : '1');
    DB::setSetting('time_tracking_enabled', empty($_POST['time_tracking']) ? '0' : '1');
    DB::setSetting('tickets_pending_reminder_days', (string) max(0, min(14, (int) ($_POST['pending_reminder_days'] ?? 3))));

    flash('success', t('Inställningarna är sparade.'));
    redirect('admin/tickets.php');
}

$days         = Tickets::autoCloseDays();
$reminderDays = Tickets::pendingReminderDays();
$pending = (int) DB::value("SELECT COUNT(*) FROM tickets WHERE status = 'resolved'");

layout_header(t('Ärenden'), 'admin');
admin_nav('tickets');
?>

<div class="page-head">
    <h1><?= t('Ärenden') ?></h1>
</div>

<div class="grid-2">
    <form method="post" class="card form ticket-settings">
        <?= csrf_field() ?>

        <h3><?= t('Inkorg') ?></h3>

        <label class="checkbox">
            <input type="checkbox" name="inbox" value="1" <?= Inbox::enabled() ? 'checked' : '' ?>>
            <?= t('Nya ärenden från användare hamnar i inkorgen') ?>
        </label>
        <p class="hint">
            <?= t('Alla operatörer får en notis. Ärendet skapas och användaren får sin bekräftelse först när en operatör tar emot det.
            Ärenden som operatörer skapar och ärenden via API:t hamnar aldrig i inkorgen.') ?>
        </p>

        <h3><?= t('Väntar på svar') ?></h3>

        <label class="checkbox">
            <input type="checkbox" name="pending_on_reply" value="1" <?= Tickets::pendingOnReply() ? 'checked' : '' ?>>
            <?= t('Ett svar från en operatör sätter ärendet till Väntar på svar') ?>
        </label>

        <label for="pending_reminder_days"><?= t('Påminnelser innan ärendet stängs (en per dag kl. 08:00)') ?></label>
        <input type="number" id="pending_reminder_days" name="pending_reminder_days" min="0" max="14" value="<?= $reminderDays ?>" class="input-small">
        <p class="hint">
            <?php if ($reminderDays > 0): ?>
                <?= t('Användaren påminns varje morgon i {days} dagar. Den sista påminnelsen säger att ärendet stängs nästa dag, och dagen efter stängs det med orsaken Inget svar från användaren. 0 = inga påminnelser.', ['days' => $reminderDays]) ?>
            <?php else: ?>
                <?= t('Inga påminnelser skickas och ärenden som väntar på svar stängs inte automatiskt.') ?>
            <?php endif; ?>
        </p>

        <h3><?= t('Tidrapportering') ?></h3>

        <label class="checkbox">
            <input type="checkbox" name="time_tracking" value="1" <?= TimeEntries::enabled() ? 'checked' : '' ?>>
            <?= t('Operatörer kan ange tid och vad som gjorts på ärenden') ?>
        </label>

        <h3><?= t('Automatisk stängning') ?></h3>

        <label for="auto_close_days"><?= t('Stäng lösta ärenden efter (dagar utan svar)') ?></label>
        <input type="number" id="auto_close_days" name="auto_close_days" min="0" max="365" value="<?= $days ?>" class="input-small">
        <p class="hint">
            <?= t('0 = stäng aldrig automatiskt. Svarar användaren innan dess öppnas ärendet igen.
            Just nu finns') ?> <?= $pending ?> <?= t('lösta ärenden som väntar.') ?>
        </p>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
        </div>
    </form>

    <div class="card">
        <h3><?= t('Löst och stängt') ?></h3>
        <dl class="details">
            <dt><?= t('Löst') ?></dt>
            <dd>
                <?= t('En lösning är levererad och väntar på bekräftelse. Användaren kan svara,
                då öppnas ärendet igen. Stängs automatiskt efter antalet dagar till vänster.') ?>
            </dd>
            <dt><?= t('Stängt') ?></dt>
            <dd>
                <?= t('Slutgiltigt. Användaren kan inte kommentera, och ett mailsvar blir ett nytt ärende
                med hänvisning till det gamla. Operatörer kan öppna det igen genom att byta status.') ?>
            </dd>
            <dt><?= t('Orsak') ?></dt>
            <dd><?= h(implode(', ', resolution_labels())) ?></dd>
        </dl>
        <p class="hint"><?= t('Både Löst och Stängd kräver orsak och lösning. Lösningen mailas till användaren.') ?></p>
    </div>
</div>

<?php layout_footer(); ?>
