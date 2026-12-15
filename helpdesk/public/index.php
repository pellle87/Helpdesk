<?php
/**
 * Ärendelista. Användare ser sina egna ärenden, operatörer ser alla.
 */
require __DIR__ . '/../src/bootstrap.php';

$user       = Auth::requireLogin();
$isOperator = Auth::isOperator($user);

// Listan kommer ihåg filter och sortering: öppnas den utan några val
// (t.ex. från menyn) används de senast använda
$listKeys  = array_merge(TicketColumns::LIST_FILTER_KEYS, ['page', 'per_page']);
$hasChoice = array_intersect_key($_GET, array_flip($listKeys)) !== [];

if (isset($_GET['reset'])) {
    TicketColumns::saveFilters($user, []);
    redirect('index.php?status=active');
}

if (!$hasChoice) {
    $saved = TicketColumns::savedFilters($user);

    if ($saved) {
        redirect('index.php?' . http_build_query($saved));
    }
}

$filters = [
    'status' => $_GET['status'] ?? 'active',
    'view'   => $_GET['view'] ?? ($isOperator ? 'all' : ''),
    'type'   => $_GET['type'] ?? '',
    'q'      => $_GET['q'] ?? '',
    'resolution' => $_GET['resolution'] ?? '',
    'sort'   => isset(Tickets::SORT_COLUMNS[$_GET['sort'] ?? '']) ? $_GET['sort'] : '',
    'dir'    => ($_GET['dir'] ?? '') === 'asc' ? 'asc' : 'desc',
    'page'   => (int) ($_GET['page'] ?? 1),
];

// Tomma värden behöver inte synas i adressen
$filters = array_filter($filters, fn ($value) => $value !== '' && $value !== 0) + [
    'status' => 'active', 'view' => '', 'type' => '', 'q' => '', 'resolution' => '', 'sort' => '', 'dir' => 'desc', 'page' => 1,
];

// Antal per sida: ett nytt val sparas på kontot, annars används det sparade
$requestedPerPage = (int) ($_GET['per_page'] ?? 0);

if (in_array($requestedPerPage, TicketColumns::PER_PAGE_OPTIONS, true) && $requestedPerPage !== TicketColumns::perPage($user)) {
    TicketColumns::savePerPage((int) $user['id'], $requestedPerPage);
    $user = Users::find((int) $user['id']);
}

// Kom ihåg valen till nästa gång (sidnummer sparas inte)
TicketColumns::saveFilters($user, $filters);

$perPage  = TicketColumns::perPage($user);
$result   = Tickets::listFor($user, $filters + ['per_page' => $perPage]);
$counters = $isOperator ? Tickets::counters($user) : [];

layout_header(t('Ärenden'), 'tickets');
?>

<div class="page-head">
    <h1><?= $isOperator ? t('Ärenden') : t('Mina ärenden') ?></h1>
    <div class="actions">
        <?php if (Access::can($user, 'order')): ?>
            <a class="btn" href="<?= h(url('order.php')) ?>"><?= t('Ny beställning') ?></a>
        <?php endif; ?>
        <a class="btn btn-primary" href="<?= h(url('ticket_new.php')) ?>"><?= t('+ Nytt ärende') ?></a>
    </div>
</div>

<?php if ($isOperator): ?>
    <div class="stats">
        <a class="stat" href="?view=all&status=new">
            <span class="stat-value"><?= (int) ($counters['new_count'] ?? 0) ?></span>
            <span class="stat-label"><?= t('Nya') ?></span>
        </a>
        <a class="stat" href="?view=unassigned&status=active">
            <span class="stat-value"><?= (int) ($counters['unassigned_count'] ?? 0) ?></span>
            <span class="stat-label"><?= t('Ej tilldelade') ?></span>
        </a>
        <a class="stat" href="?view=mine&status=active">
            <span class="stat-value"><?= (int) ($counters['mine_count'] ?? 0) ?></span>
            <span class="stat-label"><?= t('Mina') ?></span>
        </a>
        <a class="stat" href="?view=all&status=pending">
            <span class="stat-value"><?= (int) ($counters['pending_count'] ?? 0) ?></span>
            <span class="stat-label"><?= t('Väntar på svar') ?></span>
        </a>
    </div>
<?php endif; ?>

<?php
    $isDone = $filters['status'] === 'done';
    $tabUrl = function (string $status) use ($filters): string {
        return '?' . http_build_query(array_merge($filters, ['status' => $status, 'page' => 1]));
    };
