<?php
/**
 * Instruktioner: alla uppladdade bilder (bara operatörer).
 * Visar var varje bild används och låter en ta bort oanvända bilder.
 */
require __DIR__ . '/../src/bootstrap.php';

Auth::requireOperator();

layout_header(t('Bilder i instruktioner'), 'kb');
?>

<div class="page-head">
    <div>
        <a href="<?= h(url('kb.php')) ?>" class="back-link"><?= t('&larr; Instruktioner') ?></a>
        <h1><?= t('Bilder') ?></h1>
        <p class="muted"><?= t('Alla bilder som laddats upp till instruktionerna. Bilder som inte används i någon instruktion kan tas bort.') ?></p>
    </div>
</div>

<div class="card kb-library-page">
    <div class="kb-library">
        <div class="kb-library-toolbar">
            <select class="kb-library-filter">
                <option value="all"><?= t('Alla bilder') ?></option>
                <option value="unused"><?= t('Oanvända') ?></option>
            </select>
            <span class="muted small kb-library-count"></span>
            <span class="spacer"></span>
            <button type="button" class="btn btn-small kb-library-upload"><?= t('&#8682; Ladda upp') ?></button>
            <button type="button" class="btn btn-small btn-danger kb-library-delete-unused"><?= t('Ta bort alla oanvända') ?></button>
            <input type="file" id="kb-image-input" accept="image/png,image/jpeg,image/gif,image/webp" multiple hidden>
        </div>

        <div class="kb-library-grid"></div>
    </div>
</div>

<?php layout_footer(); ?>
