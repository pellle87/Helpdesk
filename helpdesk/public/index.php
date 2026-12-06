<?php
/**
 * Ärendelista. Användare ser sina egna ärenden, operatörer ser alla.
 */
require __DIR__ . '/../src/bootstrap.php';

$user       = Auth::requireLogin();
$isOperator = Auth::isOperator($user);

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

$result   = Tickets::listFor($user, $filters);
$counters = $isOperator ? Tickets::counters($user) : [];

layout_header('Ärenden', 'tickets');
?>

<div class="page-head">
    <h1><?= $isOperator ? 'Ärenden' : 'Mina ärenden' ?></h1>
    <div class="actions">
        <a class="btn" href="<?= h(url('order.php')) ?>">Ny beställning</a>
        <a class="btn btn-primary" href="<?= h(url('ticket_new.php')) ?>">+ Nytt ärende</a>
    </div>
</div>

<?php if ($isOperator): ?>
    <div class="stats">
        <a class="stat" href="?view=all&status=new">
            <span class="stat-value"><?= (int) ($counters['new_count'] ?? 0) ?></span>
            <span class="stat-label">Nya</span>
        </a>
        <a class="stat" href="?view=unassigned&status=active">
            <span class="stat-value"><?= (int) ($counters['unassigned_count'] ?? 0) ?></span>
            <span class="stat-label">Ej tilldelade</span>
        </a>
        <a class="stat" href="?view=mine&status=active">
            <span class="stat-value"><?= (int) ($counters['mine_count'] ?? 0) ?></span>
            <span class="stat-label">Mina</span>
        </a>
        <a class="stat" href="?view=all&status=pending">
            <span class="stat-value"><?= (int) ($counters['pending_count'] ?? 0) ?></span>
            <span class="stat-label">Väntar på svar</span>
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
    <a href="<?= h($tabUrl('active')) ?>" class="<?= $filters['status'] === 'active' ? 'active' : '' ?>">Aktiva</a>
    <a href="<?= h($tabUrl('done')) ?>" class="<?= $isDone ? 'active' : '' ?>">Avklarade</a>
    <a href="<?= h($tabUrl('all')) ?>" class="<?= $filters['status'] === 'all' ? 'active' : '' ?>">Alla</a>
</nav>

