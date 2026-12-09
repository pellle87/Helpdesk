<?php
/**
 * Instruktioner: visa en instruktion.
 */
require __DIR__ . '/../src/bootstrap.php';

$user       = Auth::requireLogin();
$isOperator = Auth::isOperator($user);
$article    = Kb::find((int) ($_GET['id'] ?? 0));

if (!$article || !Kb::canRead($article, $user)) {
    http_response_code(404);
    layout_header(t('Hittades inte'), 'kb');
    echo '<div class="card empty"><p>Instruktionen finns inte eller så saknar du behörighet.</p></div>';
    layout_footer();
    exit;
}

// Räkna visningar från användare (inte när operatörer läser eller redigerar)
if (!$isOperator) {
    Kb::countView((int) $article['id']);
}

// Kommentarer: alla som får läsa instruktionen får kommentera
if (is_post()) {
    csrf_check();

    $articleId = (int) $article['id'];

    if (($_POST['action'] ?? '') === 'comment') {
        if (Kb::addComment($articleId, (int) $user['id'], (string) ($_POST['body'] ?? ''))) {
            flash('success', t('Kommentaren är sparad.'));
        }
    } elseif (($_POST['action'] ?? '') === 'delete_comment') {
        Kb::deleteComment($articleId, (int) ($_POST['comment_id'] ?? 0), $user);
        flash('success', t('Kommentaren är borttagen.'));
    }

    redirect('kb_article.php', ['id' => $articleId]);
}

layout_header($article['title'], 'kb');
?>

<div class="kb-article-page">
    <a href="<?= h(url('kb.php')) ?>" class="back-link"><?= t('&larr; Alla instruktioner') ?></a>

    <article class="card kb-article">
        <header class="kb-article-head">
            <div>
                <?php if ($article['category']): ?>
                    <div class="muted small"><?= h($article['category']) ?></div>
                <?php endif; ?>
                <h1><?= h($article['title']) ?></h1>
                <div class="muted small">
                    <?= t('Uppdaterad') ?> <?= h(format_datetime($article['updated_at'])) ?>
                    <?php if ($article['updated_by_name']): ?>
                        <?= t('av') ?> <?= h($article['updated_by_name']) ?>
                    <?php endif; ?>
                    <?php if ($isOperator): ?>
                        &middot; <?= t('{count} visningar', ['count' => (int) $article['views']]) ?>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($isOperator): ?>
                <div class="button-row" style="margin: 0;">
                    <?php if (!$article['is_public']): ?>
                        <span class="badge badge-internal"><?= t('Bara operatörer') ?></span>
                    <?php elseif (Kb::isRestricted($article)): ?>
                        <span class="badge badge-internal"><?= t('Begränsad') ?></span>
                    <?php endif; ?>
                    <a class="btn btn-small" href="<?= h(url('kb_edit.php', ['id' => $article['id']])) ?>"><?= t('Redigera') ?></a>
                </div>
            <?php endif; ?>
        </header>

        <div class="kb-body">
            <?= Kb::render($article['body']) ?>
        </div>

        <?php $attachments = Kb::attachments((int) $article['id']); ?>
        <?php if ($attachments): ?>
            <div class="kb-attachments">
                <h3><?= t('Bilagor') ?></h3>
                <ul>
                    <?php foreach ($attachments as $attachment): ?>
                        <li>
                            <a href="<?= h(url('kb_file.php', ['id' => (int) $attachment['id']])) ?>">
                                <span aria-hidden="true">&#128206;</span>
                                <?= h($attachment['original_name']) ?>
                            </a>
                            <span class="muted small"><?= h(format_bytes((int) $attachment['size_bytes'])) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </article>

    <?php $comments = Kb::comments((int) $article['id']); ?>
    <section class="kb-comments" id="kommentarer">
        <h3><?= t('Kommentarer') ?> <?php if ($comments): ?><span class="muted">(<?= count($comments) ?>)</span><?php endif; ?></h3>

        <?php foreach ($comments as $comment): ?>
            <div class="comment <?= in_array($comment['user_role'], ['operator', 'admin'], true) ? 'comment-staff' : '' ?>">
                <div class="comment-head">
                    <strong><?= h($comment['user_name'] ?? t('Borttagen användare')) ?></strong>
                    <span class="muted small"><?= h(format_datetime($comment['created_at'])) ?></span>

                    <?php if ($isOperator || (int) $comment['user_id'] === (int) $user['id']): ?>
                        <form method="post" class="confirm" style="margin-left: auto;" data-confirm="<?= h(t('Ta bort kommentaren?')) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete_comment">
                            <input type="hidden" name="comment_id" value="<?= (int) $comment['id'] ?>">
                            <button type="submit" class="btn btn-small btn-danger"><?= t('Ta bort') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
                <div class="comment-body"><?= format_body($comment['body']) ?></div>
            </div>
        <?php endforeach; ?>

        <form method="post" class="card form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="comment">
            <label for="kb-comment"><?= t('Skriv en kommentar') ?></label>
            <textarea id="kb-comment" name="body" rows="3" maxlength="5000" required
                      placeholder="<?= h(t('t.ex. en fråga, en rättelse eller ett tips till andra')) ?>"></textarea>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= t('Kommentera') ?></button>
            </div>
        </form>
    </section>

    <div class="card kb-help">
        <span><?= t('Löste det inte problemet?') ?></span>
        <a class="btn btn-primary" href="<?= h(url('ticket_new.php')) ?>"><?= t('Skapa ett ärende') ?></a>
    </div>
</div>

<?php layout_footer(); ?>
