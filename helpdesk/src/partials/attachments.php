<?php
/**
 * Skriv ut bilagor för en kommentar.
 */
function render_attachments(array $list, bool $lightbox = true): void
{
    if (!$list) {
        return;
    }

    $images = array_filter($list, fn ($a) => Attachments::isImage($a));
    $files  = array_filter($list, fn ($a) => !Attachments::isImage($a));
    ?>
    <?php if ($images): ?>
        <div class="thumbs">
            <?php foreach ($images as $att): ?>
                <a href="<?= h(url('attachment.php', ['id' => $att['id'], 'inline' => 1])) ?>" class="thumb<?= $lightbox ? ' lightbox' : '' ?>"<?= $lightbox ? '' : ' target="_blank" rel="noopener"' ?> title="<?= h($att['original_name']) ?>">
                    <img src="<?= h(url('attachment.php', ['id' => $att['id'], 'inline' => 1])) ?>" alt="<?= h($att['original_name']) ?>" loading="lazy">
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($files): ?>
        <ul class="attachment-list">
            <?php foreach ($files as $att): ?>
                <li>
                    <a href="<?= h(url('attachment.php', ['id' => $att['id']])) ?>">&#128206; <?= h($att['original_name']) ?></a>
                    <span class="muted small"><?= h(format_bytes((int) $att['size_bytes'])) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php
}
