<?php
/**
 * Instruktioner: skapa och redigera (bara operatörer).
 */
require __DIR__ . '/../src/bootstrap.php';

$user    = Auth::requireOperator();
$id      = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$article = $id ? Kb::find($id) : null;
$errors  = [];

if ($id && !$article) {
    flash('error', t('Instruktionen hittades inte.'));
    redirect('kb.php');
}

$form = [
    'title'     => $article['title'] ?? '',
    'category'  => $article['category'] ?? '',
    'body'      => $article['body'] ?? '',
    'is_public' => $article ? (bool) $article['is_public'] : true,
];
$groupIds    = $article ? Kb::groupIds((int) $article['id']) : [];
$companies   = $article ? Kb::companyNames((int) $article['id']) : [];
$accessUsers = $article ? Kb::accessUsers((int) $article['id']) : [];
$forManagers = $article ? (bool) $article['for_managers'] : false;

if (is_post()) {
    csrf_check();

    if (($_POST['action'] ?? '') === 'delete' && $article) {
        Kb::delete((int) $article['id']);
        flash('success', t('Instruktionen är borttagen.'));
        redirect('kb.php');
    }

    $form = [
        'title'     => trim((string) ($_POST['title'] ?? '')),
        'category'  => trim((string) ($_POST['category'] ?? '')),
        'body'      => (string) ($_POST['body'] ?? ''),
        'is_public' => !empty($_POST['is_public']),
    ];

    if ($form['title'] === '') {
        $errors[] = t('Ange en rubrik.');
    }

    if (trim($form['body']) === '') {
        $errors[] = t('Skriv instruktionen.');
    }

    if (!$errors) {
        $savedId = Kb::save($article ? (int) $article['id'] : null, $form, (int) $user['id']);

        // Vem som får se instruktionen
        Kb::setAccess(
            $savedId,
            !empty($_POST['for_managers']),
            (array) ($_POST['group_ids'] ?? []),
            (array) ($_POST['access_user_ids'] ?? []),
            (array) ($_POST['company_names'] ?? [])
        );

        // Bilagor: ta bort markerade, spara nya
        foreach ((array) ($_POST['remove_attachments'] ?? []) as $attachmentId) {
            Kb::deleteAttachment($savedId, (int) $attachmentId);
        }

        foreach (Kb::addAttachments($savedId, $_FILES['attachments'] ?? [], (int) $user['id']) as $uploadError) {
            flash('error', $uploadError);
        }

        flash('success', t('Instruktionen är sparad.'));
        redirect('kb_article.php', ['id' => $savedId]);
    }
}

$categories = Kb::categories($user);

layout_header($article ? t('Redigera instruktion') : t('Ny instruktion'), 'kb');
?>

