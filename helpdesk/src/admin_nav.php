<?php
/**
 * Undermeny för administrationssidorna.
 */

function admin_nav(string $active): void
{
    $links = [
        'users'        => ['admin/users.php', t('Användare')],
        'registration' => ['admin/registration.php', t('Registrering')],
        'groups'       => ['admin/groups.php', t('Grupper')],
        'tickets'    => ['admin/tickets.php', t('Ärenden')],
        'categories' => ['admin/categories.php', t('Kategorier')],
        'catalog'    => ['admin/catalog.php', t('Beställningskatalog')],
        'm365'       => ['admin/m365.php', t('Microsoft 365')],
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
    <?php
}
