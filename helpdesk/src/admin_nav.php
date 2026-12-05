<?php
/**
 * Undermeny för administrationssidorna.
 */

function admin_nav(string $active): void
{
    $links = [
        'users'      => ['admin/users.php', 'Användare'],
        'categories' => ['admin/categories.php', 'Kategorier'],
        'catalog'    => ['admin/catalog.php', 'Beställningskatalog'],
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
