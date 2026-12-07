<?php
/**
 * Undermeny för administrationssidorna.
 */

function admin_nav(string $active): void
{
    $links = [
        'users'        => ['admin/users.php', 'Användare'],
        'registration' => ['admin/registration.php', 'Registrering'],
        'tickets'    => ['admin/tickets.php', 'Ärenden'],
        'categories' => ['admin/categories.php', 'Kategorier'],
        'catalog'    => ['admin/catalog.php', 'Beställningskatalog'],
        'm365'       => ['admin/m365.php', 'Microsoft 365'],
        'mail'       => ['admin/mail.php', 'E-post'],
        'api'        => ['admin/api.php', 'API'],
        'system'     => ['admin/system.php', 'System'],
        'update'     => ['admin/update.php', 'Uppdatering'],
    ];
    ?>
    <nav class="subnav">
        <?php foreach ($links as $key => [$path, $label]): ?>
            <a href="<?= h(url($path)) ?>" class="<?= $key === $active ? 'active' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php
}
