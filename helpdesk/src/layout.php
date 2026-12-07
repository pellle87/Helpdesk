<?php
/**
 * Gemensam sidlayout: header med meny och footer.
 */

function layout_header(string $title, string $active = ''): void
{
    $user    = Auth::user();

    if ($user && Auth::isAdmin($user)) {
        remember_trusted_base_url();
    }
    $appName = config('app.name', 'Helpdesk');
    $base    = base_url();
    $theme   = $user['theme'] ?? 'auto';
    ?>
<!DOCTYPE html>
<html lang="<?= h(I18n::locale()) ?>" data-theme="<?= h($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= h(csrf_token()) ?>">
    <meta name="base-url" content="<?= h($base) ?>">
    <title><?= h($title) ?> - <?= h($appName) ?></title>
    <!-- Samma ikon som i menyn: ICO för äldre webbläsare, SVG för moderna, PNG för iPhone/Android -->
    <link rel="icon" href="<?= h($base) ?>/favicon.ico" sizes="32x32">
    <link rel="icon" href="<?= h($base) ?>/assets/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="<?= h($base) ?>/assets/apple-touch-icon.png">
    <link rel="manifest" href="<?= h($base) ?>/assets/site.webmanifest">
    <meta name="theme-color" content="#2563eb">
    <link rel="stylesheet" href="<?= h($base) ?>/assets/css/app.css?v=<?= APP_VERSION ?>">
</head>
<body>

<?php if ($user): ?>
    <header class="topbar">
        <a class="brand" href="<?= h(url('index.php')) ?>">
            <img src="<?= h($base) ?>/assets/favicon.svg" alt="" width="26" height="26">
            <?= h($appName) ?>
        </a>

        <button class="menu-toggle" type="button" aria-label="<?= t('Meny') ?>">&#9776;</button>

        <nav class="mainnav">
            <a href="<?= h(url('index.php')) ?>" class="<?= $active === 'tickets' ? 'active' : '' ?>"><?= t('Ärenden') ?></a>
            <a href="<?= h(url('ticket_new.php')) ?>" class="<?= $active === 'new' ? 'active' : '' ?>"><?= t('Nytt ärende') ?></a>
            <a href="<?= h(url('order.php')) ?>" class="<?= $active === 'order' ? 'active' : '' ?>"><?= t('Beställ') ?></a>

            <a href="<?= h(url('kb.php')) ?>" class="<?= $active === 'kb' ? 'active' : '' ?>"><?= t('Instruktioner') ?></a>

            <?php if (Auth::isAdmin()): ?>
                <a href="<?= h(url('reports.php')) ?>" class="<?= $active === 'reports' ? 'active' : '' ?>"><?= t('Rapporter') ?></a>
            <?php endif; ?>

            <?php if (Auth::isOperator()): ?>
                <?php $todoCount = Todos::openCount((int) $user['id']); ?>
                <a href="<?= h(url('todo.php')) ?>" class="<?= $active === 'todo' ? 'active' : '' ?>">
                    <?= t('Att göra') ?>
                    <?php if ($todoCount > 0): ?>
                        <span class="nav-count"><?= $todoCount ?></span>
                    <?php endif; ?>
                </a>
            <?php endif; ?>

            <?php if (Auth::isAdmin()): ?>
                <a href="<?= h(url('admin/users.php')) ?>" class="<?= $active === 'admin' ? 'active' : '' ?>"><?= t('Administration') ?></a>
            <?php endif; ?>
        </nav>

        <div class="usermenu">
            <button type="button" class="theme-toggle" title="<?= t('Byt tema (följ systemet / ljust / mörkt)') ?>" data-theme="<?= h($theme) ?>">
                <span class="theme-icon"></span>
                <span class="theme-label"><?= h(['auto' => t('Tema: följ systemet'), 'light' => 'Tema: ljust', 'dark' => t('Tema: mörkt')][$theme] ?? '') ?></span>
            </button>
            <a href="<?= h(url('profile.php')) ?>" class="<?= $active === 'profile' ? 'active' : '' ?>">
                <?= h($user['name']) ?>
                <span class="role-tag"><?= h(role_labels()[$user['role']] ?? '') ?></span>
            </a>
            <a href="<?= h(url('logout.php')) ?>"><?= t('Logga ut') ?></a>
        </div>
    </header>
<?php endif; ?>

<main class="container">
    <?php
        // Visas för administratörer och på sidorna för utloggade (t.ex. inloggningen),
        // eftersom fel adress ofta gör att man inte kommer längre än så
        $showUrlWarning = !$user || Auth::isAdmin();
    ?>
    <?php if ($showUrlWarning && ($detected = base_url_mismatch())): ?>
        <div class="alert alert-error">
            <strong><?= t('Fel adress i config.php:') ?></strong>
            <code>app.base_url</code> <?= t('är') ?> <code><?= h(config('app.base_url')) ?></code><?= t(',
            men sidan nås på') ?> <code><?= h($detected) ?></code><?= t('.
            Länkar och omdirigeringar blir fel tills du ändrar den.') ?>
        </div>
    <?php endif; ?>

    <?php foreach (take_flash() as $flash): ?>
        <div class="alert alert-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
    <?php endforeach; ?>
<?php
}

function layout_footer(): void
{
    $base = base_url();
    ?>
</main>

<footer class="footer">
    <?= h(config('app.name', 'Helpdesk')) ?> <?= t('&middot; version') ?> <?= APP_VERSION ?>
</footer>

<!-- jQuery skickas med lokalt så att systemet fungerar utan internet -->
<script src="<?= h($base) ?>/assets/vendor/jquery-3.6.1.min.js"></script>
<?php if ($i18n = I18n::jsDictionary()): ?>
    <script type="application/json" id="i18n"><?= json_encode($i18n, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php endif; ?>
<script src="<?= h($base) ?>/assets/js/app.js?v=<?= APP_VERSION ?>"></script>
</body>
</html>
<?php
}

/**
 * Enkel sidnumrering.
 */
/**
 * Klickbar kolumnrubrik som sorterar listan på servern.
 * Första klicket sorterar stigande, nästa fallande.
 */
function sort_header(string $label, string $key, array $filters, string $class = '', string $column = ''): string
{
    $active = ($filters['sort'] ?? '') === $key;
    $dir    = $active && ($filters['dir'] ?? '') === 'asc' ? 'desc' : 'asc';
    $query  = http_build_query(array_filter(
        array_merge($filters, ['sort' => $key, 'dir' => $dir, 'page' => 1]),
        fn ($value) => $value !== '' && $value !== null
    ));

    $aria  = $active ? (($filters['dir'] ?? '') === 'asc' ? 'ascending' : 'descending') : 'none';
    $arrow = $active ? (($filters['dir'] ?? '') === 'asc' ? ' ▲' : ' ▼') : '';

    $data = $column !== '' ? ' data-col="' . h($column) . '"' : '';

    return '<th class="sortable' . ($active ? ' sorted' : '') . ($class !== '' ? ' ' . h($class) : '') . '"' . $data . ' aria-sort="' . $aria . '">'
        . '<a href="?' . h($query) . '">' . h($label) . '<span class="sort-arrow">' . $arrow . '</span></a></th>';
}

function pagination(int $total, int $perPage, int $page, array $query): string
{
    $pages = (int) ceil($total / $perPage);

    if ($pages <= 1) {
        return '';
    }

    $html = '<nav class="pagination">';

    for ($i = 1; $i <= $pages; $i++) {
        $query['page'] = $i;
        $class = $i === $page ? ' class="active"' : '';
        $html .= '<a href="?' . h(http_build_query($query)) . '"' . $class . '>' . $i . '</a>';
    }

    return $html . '</nav>';
}
