<?php
/**
 * Inkorgen: nya ärenden från användare som en operatör ska ta emot.
 */
require __DIR__ . '/../src/bootstrap.php';

Auth::requireOperator();

$items = Inbox::items();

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
        <div class="card inbox-item" data-ticket="<?= (int) $item['id'] ?>">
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
            <div class="inbox-actions" data-categories="<?= h($itemCategoryIds) ?>" data-priority="<?= h($item['priority']) ?>">
                <button type="button" class="btn btn-primary inbox-accept" data-ticket="<?= (int) $item['id'] ?>"><?= t('Skapa ärende') ?></button>
                <button type="button" class="btn inbox-accept" data-ticket="<?= (int) $item['id'] ?>" data-assign="1"><?= t('Skapa och ta ärendet') ?></button>
                <button type="button" class="btn btn-link inbox-reject" data-ticket="<?= (int) $item['id'] ?>"><?= t('Avvisa') ?></button>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php require APP_ROOT . '/src/partials/inbox_accept_dialog.php'; ?>
<?php require APP_ROOT . '/src/partials/inbox_reject_dialog.php'; ?>

<?php layout_footer(); ?>
