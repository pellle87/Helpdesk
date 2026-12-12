<?php
/**
 * Gemensamt för modulsidorna under Administration → Moduler:
 * undermeny och kortet som slår modulen på och av.
 */

require_once APP_ROOT . '/src/admin_nav.php';

/**
 * Hantera på/av-formuläret. Anropas överst på modulsidan, före annan POST-hantering.
 */
function module_toggle_handle(string $key, string $page): void
{
    if (!is_post() || ($_POST['action'] ?? '') !== 'module_toggle') {
        return;
    }

    csrf_check();

    $on      = !empty($_POST['enabled']);
    $blocked = $on ? null : Modules::blockedOff($key, Auth::user());

    if ($blocked !== null) {
        flash('error', $blocked);
        redirect($page);
    }

    Modules::set($key, $on);
    flash('success', $on ? t('Modulen är aktiverad.') : t('Modulen är avaktiverad.'));
    redirect($page);
}

/**
 * Sidhuvud för en modulsida: administrationsmenyn, modulmenyn och på/av-kortet.
 */
function module_page_start(string $key, string $title): void
{
    layout_header($title, 'admin');
    admin_nav('modules');
    modules_nav($key);

    $modules  = Modules::all();
    $module   = $modules[$key];
    $required = Modules::requires($key);
    ?>
    <div class="page-head">
        <h1><?= h($title) ?></h1>
    </div>

    <form method="post" class="card form module-toggle">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="module_toggle">

        <div class="module-toggle-row">
            <div>
                <p class="module-description"><?= h($module['description']) ?></p>
                <?php if ($required !== null && !Modules::enabled($required)): ?>
                    <p class="hint">
                        <?= t('Kräver modulen {module}, som är avaktiverad.', ['module' => $modules[$required]['name']]) ?>
                    </p>
                <?php endif; ?>
                <?php $warnings = Modules::switchedOn($key) ? Modules::warnings($key) : []; ?>
                <?php if ($warnings): ?>
                    <ul class="module-warnings small">
                        <?php foreach ($warnings as $warning): ?>
                            <li><?= h($warning) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
            <label class="switch">
                <input type="checkbox" name="enabled" value="1" class="module-switch"
                       <?= $warnings ? 'data-confirm-off="' . h(t('Avaktivera {module}?', ['module' => $module['name']]) . "\n\n" . implode("\n", $warnings)) . '"' : '' ?>
                       <?= Modules::switchedOn($key) ? 'checked' : '' ?>
                       aria-label="<?= h(t('Aktivera {module}', ['module' => $module['name']])) ?>">
                <span class="switch-slider"></span>
                <span class="switch-label"><?= Modules::switchedOn($key) ? t('Aktiverad') : t('Avaktiverad') ?></span>
            </label>
        </div>
        <noscript>
            <button type="submit" class="btn"><?= t('Spara') ?></button>
        </noscript>
    </form>
    <?php
}

/**
 * Menyn mellan modulerna.
 */
function modules_nav(string $active): void
{
    $links = ['overview' => ['admin/modules.php', t('Översikt')]];

    foreach (Modules::all() as $key => $module) {
        $links[$key] = [$module['path'], $module['name']];
    }
    ?>
    <nav class="subnav subnav-secondary">
        <?php foreach ($links as $key => [$path, $label]): ?>
            <a href="<?= h(url($path)) ?>" class="<?= $key === $active ? 'active' : '' ?>">
                <?= h($label) ?>
                <?php if ($key !== 'overview'): ?>
                    <span class="module-dot <?= Modules::enabled($key) ? 'on' : 'off' ?>"
                          title="<?= h(Modules::enabled($key) ? t('Aktiverad') : t('Avaktiverad')) ?>"></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php
}
