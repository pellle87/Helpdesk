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
<?php
if (!array_key_exists($theme, themes())) {
    $theme = 'auto';
}

$scheme = theme_scheme($theme);
?>
<html lang="<?= h(I18n::locale()) ?>" data-theme="<?= h($theme) ?>"<?= $scheme ? ' data-scheme="' . h($scheme) . '"' : '' ?>>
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
    <?= Branding::preload($user !== null) ?>
    <meta name="theme-color" content="<?= h(Branding::color() ?? '#2563eb') ?>">
    <link rel="stylesheet" href="<?= h($base) ?>/assets/css/app.css?v=<?= APP_VERSION ?>">
    <script src="<?= h($base) ?>/assets/js/transitions.js?v=<?= APP_VERSION ?>"></script>
    <?= Branding::style($user !== null) ?>
</head>
<body class="<?= Branding::hasBackground($user !== null) ? 'has-bg' : '' ?><?= $user ? '' : ' guest' ?>">

<?php if (!$user): ?>
    <?= remote_support_link('btn btn-small guest-remote') ?>
<?php endif; ?>

<?php if ($user): ?>
    <header class="topbar">
        <a class="brand" href="<?= h(url('index.php')) ?>">
            <?php if (Branding::logoInMenu() && ($logoUrl = Branding::imageUrl('logo'))): ?>
                <img class="brand-logo" src="<?= h($logoUrl) ?>" alt="<?= h($appName) ?>">
            <?php else: ?>
                <img src="<?= h($base) ?>/assets/favicon.svg" alt="" width="26" height="26">
                <?= h($appName) ?>
            <?php endif; ?>
        </a>

        <button class="menu-toggle" type="button" aria-label="<?= t('Meny') ?>">&#9776;</button>

        <nav class="mainnav">
            <?php if (Auth::isOperator() && Inbox::enabled()): ?>
                <?php $inboxCount = Inbox::count(); ?>
                <a href="<?= h(url('inbox.php')) ?>" class="<?= $active === 'inbox' ? 'active' : '' ?>">
                    <?= t('Inkorg') ?>
                    <span class="nav-count inbox-count"<?= $inboxCount > 0 ? '' : ' hidden' ?>><?= $inboxCount ?></span>
                </a>
            <?php endif; ?>
            <a href="<?= h(url('index.php')) ?>" class="<?= $active === 'tickets' ? 'active' : '' ?>"><?= t('Ärenden') ?></a>
            <a href="<?= h(url('ticket_new.php')) ?>" class="<?= $active === 'new' ? 'active' : '' ?>"><?= t('Nytt ärende') ?></a>
            <?php if (Access::can($user, 'order')): ?>
                <a href="<?= h(url('order.php')) ?>" class="<?= $active === 'order' ? 'active' : '' ?>"><?= t('Beställ') ?></a>
            <?php endif; ?>

            <a href="<?= h(url('kb.php')) ?>" class="<?= $active === 'kb' ? 'active' : '' ?>"><?= t('Instruktioner') ?></a>
            <a href="<?= h(url('calendar.php')) ?>" class="<?= $active === 'calendar' ? 'active' : '' ?>"><?= t('Kalender') ?></a>

            <?php if (Access::can($user, 'reports')): ?>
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

            <?= remote_support_link('nav-remote') ?>

            <?php if (Auth::isAdmin()): ?>
                <a href="<?= h(url('admin/users.php')) ?>" class="<?= $active === 'admin' ? 'active' : '' ?>"><?= t('Administration') ?></a>
            <?php endif; ?>
        </nav>

        <div class="usermenu">
            <?php $unreadNotifications = Notifications::unreadCount((int) $user['id']); ?>
            <div class="notif" data-empty="<?= t('Inga notiser än.') ?>">
                <button type="button" class="notif-bell" aria-haspopup="true" aria-expanded="false" title="<?= t('Notiser') ?>">
                    <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
                        <path fill="currentColor" d="M12 22a2.5 2.5 0 0 0 2.45-2h-4.9A2.5 2.5 0 0 0 12 22Zm7-6V11a7 7 0 0 0-5.5-6.84V3.5a1.5 1.5 0 0 0-3 0v.66A7 7 0 0 0 5 11v5l-2 2v1h18v-1l-2-2Z"/>
                    </svg>
                    <span class="notif-count"<?= $unreadNotifications ? '' : ' hidden' ?>><?= $unreadNotifications > 99 ? '99+' : $unreadNotifications ?></span>
                </button>
                <div class="notif-panel" hidden>
                    <div class="notif-head">
                        <strong><?= t('Notiser') ?></strong>
                        <button type="button" class="btn btn-small btn-link notif-read-all"><?= t('Markera alla som lästa') ?></button>
                    </div>
                    <ul class="notif-list"></ul>
                </div>
            </div>
            <button type="button" class="theme-toggle" title="<?= h(t('Byt tema ({themes})', ['themes' => implode(' / ', themes())])) ?>"
                    data-theme="<?= h($theme) ?>" data-themes="<?= h(json_encode(themes(), JSON_UNESCAPED_UNICODE)) ?>">
                <span class="theme-icon"></span>
                <span class="theme-label"><?= h(t('Tema: {name}', ['name' => themes()[$theme]])) ?></span>
            </button>
            <a href="<?= h(url('profile.php')) ?>" class="<?= $active === 'profile' ? 'active' : '' ?>">
                <?= h($user['name']) ?>
                <span class="role-tag"><?= h(role_labels()[$user['role']] ?? '') ?></span>
            </a>
            <form method="post" action="<?= h(url('logout.php')) ?>" class="logout-form">
                <?= csrf_field() ?>
                <button type="submit" class="logout-link"><?= t('Logga ut') ?></button>
            </form>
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
<script src="<?= h($base) ?>/assets/js/qr.js?v=<?= APP_VERSION ?>"></script>
<?php
// Bakgrundsjobb via sidvisningar när cron inte kör (hoppas över om databasen inte svarar)
try {
    $jobs = BackgroundJobs::webEnabled() ? (BackgroundJobs::webDue() ? 'due' : 'on') : '';
} catch (Throwable $e) {
    $jobs = '';
}
?>
<script src="<?= h($base) ?>/assets/js/app.js?v=<?= APP_VERSION ?>"<?= $jobs !== '' ? ' data-jobs="' . h($jobs) . '"' : '' ?> id="app-script"></script>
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
