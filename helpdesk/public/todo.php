<?php
/**
 * Att göra för operatörer: personlig lista och gemensamma listor.
 */
require __DIR__ . '/../src/bootstrap.php';

$user   = Auth::requireOperator();
$userId = (int) $user['id'];

// ---------------------------------------------------------
// Skapa, ändra och ta bort listor
// ---------------------------------------------------------
if (is_post()) {
    csrf_check();

    $action    = $_POST['action'] ?? '';
    $name      = (string) ($_POST['name'] ?? '');
    $memberIds = is_array($_POST['members'] ?? null) ? $_POST['members'] : [];

    if ($action === 'create_list') {
        $listId = Todos::createList($userId, $name, $memberIds);

        flash('success', t('Listan är skapad.'));
        redirect('todo.php', ['list' => $listId]);
    }

    $list = Todos::findForUser((int) ($_POST['list_id'] ?? 0), $userId);

    if (!$list) {
        flash('error', t('Listan hittades inte.'));
        redirect('todo.php');
    }

    $isOwner = (int) $list['owner_id'] === $userId;

    if ($action === 'update_list' && $isOwner && !$list['is_personal']) {
        Todos::updateList((int) $list['id'], $userId, $name, $memberIds);
        flash('success', t('Listan är sparad.'));
    }

    if ($action === 'delete_list' && $isOwner && !$list['is_personal']) {
        Todos::deleteList((int) $list['id']);
        flash('success', t('Listan är borttagen.'));
        redirect('todo.php');
    }

    if ($action === 'clear_done') {
        Todos::clearDone((int) $list['id']);
        flash('success', t('Klara punkter är borttagna.'));
    }

    redirect('todo.php', ['list' => $list['id']]);
}

// ---------------------------------------------------------
// Visa
// ---------------------------------------------------------
$lists    = Todos::listsFor($userId);
$current  = Todos::findForUser((int) ($_GET['list'] ?? 0), $userId) ?? Todos::personalList($userId);
$listId   = (int) $current['id'];
$isOwner  = (int) $current['owner_id'] === $userId;
$members  = Todos::members($listId);
$items    = Todos::items($listId);
$open     = array_filter($items, fn ($i) => $i['done_at'] === null);
$done     = array_filter($items, fn ($i) => $i['done_at'] !== null);
$memberIdList = array_map('intval', array_column($members, 'id'));
$operators    = Users::operators();
$today        = date('Y-m-d');

/**
 * Skriv ut en punkt.
 */
function render_todo(array $item, string $today, bool $showAssignee): void
{
    $isDone    = $item['done_at'] !== null;
    $isOverdue = !$isDone && $item['due_date'] !== null && $item['due_date'] < $today;
    $isToday   = !$isDone && $item['due_date'] === $today;

    $title = h($item['title']);

    // "#123" blir en länk till ärendet
    if ($item['ticket_id']) {
        $title = preg_replace(
            '/#' . (int) $item['ticket_id'] . '\b/',
            '<a href="' . h(url('ticket.php', ['id' => $item['ticket_id']])) . '" title="' . h($item['ticket_subject'] ?? '') . '">#' . (int) $item['ticket_id'] . '</a>',
            $title,
            1
        );
    }
    ?>
    <li class="todo-item <?= $isDone ? 'done' : '' ?>" data-id="<?= (int) $item['id'] ?>">
        <label class="todo-check">
            <input type="checkbox" class="todo-toggle" <?= $isDone ? 'checked' : '' ?>>
            <span class="todo-title"><?= $title ?></span>
        </label>

        <span class="todo-meta">
            <?php if ($showAssignee && $item['assignee_name']): ?>
                <span class="badge"><?= h($item['assignee_name']) ?></span>
            <?php endif; ?>

            <?php if ($item['due_date']): ?>
                <span class="badge <?= $isOverdue ? 'prio-urgent' : ($isToday ? 'prio-high' : '') ?>">
                    <?= $isToday ? t('Idag') : h(date('j/n', strtotime($item['due_date']))) ?>
                </span>
            <?php endif; ?>

            <?php if ($isDone): ?>
                <span class="muted small"><?= h($item['done_by_name'] ?? '') ?> &middot; <?= h(time_ago($item['done_at'])) ?></span>
            <?php endif; ?>

            <button type="button" class="icon-btn todo-delete" title="<?= t('Ta bort') ?>">&times;</button>
        </span>
    </li>
    <?php
}

layout_header(t('Att göra'), 'todo');
?>

<div class="page-head">
    <h1><?= t('Att göra') ?></h1>
</div>