?>
<nav class="tabs">
    <a href="<?= h($tabUrl('active')) ?>" class="<?= $filters['status'] === 'active' ? 'active' : '' ?>"><?= t('Aktiva') ?></a>
    <a href="<?= h($tabUrl('done')) ?>" class="<?= $isDone ? 'active' : '' ?>"><?= t('Avklarade') ?></a>
    <a href="<?= h($tabUrl('all')) ?>" class="<?= $filters['status'] === 'all' ? 'active' : '' ?>"><?= t('Alla') ?></a>
</nav>

<form method="get" class="filters card auto-filter">
    <?php if ($isOperator): ?>
        <select name="view">
            <option value="all"         <?= $filters['view'] === 'all' ? 'selected' : '' ?>><?= t('Alla ärenden') ?></option>
            <option value="mine"        <?= $filters['view'] === 'mine' ? 'selected' : '' ?>><?= t('Tilldelade mig') ?></option>
            <option value="unassigned"  <?= $filters['view'] === 'unassigned' ? 'selected' : '' ?>><?= t('Ej tilldelade') ?></option>
            <option value="my_requests" <?= $filters['view'] === 'my_requests' ? 'selected' : '' ?>><?= t('Där jag deltar') ?></option>
            <?php if (Groups::employeesOf((int) $user['id'], 'order_approval')): ?>
                <option value="approvals" <?= $filters['view'] === 'approvals' ? 'selected' : '' ?>><?= t('Väntar på mitt godkännande') ?></option>
            <?php endif; ?>
        </select>
    <?php elseif (Groups::employeesOf((int) $user['id'])): ?>
        <select name="view">
            <option value=""     <?= $filters['view'] === '' ? 'selected' : '' ?>><?= t('Alla ärenden') ?></option>
            <option value="own"  <?= $filters['view'] === 'own' ? 'selected' : '' ?>><?= t('Mina egna') ?></option>
            <option value="team" <?= $filters['view'] === 'team' ? 'selected' : '' ?>><?= t('Mina medarbetares') ?></option>
        </select>
    <?php endif; ?>

    <select name="status">
        <option value="active" <?= $filters['status'] === 'active' ? 'selected' : '' ?>><?= t('Aktiva') ?></option>
        <option value="done"   <?= $filters['status'] === 'done' ? 'selected' : '' ?>><?= t('Avklarade') ?></option>
        <option value="all"    <?= $filters['status'] === 'all' ? 'selected' : '' ?>><?= t('Alla statusar') ?></option>
        <?php foreach (status_labels() as $key => $label): ?>
            <option value="<?= h($key) ?>" <?= $filters['status'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
    </select>

    <select name="type">
        <option value=""><?= t('Ärenden och beställningar') ?></option>
        <?php foreach (type_labels() as $key => $label): ?>
            <option value="<?= h($key) ?>" <?= $filters['type'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
    </select>

    <?php if ($isDone): ?>
        <select name="resolution">
            <option value=""><?= t('Alla orsaker') ?></option>
            <?php foreach (resolution_labels() as $key => $label): ?>
                <option value="<?= h($key) ?>" <?= $filters['resolution'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>

    <input type="search" name="q" value="<?= h($filters['q']) ?>"
           placeholder="<?= $isDone ? t('Sök avklarade') : t('Sök ärenden') ?>"
           title="<?= t('Ämne, text, namn eller #nummer') ?>">

    <?php if ($filters['sort'] !== ''): ?>
        <input type="hidden" name="sort" value="<?= h($filters['sort']) ?>">
        <input type="hidden" name="dir" value="<?= h($filters['dir']) ?>">
    <?php endif; ?>

    <select name="per_page" class="per-page" title="<?= t('Ärenden per sida') ?>" aria-label="<?= t('Ärenden per sida') ?>">
        <?php foreach (TicketColumns::PER_PAGE_OPTIONS as $option): ?>
            <option value="<?= $option ?>" <?= $option === $perPage ? 'selected' : '' ?>><?= t('{count} per sida', ['count' => $option]) ?></option>
        <?php endforeach; ?>
    </select>

    <?php
    // Länken visas när något skiljer sig från standardvisningen
    $defaultView = $isOperator ? 'all' : '';
    $isFiltered  = $filters['status'] !== 'active'
        || $filters['view'] !== $defaultView
        || $filters['type'] !== ''
        || $filters['q'] !== ''
        || $filters['resolution'] !== ''
        || $filters['sort'] !== '';
    ?>
    <?php if ($isFiltered): ?>
        <a href="<?= h(url('index.php', ['reset' => 1])) ?>" class="btn btn-small filters-reset" title="<?= t('Visa aktiva ärenden med standardsortering') ?>"><?= t('Återställ') ?></a>
    <?php endif; ?>

    <!-- Listan filtreras direkt när ett val ändras (app.js), knappen behövs bara utan JavaScript -->
    <noscript><button type="submit" class="btn"><?= t('Filtrera') ?></button></noscript>

    <?php
    // Kolumner i användarens ordning (sparas per användare)
    $columns      = TicketColumns::forUser($user, $isOperator);
    $columnLabels = [
        'id'        => '#',
        'subject'   => t('Ämne'),
        'status'    => t('Status'),
        'priority'  => t('Prioritet'),
        'sla'       => t('Svarstid'),
        'category'  => t('Kategori'),
        'requester' => t('Rapportör'),
        'assignee'  => t('Handläggare'),
        'created'   => t('Inskickat'),
        'updated'   => $isDone ? t('Klarmarkerat') : t('Uppdaterad'),
    ];
    $columnSort = ['updated' => $isDone ? 'done' : 'updated'];
    ?>
    <details class="column-menu">
        <summary class="btn" title="<?= t('Välj och ordna kolumner') ?>">&#9776; <?= t('Kolumner') ?></summary>
        <div class="column-options">
            <p class="hint"><?= t('Dra för att ändra ordning. Sparas på ditt konto.') ?></p>
            <ul class="column-order">
                <?php foreach ($columns as $column): ?>
                    <li draggable="true" data-col="<?= h($column['key']) ?>">
                        <span class="drag-handle" aria-hidden="true">&#8942;&#8942;</span>
                        <label class="checkbox">
                            <input type="checkbox" value="<?= h($column['key']) ?>"
                                   <?= $column['visible'] ? 'checked' : '' ?> <?= $column['locked'] ? 'disabled' : '' ?>>
                            <?= h($columnLabels[$column['key']]) ?>
                        </label>
                        <span class="column-move">
                            <button type="button" class="icon-btn move-up" title="<?= t('Flytta upp') ?>">&#8593;</button>
                            <button type="button" class="icon-btn move-down" title="<?= t('Flytta ner') ?>">&#8595;</button>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </details>
</form>

<?php if (!$result['rows']): ?>
    <div class="card empty">
        <p><?= $isDone ? t('Inga avklarade ärenden hittades.') : t('Inga ärenden hittades.') ?></p>
    </div>
<?php else: ?>
    <?php
    // På smala skärmar visas listan som kort utan rubrikrad, då sorterar man här
    $sortUrl = function (string $sort, string $dir) use ($filters): string {
        return '?' . http_build_query(array_filter(
            array_merge($filters, ['sort' => $sort, 'dir' => $dir, 'page' => 1]),
            fn ($value) => $value !== '' && $value !== null
        ));
    };
    $currentSort = $filters['sort'] !== '' ? $filters['sort'] . ':' . $filters['dir'] : '';
    ?>
    <div class="card table-wrap">
        <div class="mobile-sort">
            <label for="mobile-sort"><?= t('Sortera') ?></label>
            <select id="mobile-sort">
                <option value="<?= h($sortUrl('', '')) ?>"><?= t('Standard') ?></option>
                <?php foreach ($columns as $column): ?>
                    <?php
                    $key   = $column['key'];
                    $sort  = $columnSort[$key] ?? $key;
                    $label = $key === 'id' ? t('Ärendenummer') : $columnLabels[$key];
                    ?>
                    <?php foreach (['desc' => '&darr;', 'asc' => '&uarr;'] as $dir => $arrow): ?>
                        <option value="<?= h($sortUrl($sort, $dir)) ?>" <?= $currentSort === $sort . ':' . $dir ? 'selected' : '' ?>>
                            <?= h($label) ?> <?= $arrow ?>
                        </option>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </select>
        </div>

        <table class="table tickets-table">
            <thead>
                <tr>
                    <?php foreach ($columns as $column): ?>
                        <?php $key = $column['key']; ?>
                        <?= sort_header(
                            $columnLabels[$key],
                            $columnSort[$key] ?? $key,
                            $filters,
                            $column['visible'] ? '' : 'col-hidden',
                            $key
                        ) ?>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $row): ?>
                    <tr class="clickable" data-href="<?= h(url('ticket.php', ['id' => $row['id']])) ?>">
                        <?php foreach ($columns as $column): ?>
                            <?php
                            $key    = $column['key'];
                            $hidden = $column['visible'] ? '' : ' col-hidden';
                            ?>
                            <?php if ($key === 'id'): ?>
                                <td class="muted col-id<?= $hidden ?>" data-col="id">#<?= (int) $row['id'] ?></td>
                            <?php elseif ($key === 'subject'): ?>
                                <td class="col-subject<?= $hidden ?>" data-col="subject">
                                    <a href="<?= h(url('ticket.php', ['id' => $row['id']])) ?>" class="ticket-subject">
                                        <?= h($row['subject']) ?>
                                    </a>
                                    <div class="small muted">
                                        <?php if ($row['ticket_type'] === 'order'): ?>
                                            <span class="badge badge-order"><?= t('Beställning') ?></span>
                                        <?php endif; ?>
                                        <?= h($row['category_names'] ?? '') ?>
                                        &middot; <?= (int) $row['comment_count'] === 1 ? t('1 inlägg') : t('{count} inlägg', ['count' => (int) $row['comment_count']]) ?>
                                    </div>
                                </td>
                            <?php elseif ($key === 'status'): ?>
                                <td class="col-badge<?= $hidden ?>" data-col="status">
                                    <?= status_badge($row['status']) ?>
                                    <?php if ($row['resolution_code'] && in_array($row['status'], ['resolved', 'closed'], true)): ?>
                                        <div class="small muted resolution-label"><?= h(resolution_label($row['resolution_code'])) ?></div>
                                    <?php endif; ?>
                                </td>
                            <?php elseif ($key === 'priority'): ?>
                                <td class="col-badge<?= $hidden ?>" data-col="priority"><?= priority_badge($row['priority']) ?></td>
                            <?php elseif ($key === 'sla'): ?>
                                <td class="col-badge nowrap<?= $hidden ?>" data-col="sla" data-label="<?= t('Svarstid') ?>"><?= Sla::badge($row) ?></td>
                            <?php elseif ($key === 'category'): ?>
                                <td class="col-meta<?= $hidden ?>" data-col="category" data-label="<?= t('Kategori') ?>">
                                    <?php if ($row['category_names']): ?>
                                        <?php foreach (explode(', ', $row['category_names']) as $categoryName): ?>
                                            <span class="tag"><?= h($categoryName) ?></span>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <span class="muted">-</span>
                                    <?php endif; ?>
                                </td>
                            <?php elseif ($key === 'requester'): ?>
                                <td class="col-meta nowrap<?= $hidden ?>" data-col="requester" data-label="<?= t('Rapportör') ?>"><?= h($row['requester_name']) ?></td>
                            <?php elseif ($key === 'assignee'): ?>
                                <td class="col-meta nowrap<?= $hidden ?>" data-col="assignee" data-label="<?= t('Handläggare') ?>">
                                    <?php if ((int) $row['assigned_to'] === (int) $user['id']): ?>
                                        <strong title="<?= h($row['assignee_name']) ?>"><?= t('Jag') ?></strong>
                                    <?php elseif ($row['assignee_name']): ?>
                                        <?= h($row['assignee_name']) ?>
                                    <?php else: ?>
                                        <span class="muted">-</span>
                                    <?php endif; ?>
                                </td>
                            <?php elseif ($key === 'created'): ?>
                                <td class="nowrap small col-meta<?= $hidden ?>" data-col="created" data-label="<?= t('Inskickat') ?>"><?= h(format_datetime($row['created_at'])) ?></td>
                            <?php elseif ($key === 'updated' && $isDone): ?>
                                <?php $doneAt = $row['resolved_at'] ?: $row['closed_at']; ?>
                                <td class="nowrap small col-meta<?= $hidden ?>" data-col="updated" data-label="<?= t('Klar') ?>"><?= h(format_datetime($doneAt)) ?></td>
                            <?php elseif ($key === 'updated'): ?>
                                <td class="nowrap col-meta<?= $hidden ?>" data-col="updated" data-label="<?= t('Uppdaterad') ?>" title="<?= h(format_datetime($row['last_activity_at'])) ?>">
                                    <?= h(time_ago($row['last_activity_at'])) ?>
                                </td>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?= pagination($result['total'], $perPage, max(1, $filters['page']), $filters) ?>
<?php endif; ?>

<?php layout_footer(); ?>