<form method="get" class="filters card">
    <?php if ($isOperator): ?>
        <select name="view">
            <option value="all"         <?= $filters['view'] === 'all' ? 'selected' : '' ?>>Alla ärenden</option>
            <option value="mine"        <?= $filters['view'] === 'mine' ? 'selected' : '' ?>>Tilldelade mig</option>
            <option value="unassigned"  <?= $filters['view'] === 'unassigned' ? 'selected' : '' ?>>Ej tilldelade</option>
            <option value="my_requests" <?= $filters['view'] === 'my_requests' ? 'selected' : '' ?>>Där jag deltar</option>
        </select>
    <?php endif; ?>

    <select name="status">
        <option value="active" <?= $filters['status'] === 'active' ? 'selected' : '' ?>>Aktiva</option>
        <option value="done"   <?= $filters['status'] === 'done' ? 'selected' : '' ?>>Avklarade</option>
        <option value="all"    <?= $filters['status'] === 'all' ? 'selected' : '' ?>>Alla statusar</option>
        <?php foreach (status_labels() as $key => $label): ?>
            <option value="<?= h($key) ?>" <?= $filters['status'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
    </select>

    <select name="type">
        <option value="">Ärenden och beställningar</option>
        <?php foreach (type_labels() as $key => $label): ?>
            <option value="<?= h($key) ?>" <?= $filters['type'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
    </select>

    <?php if ($isDone): ?>
        <select name="resolution">
            <option value="">Alla orsaker</option>
            <?php foreach (resolution_labels() as $key => $label): ?>
                <option value="<?= h($key) ?>" <?= $filters['resolution'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>

    <input type="search" name="q" value="<?= h($filters['q']) ?>"
           placeholder="<?= $isDone ? 'Sök bland avklarade: ämne, text, namn eller #nummer' : 'Sök ämne, text, namn eller #nummer' ?>">

    <?php if ($filters['sort'] !== ''): ?>
        <input type="hidden" name="sort" value="<?= h($filters['sort']) ?>">
        <input type="hidden" name="dir" value="<?= h($filters['dir']) ?>">
    <?php endif; ?>

    <button type="submit" class="btn">Filtrera</button>
</form>

<?php if (!$result['rows']): ?>
    <div class="card empty">
        <p><?= $isDone ? 'Inga avklarade ärenden hittades.' : 'Inga ärenden hittades.' ?></p>
    </div>
<?php else: ?>
    <div class="card table-wrap">
        <table class="table tickets-table">
            <thead>
                <tr>
                    <?= sort_header('#', 'id', $filters) ?>
                    <?= sort_header('Ämne', 'subject', $filters) ?>
                    <?= sort_header('Status', 'status', $filters) ?>
                    <?= sort_header('Prioritet', 'priority', $filters) ?>
                    <?php if ($isOperator): ?>
                        <?= sort_header('Rapportör', 'requester', $filters) ?>
                        <?= sort_header('Handläggare', 'assignee', $filters) ?>
                    <?php endif; ?>
                    <?= sort_header('Inskickat', 'created', $filters) ?>
                    <?= $isDone ? sort_header('Klarmarkerat', 'done', $filters) : sort_header('Uppdaterad', 'updated', $filters) ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $row): ?>
                    <tr class="clickable" data-href="<?= h(url('ticket.php', ['id' => $row['id']])) ?>">
                        <td class="muted col-id">#<?= (int) $row['id'] ?></td>
                        <td class="col-subject">
                            <a href="<?= h(url('ticket.php', ['id' => $row['id']])) ?>" class="ticket-subject">
                                <?= h($row['subject']) ?>
                            </a>
                            <div class="small muted">
                                <?php if ($row['ticket_type'] === 'order'): ?>
                                    <span class="badge badge-order">Beställning</span>
                                <?php endif; ?>
                                <?= h($row['category_name'] ?? '') ?>
                                &middot; <?= (int) $row['comment_count'] ?> inlägg
                            </div>
                        </td>
                        <td class="col-badge">
                            <?= status_badge($row['status']) ?>
                            <?php if ($row['resolution_code'] && in_array($row['status'], ['resolved', 'closed'], true)): ?>
                                <div class="small muted resolution-label"><?= h(resolution_label($row['resolution_code'])) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="col-badge"><?= priority_badge($row['priority']) ?></td>
                        <?php if ($isOperator): ?>
                            <td class="col-meta nowrap" data-label="Rapportör"><?= h($row['requester_name']) ?></td>
                            <td class="col-meta nowrap" data-label="Handläggare">
                                <?php if ((int) $row['assigned_to'] === (int) $user['id']): ?>
                                    <strong title="<?= h($row['assignee_name']) ?>">Jag</strong>
                                <?php elseif ($row['assignee_name']): ?>
                                    <?= h($row['assignee_name']) ?>
                                <?php else: ?>
                                    <span class="muted">-</span>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td class="nowrap small col-meta" data-label="Inskickat"><?= h(format_datetime($row['created_at'])) ?></td>
                        <?php if ($isDone): ?>
                            <?php $doneAt = $row['resolved_at'] ?: $row['closed_at']; ?>
                            <td class="nowrap small col-meta" data-label="Klar"><?= h(format_datetime($doneAt)) ?></td>
                        <?php else: ?>
                            <td class="nowrap col-meta" data-label="Uppdaterad" title="<?= h(format_datetime($row['last_activity_at'])) ?>">
                                <?= h(time_ago($row['last_activity_at'])) ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?= pagination($result['total'], Tickets::PER_PAGE, max(1, $filters['page']), $filters) ?>
<?php endif; ?>

<?php layout_footer(); ?>