<div class="todo-layout">

    <!-- Listor -->
    <aside>
        <div class="card todo-lists">
            <h3><?= t('Listor') ?></h3>
            <ul>
                <?php foreach ($lists as $list): ?>
                    <li>
                        <a href="<?= h(url('todo.php', ['list' => $list['id']])) ?>" class="<?= (int) $list['id'] === $listId ? 'active' : '' ?>">
                            <span>
                                <?= $list['is_personal'] ? '&#128100;' : '&#128101;' ?>
                                <?= h($list['is_personal'] ? t('Mina att göra') : $list['name']) ?>
                            </span>
                            <?php if ($list['open_count'] > 0): ?>
                                <span class="count"><?= (int) $list['open_count'] ?></span>
                            <?php endif; ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

        <details class="card">
            <summary><strong><?= t('+ Ny gemensam lista') ?></strong></summary>

            <form method="post" class="form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_list">

                <label for="new-list-name"><?= t('Namn') ?></label>
                <input type="text" id="new-list-name" name="name" required maxlength="100" placeholder="<?= t('t.ex. Flytt av kontoret') ?>">

                <label><?= t('Operatörer') ?></label>
                <div class="member-picker">
                    <?php foreach ($operators as $operator): ?>
                        <?php if ((int) $operator['id'] === $userId) continue; ?>
                        <label class="checkbox">
                            <input type="checkbox" name="members[]" value="<?= (int) $operator['id'] ?>">
                            <?= h($operator['name']) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
                <p class="hint"><?= t('Du är alltid med i listor du skapar.') ?></p>

                <button type="submit" class="btn btn-primary btn-block"><?= t('Skapa lista') ?></button>
            </form>
        </details>
    </aside>

    <!-- Vald lista -->
    <section>
        <div class="card">
            <div class="todo-head">
                <div>
                    <h2><?= h($current['is_personal'] ? t('Mina att göra') : $current['name']) ?></h2>
                    <?php if ($current['is_personal']): ?>
                        <p class="muted small"><?= t('Bara du ser den här listan.') ?></p>
                    <?php else: ?>
                        <div class="todo-members">
                            <?php foreach ($members as $member): ?>
                                <span class="avatar small" title="<?= h($member['name']) ?>"><?= h(mb_strtoupper(mb_substr($member['name'], 0, 1))) ?></span>
                            <?php endforeach; ?>
                            <span class="muted small"><?= h(implode(', ', array_column($members, 'name'))) ?></span>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($isOwner && !$current['is_personal']): ?>
                    <button type="button" class="btn btn-small" id="edit-list-toggle"><?= t('Redigera lista') ?></button>
                <?php endif; ?>
            </div>

            <?php if ($isOwner && !$current['is_personal']): ?>
                <div id="edit-list" class="todo-edit" hidden>
                    <form method="post" class="form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="update_list">
                        <input type="hidden" name="list_id" value="<?= $listId ?>">

                        <label for="list-name"><?= t('Namn') ?></label>
                        <input type="text" id="list-name" name="name" value="<?= h($current['name']) ?>" required maxlength="100">

                        <label><?= t('Operatörer') ?></label>
                        <div class="member-picker">
                            <?php foreach ($operators as $operator): ?>
                                <?php if ((int) $operator['id'] === $userId) continue; ?>
                                <label class="checkbox">
                                    <input type="checkbox" name="members[]" value="<?= (int) $operator['id'] ?>"
                                        <?= in_array((int) $operator['id'], $memberIdList, true) ? 'checked' : '' ?>>
                                    <?= h($operator['name']) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
                        </div>
                    </form>

                    <form method="post" class="confirm" data-confirm="<?= t('Ta bort listan och alla punkter i den?') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_list">
                        <input type="hidden" name="list_id" value="<?= $listId ?>">
                        <button type="submit" class="btn btn-small btn-danger"><?= t('Ta bort listan') ?></button>
                    </form>
                </div>
            <?php endif; ?>

            <!-- Ny punkt -->
            <form id="todo-add" class="todo-add" data-list="<?= $listId ?>">
                <input type="text" name="title" placeholder="<?= t('Lägg till... (skriv #123 för att koppla till ett ärende)') ?>" maxlength="255" required autocomplete="off">
                <input type="date" name="due_date" title="<?= t('Klart senast') ?>">

                <?php if (!$current['is_personal']): ?>
                    <select name="assigned_to" title="<?= t('Ansvarig') ?>">
                        <option value=""><?= t('Ingen ansvarig') ?></option>
                        <?php foreach ($members as $member): ?>
                            <option value="<?= (int) $member['id'] ?>"><?= h($member['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary"><?= t('Lägg till') ?></button>
            </form>

            <div id="todo-items">
                <?php if (!$open): ?>
                    <p class="muted todo-empty"><?= t('Inget att göra här. &#127881;') ?></p>
                <?php else: ?>
                    <ul class="todo-list">
                        <?php foreach ($open as $item): ?>
                            <?php render_todo($item, $today, !$current['is_personal']); ?>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <?php if ($done): ?>
                    <details class="todo-done">
                        <summary><?= t('Klara (') ?><?= count($done) ?>)</summary>
                        <ul class="todo-list">
                            <?php foreach ($done as $item): ?>
                                <?php render_todo($item, $today, !$current['is_personal']); ?>
                            <?php endforeach; ?>
                        </ul>
                        <form method="post" class="confirm" data-confirm="<?= t('Ta bort alla klara punkter?') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="clear_done">
                            <input type="hidden" name="list_id" value="<?= $listId ?>">
                            <button type="submit" class="btn btn-small"><?= t('Rensa klara') ?></button>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
        </div>
    </section>
</div>

<?php layout_footer(); ?>
