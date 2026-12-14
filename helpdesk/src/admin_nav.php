<?php
/**
 * Undermeny för administrationssidorna.
 */

function admin_nav(string $active): void
{
    // Modulsidorna hör till Moduler i menyn
    if (in_array($active, ['catalog', 'fortnox', 'm365'], true)) {
        $active = 'modules';
    }

    $links = [
        'users'      => ['admin/users.php', t('Användare')],
        'groups'     => ['admin/groups.php', t('Grupper/bolag')],
        'tickets'    => ['admin/tickets.php', t('Ärenden')],
        'categories' => ['admin/categories.php', t('Kategorier')],
        'modules'    => ['admin/modules.php', t('Moduler')],
        'mail'       => ['admin/mail.php', t('E-post')],
        'api'        => ['admin/api.php', 'API'],
        'branding'   => ['admin/branding.php', t('Utseende')],
        'system'     => ['admin/system.php', t('System')],
        'update'     => ['admin/update.php', t('Uppdatering')],
    ];
    ?>
    <nav class="subnav">
        <?php foreach ($links as $key => [$path, $label]): ?>
            <a href="<?= h(url($path)) ?>" class="<?= $key === $active ? 'active' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php // På uppdateringssidan syns resultatet redan i rutan för integritetskontrollen ?>
    <?php if ($active !== 'update' && Integrity::hasWarning()): ?>
        <div class="alert alert-error">
            <strong><?= t('Vissa filer klarade inte integritetskontrollen.') ?></strong>
            <?= h(Integrity::summary(Integrity::last())) ?>
            <a href="<?= h(url('admin/update.php')) ?>#integrity"><?= t('Visa filerna') ?></a>
        </div>
    <?php endif; ?>
    <?php
}