<div class="page-head">
    <div>
        <a href="<?= h($article ? url('kb_article.php', ['id' => $article['id']]) : url('kb.php')) ?>" class="back-link"><?= t('&larr; Tillbaka') ?></a>
        <h1><?= $article ? t('Redigera instruktion') : t('Ny instruktion') ?></h1>
    </div>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<form method="post" class="card form kb-editor" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int) ($article['id'] ?? 0) ?>">

    <div class="row">
        <div>
            <label for="title"><?= t('Rubrik') ?></label>
            <input type="text" id="title" name="title" value="<?= h($form['title']) ?>" maxlength="200" required
                   placeholder="<?= t('t.ex. Så ansluter du till VPN hemifrån') ?>">
        </div>
        <div>
            <label for="category"><?= t('Kategori') ?></label>
            <input type="text" id="category" name="category" value="<?= h($form['category']) ?>" maxlength="100"
                   class="combo" autocomplete="off" data-options="<?= h(json_encode(array_values($categories), JSON_UNESCAPED_UNICODE)) ?>"
                   placeholder="<?= t('Välj eller skriv en ny, t.ex. Nätverk') ?>">
        </div>
    </div>

    <label class="checkbox">
        <input type="checkbox" name="is_public" value="1" <?= $form['is_public'] ? 'checked' : '' ?>>
        <?= t('Synlig för användare (annars bara för operatörer)') ?>
    </label>

    <fieldset class="access-block">
        <legend><?= t('Vem får se instruktionen') ?></legend>
        <p class="hint"><?= t('Väljer du inget ser alla användare instruktionen. Annars bara de du väljer här, plus operatörer.') ?></p>

        <?php if ($forManagers): ?>
            <label class="checkbox">
                <input type="checkbox" name="for_managers" value="1" checked>
                <?= t('Alla chefer (äldre inställning – använd hellre en grupp med cheferna)') ?>
            </label>
        <?php endif; ?>

        <?php
        // Bolagens grupper visas under Bolag, inte en gång till under Grupper
        $groupOptions = array_filter(
            Groups::options(),
            fn ($groupName, $groupId) => !Groups::isCompany($groupName) || in_array($groupId, $groupIds, true),
            ARRAY_FILTER_USE_BOTH
        );
        $companyOptions = Kb::companyOptions($companies);
        ?>
        <?php if ($groupOptions || $companyOptions): ?>
            <label><?= t('Bolag och grupper') ?></label>
            <details class="multi-dd">
                <summary class="multi-dd-summary"
                         data-empty="<?= h(t('Alla (välj bolag eller grupper för att begränsa)')) ?>"
                         data-many="<?= h(t('{n} valda')) ?>"></summary>
                <div class="multi-dd-panel">
                    <input type="text" class="multi-dd-filter" autocomplete="off" placeholder="<?= h(t('Sök bolag eller grupp')) ?>">

                    <?php if ($companyOptions): ?>
                        <div class="multi-dd-head"><?= t('Bolag') ?></div>
                        <?php foreach ($companyOptions as $company): ?>
                            <label class="checkbox multi-dd-item">
                                <input type="checkbox" name="company_names[]" value="<?= h($company) ?>"
                                       <?= in_array($company, $companies, true) ? 'checked' : '' ?>>
                                <span><?= h($company) ?></span>
                            </label>
                        <?php endforeach; ?>
                    <?php endif; ?>

                    <?php if ($groupOptions): ?>
                        <div class="multi-dd-head"><?= t('Grupper') ?></div>
                        <?php foreach ($groupOptions as $groupId => $groupName): ?>
                            <label class="checkbox multi-dd-item">
                                <input type="checkbox" name="group_ids[]" value="<?= $groupId ?>"
                                       <?= in_array($groupId, $groupIds, true) ? 'checked' : '' ?>>
                                <span><?= h($groupName) ?></span>
                            </label>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </details>
        <?php endif; ?>

        <label><?= t('Enskilda personer') ?></label>
        <?php user_select('access_user_ids[]', $accessUsers, t('Sök namn eller e-post')); ?>
    </fieldset>

    <label for="kb-body"><?= t('Instruktion') ?></label>

    <div class="kb-toolbar">
        <button type="button" class="btn btn-small" data-wrap="## " data-line="1" title="<?= t('Rubrik') ?>"><?= t('Rubrik') ?></button>
        <button type="button" class="btn btn-small" data-wrap="**" title="<?= t('Fet text') ?>"><strong>F</strong></button>
        <button type="button" class="btn btn-small" data-wrap="- " data-line="1" title="<?= t('Punktlista') ?>"><?= t('&bull; Lista') ?></button>
        <button type="button" class="btn btn-small" data-wrap="1. " data-line="1" title="<?= t('Numrerad lista') ?>"><?= t('1. Steg') ?></button>
        <button type="button" class="btn btn-small" data-wrap="`" title="<?= t('Kod') ?>"><?= t('Kod') ?></button>
        <button type="button" class="btn btn-small" id="kb-image-button" title="<?= t('Infoga bild') ?>"><?= t('&#128247; Bild') ?></button>
        <input type="file" id="kb-image-input" accept="image/png,image/jpeg,image/gif,image/webp" multiple hidden>

        <span class="kb-tabs">
            <button type="button" class="btn btn-small active" data-tab="write"><?= t('Skriv') ?></button>
            <button type="button" class="btn btn-small" data-tab="preview"><?= t('Förhandsgranska') ?></button>
        </span>
    </div>

    <textarea id="kb-body" name="body" rows="18" class="kb-textarea"
              placeholder="<?= t('Skriv steg för steg. Klistra in eller dra hit skärmdumpar så läggs de in automatiskt.') ?>"><?= h($form['body']) ?></textarea>
    <div id="kb-preview" class="kb-body kb-preview" hidden></div>

    <p class="hint">
        <code># Rubrik</code> &middot; <code>- punkt</code> &middot; <code>1. steg</code> &middot;
        <code>**fet**</code> &middot; <code>`kod`</code> &middot; <code>```</code> <?= t('för kodblock &middot;
        bilder läggs in som') ?> <code>[bild:12]</code>
    </p>

    <fieldset class="access-block kb-attachments-edit">
        <legend><?= t('Bilagor') ?></legend>
        <p class="hint"><?= t('Filer som användarna kan ladda ner, t.ex. PDF, Word eller Excel. Högst {size} per fil.', ['size' => format_megabytes(image_upload_limit())]) ?></p>

        <?php foreach ($article ? Kb::attachments((int) $article['id']) : [] as $attachment): ?>
            <label class="checkbox">
                <input type="checkbox" name="remove_attachments[]" value="<?= (int) $attachment['id'] ?>">
                <?= t('Ta bort') ?>
                <strong><?= h($attachment['original_name']) ?></strong>
                <span class="muted small">(<?= h(format_bytes((int) $attachment['size_bytes'])) ?>)</span>
            </label>
        <?php endforeach; ?>

        <input type="file" name="attachments[]" multiple>
    </fieldset>

    <div class="form-actions">
        <a href="<?= h($article ? url('kb_article.php', ['id' => $article['id']]) : url('kb.php')) ?>" class="btn"><?= t('Avbryt') ?></a>
        <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
    </div>
</form>

<dialog id="kb-library-dialog" class="dialog kb-library-dialog">
    <div class="kb-library">
        <div class="kb-library-toolbar">
            <h3 style="margin: 0;"><?= t('Infoga bild') ?></h3>
            <span class="spacer"></span>
            <button type="button" class="btn btn-small btn-primary kb-library-upload"><?= t('&#8682; Ladda upp nya') ?></button>
            <button type="button" class="btn btn-small" id="kb-library-close"><?= t('Stäng') ?></button>
        </div>

        <div class="kb-library-toolbar">
            <select class="kb-library-filter">
                <option value="all"><?= t('Alla bilder') ?></option>
                <option value="unused"><?= t('Oanvända') ?></option>
            </select>
            <span class="muted small kb-library-count"></span>
            <span class="spacer"></span>
            <button type="button" class="btn btn-small btn-danger kb-library-delete-unused"><?= t('Ta bort alla oanvända') ?></button>
        </div>

        <p class="hint" style="margin-top: 0;"><?= t('Klicka på en bild för att infoga den där markören står. Du kan också klistra in eller dra bilder direkt till texten.') ?></p>

        <div class="kb-library-grid"></div>
    </div>
</dialog>

<?php if ($article): ?>
    <form method="post" class="confirm" data-confirm="<?= t('Ta bort instruktionen och dess bilder?') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $article['id'] ?>">
        <input type="hidden" name="action" value="delete">
        <button type="submit" class="btn btn-small btn-danger"><?= t('Ta bort instruktionen') ?></button>
    </form>
<?php endif; ?>

<?php layout_footer(); ?>
