<?php
/**
 * Administration → Moduler: översikt med på/av för varje modul.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_modules.php';

Auth::requireAdmin();

if (is_post() && ($_POST['action'] ?? '') === 'module_toggle') {
    csrf_check();

    $key = (string) ($_POST['module'] ?? '');

    if (Modules::exists($key)) {
        $on      = !empty($_POST['enabled']);
        $blocked = $on ? null : Modules::blockedOff($key, Auth::user());

        if ($blocked !== null) {
            flash('error', $blocked);
            redirect('admin/modules.php');
        }

        Modules::set($key, $on);
        flash('success', $on ? t('Modulen är aktiverad.') : t('Modulen är avaktiverad.'));
    }

    redirect('admin/modules.php');
}

$modules = Modules::all();

layout_header(t('Moduler'), 'admin');
admin_nav('modules');
modules_nav('overview');
?>

<div class="page-head">
    <h1><?= t('Moduler') ?></h1>
</div>

<p class="muted"><?= t('Aktivera de delar ni använder. En avaktiverad modul syns inte någonstans i helpdesken, men data finns kvar.') ?></p>

<div class="module-grid">
    <?php foreach ($modules as $key => $module): ?>
        <?php
        $required = Modules::requires($key);
        $warnings = Modules::switchedOn($key) ? Modules::warnings($key) : [];
        ?>
        <form method="post" class="card module-card">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="module_toggle">
            <input type="hidden" name="module" value="<?= h($key) ?>">

            <div class="module-card-head">
                <h3><?= h($module['name']) ?></h3>
                <label class="switch">
                    <input type="checkbox" name="enabled" value="1" class="module-switch"
                           <?= $warnings ? 'data-confirm-off="' . h(t('Avaktivera {module}?', ['module' => $module['name']]) . "\n\n" . implode("\n", $warnings)) . '"' : '' ?>
                           <?= Modules::switchedOn($key) ? 'checked' : '' ?>
                           aria-label="<?= h(t('Aktivera {module}', ['module' => $module['name']])) ?>">
                    <span class="switch-slider"></span>
                </label>
            </div>

            <p class="module-description"><?= h($module['description']) ?></p>

            <?php if ($required !== null && Modules::switchedOn($key) && !Modules::enabled($required)): ?>
                <p class="hint"><?= t('Kräver modulen {module}, som är avaktiverad.', ['module' => $modules[$required]['name']]) ?></p>
            <?php endif; ?>

            <a href="<?= h(url($module['path'])) ?>" class="module-settings-link"><?= t('Inställningar') ?> &rarr;</a>

            <noscript>
                <button type="submit" class="btn btn-small"><?= t('Spara') ?></button>
            </noscript>
        </form>
    <?php endforeach; ?>
</div>

<?php layout_footer(); ?>
