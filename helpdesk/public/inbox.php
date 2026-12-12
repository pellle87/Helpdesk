<?php
/**
 * Inkorgen: nya ärenden från användare som en operatör ska ta emot.
 */
require __DIR__ . '/../src/bootstrap.php';

$user  = Auth::requireOperator();
$items = Inbox::items();

require_once APP_ROOT . '/src/partials/attachments.php';

$operators  = Users::operators();
$categories = DB::all('SELECT id, name FROM categories WHERE is_active = 1 ORDER BY sort_order, name');

layout_header(t('Inkorg'), 'inbox');
?>

<div class="page-head">
    <div>
        <h1><?= t('Inkorg') ?></h1>
    </div>
</div>

<?php if (!Inbox::enabled()): ?>
    <div class="alert alert-info"><?= t('Inkorgen är avstängd. Nya ärenden skapas direkt.') ?></div>
<?php endif; ?>

<div class="inbox-list">
    <?php if (!$items): ?>
        <div class="card empty">
            <p><?= t('Inkorgen är tom.') ?></p>
        </div>
    <?php endif; ?>

    <?php foreach ($items as $item): ?>
        <?php
        $preview = preg_replace('/\s+/u', ' ', trim((string) $item['description']));
        $preview = mb_strlen($preview) > 300 ? mb_substr($preview, 0, 297) . '...' : $preview;
        ?>
        <?php
        $description = Tickets::description((int) $item['id']);
        $files       = $description ? (Attachments::forTicketGrouped((int) $item['id'])[(int) $description['id']] ?? []) : [];
        ?>
        <div class="card inbox-item" data-ticket="<?= (int) $item['id'] ?>" tabindex="0" role="button"
             aria-label="<?= h(t('Visa ärende #{id}', ['id' => (int) $item['id']])) ?>">
            <div class="inbox-item-main">
                <a href="<?= h(url('ticket.php', ['id' => (int) $item['id']])) ?>" class="inbox-subject">
                    <span class="muted">#<?= (int) $item['id'] ?></span>
                    <?= h($item['subject']) ?>
                </a>
                <div class="inbox-meta muted small">
                    <?= h($item['requester_name'] ?: $item['requester_email']) ?>
                    &middot; <?= h(time_ago($item['inbox_at'])) ?>
                    &middot; <?= h(type_labels()[$item['ticket_type']] ?? $item['ticket_type']) ?>
                    <?php if ($item['source'] === 'email'): ?>
                        &middot; <?= t('via mail') ?>
                    <?php endif; ?>
                    <?php if ($item['category_names']): ?>
                        &middot; <?= h($item['category_names']) ?>
                    <?php endif; ?>
                </div>
                <?php if ($preview !== ''): ?>
                    <p class="inbox-preview"><?= h($preview) ?></p>
                <?php endif; ?>
            </div>

            <?php $itemCategoryIds = implode(',', array_column(Tickets::categories((int) $item['id']), 'id')); ?>
            <div class="inbox-actions" data-categories="<?= h($itemCategoryIds) ?>" data-priority="<?= h($item['priority']) ?>"
                 data-assignee="<?= (int) $item['assigned_to'] ?>">
                <button type="button" class="btn btn-primary inbox-accept" data-ticket="<?= (int) $item['id'] ?>"><?= t('Skapa ärende') ?></button>
                <button type="button" class="btn inbox-accept" data-ticket="<?= (int) $item['id'] ?>" data-assign="1"><?= t('Skapa och ta ärendet') ?></button>
                <button type="button" class="btn btn-link inbox-reject" data-ticket="<?= (int) $item['id'] ?>"><?= t('Avvisa') ?></button>
            </div>

            <!-- Hela ärendet, visas i rutan när man klickar på det -->
            <template class="inbox-view-content">
                <div class="inbox-view-head">
                    <h2><span class="muted">#<?= (int) $item['id'] ?></span> <?= h($item['subject']) ?></h2>
                    <div class="muted small">
                        <?= h($item['requester_name'] ?: $item['requester_email']) ?>
                        <?php if ($item['requester_name'] && $item['requester_email']): ?>
                            &lt;<?= h($item['requester_email']) ?>&gt;
                        <?php endif; ?>
                        &middot; <?= h(format_datetime($item['created_at'])) ?>
                        &middot; <?= h(type_labels()[$item['ticket_type']] ?? $item['ticket_type']) ?>
                        <?php if ($item['source'] === 'email'): ?>
                            &middot; <?= t('via mail') ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="comment-body inbox-view-body">
                    <?php if ($description && !empty($description['body_html'])): ?>
                        <?= RichText::render($description['body_html'], (int) $item['id']) ?>
                    <?php elseif ($description): ?>
                        <?= format_body($description['body']) ?>
                    <?php else: ?>
                        <p class="muted"><?= t('Ingen beskrivning.') ?></p>
                    <?php endif; ?>
                </div>
                <?php render_attachments($files, false); ?>
            </template>
        </div>
    <?php endforeach; ?>
</div>

<!-- Ärendet i en ruta: läs det, sätt kategori, prioritet och handläggare och skapa det -->
<dialog id="inbox-view-dialog" class="dialog dialog-wide">
    <div class="inbox-view">
        <div class="inbox-view-main"></div>

        <form id="inbox-view-form" class="form inbox-view-side">
            <input type="hidden" name="ticket_id" value="">
            <input type="hidden" name="set_fields" value="1">

            <?php if ($categories): ?>
                <label><?= t('Kategorier') ?></label>
                <div class="inbox-accept-categories">
                    <?php foreach ($categories as $category): ?>
                        <label class="checkbox">
                            <input type="checkbox" name="category_ids[]" value="<?= (int) $category['id'] ?>">
                            <?= h($category['name']) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <label for="inbox-view-priority"><?= t('Prioritet') ?></label>
            <select id="inbox-view-priority" name="priority">
                <?php foreach (priority_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>

            <label for="inbox-view-assignee"><?= t('Handläggare') ?></label>
            <select id="inbox-view-assignee" name="assignee_id">
                <option value=""><?= t('Ingen') ?></option>
                <option value="<?= (int) $user['id'] ?>"><?= h(t('Jag ({name})', ['name' => $user['name']])) ?></option>
                <?php foreach ($operators as $operator): ?>
                    <?php if ((int) $operator['id'] !== (int) $user['id']): ?>
                        <option value="<?= (int) $operator['id'] ?>"><?= h($operator['name']) ?></option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select>

            <p class="muted small"><?= t('Användaren får sin bekräftelse när ärendet skapas.') ?></p>

            <div class="inbox-view-actions">
                <button type="submit" class="btn btn-primary"><?= t('Skapa ärende') ?></button>
                <button type="button" class="btn inbox-view-reject"><?= t('Avvisa') ?></button>
                <a href="#" class="btn btn-link inbox-view-open"><?= t('Öppna ärendesidan') ?></a>
                <button type="button" class="btn btn-link inbox-view-close"><?= t('Stäng') ?></button>
            </div>
        </form>
    </div>
</dialog>
<?php require APP_ROOT . '/src/partials/inbox_reject_dialog.php'; ?>

<?php layout_footer(); ?>
