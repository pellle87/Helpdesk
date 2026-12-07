<?php
/**
 * Instruktioner: lista och sök.
 */
require __DIR__ . '/../src/bootstrap.php';

$user       = Auth::requireLogin();
$isOperator = Auth::isOperator($user);
$q          = trim((string) ($_GET['q'] ?? ''));
$category   = trim((string) ($_GET['category'] ?? ''));
$articles   = Kb::search($user, $q, $category);
$categories = Kb::categories($user);

// Gruppera per kategori när man inte söker
$grouped = [];

foreach ($articles as $article) {
    $grouped[$article['category'] ?: t('Övrigt')][] = $article;
}

layout_header(t('Instruktioner'), 'kb');
?>

<div class="page-head">
    <div>
        <h1><?= t('Instruktioner') ?></h1>
        <p class="muted"><?= t('Korta guider för att lösa vanliga problem själv.') ?></p>
    </div>

    <?php if ($isOperator): ?>
        <div class="actions">
            <a class="btn" href="<?= h(url('kb_images.php')) ?>"><?= t('Bilder') ?></a>
            <a class="btn btn-primary" href="<?= h(url('kb_edit.php')) ?>"><?= t('+ Ny instruktion') ?></a>
        </div>
    <?php endif; ?>
</div>

<form method="get" class="filters card">
    <input type="search" name="q" value="<?= h($q) ?>" placeholder="<?= t('Sök, t.ex. skrivare, vpn eller lösenord') ?>" autofocus>

    <?php if ($categories): ?>
        <select name="category">
            <option value=""><?= t('Alla kategorier') ?></option>
            <?php foreach ($categories as $cat): ?>
                <option value="<?= h($cat) ?>" <?= $cat === $category ? 'selected' : '' ?>><?= h($cat) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>

    <button type="submit" class="btn"><?= t('Sök') ?></button>
</form>

<?php if (!$articles): ?>
    <div class="card empty">
        <p>
            <?php if ($q !== '' || $category !== ''): ?>
                <?= t('Inga instruktioner matchar sökningen.') ?>
            <?php elseif ($isOperator): ?>
                <?= t('Inga instruktioner ännu. Skapa den första med knappen ovan.') ?>
            <?php else: ?>
                <?= t('Inga instruktioner ännu.') ?>
            <?php endif; ?>
        </p>
        <?php if (!$isOperator): ?>
            <a class="btn btn-primary" href="<?= h(url('ticket_new.php')) ?>"><?= t('Skapa ett ärende i stället') ?></a>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="kb-categories">
    <?php foreach ($grouped as $groupName => $items): ?>
        <section class="kb-category">
        <h2 class="kb-category-title">
            <?= h($groupName) ?>
            <span class="kb-category-count"><?= count($items) ?></span>
        </h2>

        <div class="kb-grid">
            <?php foreach ($items as $article): ?>
                <?php $thumb = Kb::firstImage($article['body']); ?>
                <a class="card kb-card<?= $thumb ? ' has-thumb' : '' ?>" href="<?= h(url('kb_article.php', ['id' => $article['id']])) ?>">
                    <?php if ($thumb): ?>
                        <img class="kb-card-thumb" src="<?= h(url('kb_image.php', ['id' => $thumb])) ?>" alt="" loading="lazy">
                    <?php endif; ?>
                    <strong><?= h($article['title']) ?></strong>
                    <span class="kb-card-preview small"><?= Kb::preview($article['body']) ?></span>
                    <span class="kb-card-meta small muted">
                        <?php if (!$article['is_public']): ?>
                            <span class="badge badge-internal"><?= t('Bara operatörer') ?></span>
                        <?php endif; ?>
                        <?= t('Uppdaterad') ?> <?= h(date('Y-m-d', strtotime($article['updated_at']))) ?>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
        </section>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php layout_footer(); ?>
