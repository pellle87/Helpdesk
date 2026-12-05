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
    'page'   => (int) ($_GET['page'] ?? 1),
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

    <input type="search" name="q" value="<?= h($filters['q']) ?>" placeholder="Sök ämne, text, namn eller #nummer">

    <button type="submit" class="btn">Filtrera</button>
</form>

<?php if (!$result['rows']): ?>
    <div class="card empty">
        <p>Inga ärenden hittades.</p>
    </div>
<?php else: ?>
    <div class="card table-wrap">
        <table class="table tickets-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Ämne</th>
                    <th>Status</th>
                    <th>Prioritet</th>
                    <?php if ($isOperator): ?>
                        <th>Beställare</th>
                        <th>Handläggare</th>
                    <?php endif; ?>
                    <th>Uppdaterad</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $row): ?>
                    <tr class="clickable" data-href="<?= h(url('ticket.php', ['id' => $row['id']])) ?>">
                        <td class="muted"><?= (int) $row['id'] ?></td>
                        <td>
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
                        <td><?= status_badge($row['status']) ?></td>
                        <td><?= priority_badge($row['priority']) ?></td>
                        <?php if ($isOperator): ?>
                            <td><?= h($row['requester_name']) ?></td>
                            <td><?= $row['assignee_name'] ? h($row['assignee_name']) : '<span class="muted">-</span>' ?></td>
                        <?php endif; ?>
                        <td class="nowrap" title="<?= h(format_datetime($row['last_activity_at'])) ?>">
                            <?= h(time_ago($row['last_activity_at'])) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?= pagination($result['total'], Tickets::PER_PAGE, max(1, $filters['page']), $filters) ?>
<?php endif; ?>

<?php layout_footer(); ?>
