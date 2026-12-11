<?php
/**
 * Skapa nytt ärende manuellt. Operatörer kan skapa ärenden åt andra.
 */
require __DIR__ . '/../src/bootstrap.php';

$user       = Auth::requireLogin();
$isOperator = Auth::isOperator($user);
$categories = DB::all('SELECT * FROM categories WHERE is_active = 1 ORDER BY sort_order, name');

$errors = [];

// Uppföljning av ett stängt ärende: förifyll ämne och text
$followup = null;

if (!empty($_GET['followup'])) {
    $followup = Tickets::find((int) $_GET['followup']);

    if ($followup && !Tickets::canView($followup, $user)) {
        $followup = null;
    }
}

$form   = [
    'subject'         => $followup ? t('Uppföljning: ') . $followup['subject'] : '',
    'body'            => $followup ? t('Uppföljning av ärende #') . $followup['id'] . "\n\n" : '',
    'category_id'     => '',
    'priority'        => 'normal',
    'requester_email' => '',
];

$bodyHtml = null;

if (is_post()) {
    csrf_check();

    foreach ($form as $key => $default) {
        $form[$key] = trim((string) ($_POST[$key] ?? $default));
    }

    // Formaterad beskrivning från redigeraren (rensas på servern)
    $rich         = RichText::fromRequest('body');
    $form['body'] = $rich['text'];
    $bodyHtml     = $rich['html'];

    $files = Attachments::normalizeFiles($_FILES['files'] ?? null);

    if ($form['subject'] === '') {
        $errors[] = t('Ange ett ämne.');
    }

    if ($form['body'] === '') {
        $errors[] = t('Beskriv ärendet.');
    }

    // Kategori och prioritet sätter operatören när ärendet tas emot från inkorgen
    if (!$isOperator) {
        $form['category_id'] = '';
        $form['priority']    = 'normal';
    }

    if ($form['category_id'] !== '' && !DB::value('SELECT 1 FROM categories WHERE id = ? AND is_active = 1', [(int) $form['category_id']])) {
        $form['category_id'] = '';
    }

    if (!array_key_exists($form['priority'], priority_labels())) {
        $form['priority'] = 'normal';
    }

    // Operatörer kan ange en annan rapportör
    $requester = $user;

    if ($isOperator && $form['requester_email'] !== '') {
        if (!filter_var($form['requester_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = t('Ogiltig e-postadress för rapportören.');
        } elseif (Users::isServiceAccount($form['requester_email'])) {
            $errors[] = t('API-konton kan bara skapa ärenden via API:t.');
        }
    }

    $errors = array_merge($errors, Attachments::validateUploads($files));

    if (!$errors) {
        if ($isOperator && $form['requester_email'] !== '') {
            $requester = Users::findOrCreate($form['requester_email'], '', 'email');
        }

        $result = Tickets::create([
            'subject'      => $form['subject'],
            'body'         => $form['body'],
            'body_html'    => $bodyHtml,
            'requester_id' => (int) $requester['id'],
            'created_by'   => (int) $user['id'],
            'category_id'  => (int) $form['category_id'] ?: null,
            'priority'     => $form['priority'],
            'source'       => (int) $requester['id'] === (int) $user['id'] ? 'web' : 'operator',
            'ticket_type'  => 'incident',
        ]);

        Attachments::saveUploads($files, $result['ticket_id'], $result['comment_id'], (int) $user['id']);

        // Operatören som skapar ett ärende åt någon annan blir handläggare
        if ((int) $requester['id'] !== (int) $user['id']) {
            Tickets::setField($result['ticket_id'], 'assigned_to', (int) $user['id'], (int) $user['id']);
        }

        // @-taggade personer blir deltagare och får ett eget mail
        $mentioned = Mentions::process(
            (int) $result['ticket_id'],
            (int) $result['comment_id'],
            $form['body'],
            (array) ($_POST['mentions'] ?? []),
            false,
            (int) $user['id']
        );

        // Ärenden från användare går via inkorgen, operatörers skapas direkt
        Inbox::afterCreate((int) $result['ticket_id'], (int) $result['comment_id'], $user, $mentioned);
        Notifier::mentioned((int) $result['ticket_id'], (int) $result['comment_id'], $mentioned, (int) $user['id']);

        // I inkorgen förklarar ärendesidan själv att ärendet väntar på att tas emot
        if (!Inbox::appliesTo($user)) {
            flash('success', t('Ärende #') . $result['ticket_id'] . t(' har skapats.'));
        }
        redirect('ticket.php', ['id' => $result['ticket_id']]);
    }
}

layout_header(t('Nytt ärende'), 'new');
?>

<div class="narrow-page">

<div class="page-head">
    <h1><?= t('Nytt ärende') ?></h1>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<?php if (!$isOperator && Kb::countVisible($user) > 0): ?>
    <div class="alert alert-info form-narrow">
        <?= t('Tips: kolla') ?> <a href="<?= h(url('kb.php')) ?>"><?= t('Instruktioner') ?></a><?= t(', det kanske redan finns en lösning.') ?>
    </div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card form form-narrow">
    <?= csrf_field() ?>

    <?php if ($isOperator): ?>
        <label for="requester_email"><?= t('Rapportör') ?></label>
        <input type="email" id="requester_email" name="requester_email"
               value="<?= h($form['requester_email']) ?>"
               class="user-autocomplete" autocomplete="off"
               placeholder="<?= t('Börja skriva namn eller e-post (tomt = du själv)') ?>">
        <p class="hint"><?= t('Finns inte adressen skapas användaren automatiskt och får mail om ärendet.') ?></p>
    <?php endif; ?>

    <label for="subject"><?= t('Ämne') ?></label>
    <input type="text" id="subject" name="subject" value="<?= h($form['subject']) ?>" maxlength="255" required>

    <?php if ($isOperator): ?>
        <div class="row">
            <div>
                <label for="category_id"><?= t('Kategori') ?></label>
                <select id="category_id" name="category_id">
                    <option value=""><?= t('Välj kategori') ?></option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= (int) $category['id'] ?>" <?= (string) $category['id'] === $form['category_id'] ? 'selected' : '' ?>>
                            <?= h($category['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="priority"><?= t('Prioritet') ?></label>
                <select id="priority" name="priority">
                    <?php foreach (priority_labels() as $key => $label): ?>
                        <option value="<?= h($key) ?>" <?= $form['priority'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
    <?php endif; ?>

    <label for="body"><?= t('Beskrivning') ?></label>
    <textarea id="body" name="body" rows="8" required class="rich-input mention-input" data-html="<?= h($bodyHtml ?? '') ?>"
              placeholder="<?= t('Beskriv vad som har hänt. Du kan klistra in skärmdumpar direkt här.') ?>"><?= h($form['body']) ?></textarea>

    <label><?= t('Bilagor') ?></label>
    <div class="dropzone" data-input="files">
        <input type="file" name="files[]" id="files" multiple>
        <p><?= t('Dra filer hit, klicka för att välja eller klistra in en bild i textfältet.') ?></p>
        <ul class="file-list"></ul>
    </div>
    <p class="hint"><?= t('Max') ?> <?= (int) config('uploads.max_size_mb') ?> <?= t('MB per fil.') ?></p>

    <div class="form-actions">
        <a href="<?= h(url('index.php')) ?>" class="btn"><?= t('Avbryt') ?></a>
        <button type="submit" class="btn btn-primary"><?= t('Skapa ärende') ?></button>
    </div>
</form>

</div>

<?php layout_footer(); ?>
