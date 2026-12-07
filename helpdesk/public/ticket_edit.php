<?php
/**
 * Redigera ämne och beskrivning. Bara den som skapade ärendet,
 * och bara tills någon har svarat eller kommenterat.
 */
require __DIR__ . '/../src/bootstrap.php';

$user     = Auth::requireLogin();
$ticketId = (int) ($_GET['id'] ?? 0);
$ticket   = Tickets::find($ticketId);

if (!$ticket || !Tickets::canView($ticket, $user)) {
    http_response_code(404);
    layout_header(t('Hittades inte'));
    echo '<div class="card empty"><p>' . h(t('Ärendet finns inte eller så saknar du behörighet.')) . '</p></div>';
    layout_footer();
    exit;
}

if (!Tickets::canEdit($ticket, $user)) {
    flash('error', t('Ärendet kan inte redigeras längre eftersom någon har svarat eller kommenterat.'));
    redirect('ticket.php', ['id' => $ticketId]);
}

$description = Tickets::description($ticketId);
$errors      = [];
$form        = [
    'subject' => (string) $ticket['subject'],
    'body'    => (string) $description['body'],
];
$bodyHtml    = $description['body_html'];

if (is_post()) {
    csrf_check();

    $form['subject'] = trim((string) ($_POST['subject'] ?? ''));

    $rich         = RichText::fromRequest('body');
    $form['body'] = $rich['text'];
    $bodyHtml     = $rich['html'];

    if ($form['subject'] === '') {
        $errors[] = t('Ange ett ämne.');
    }

    if ($form['body'] === '' && !RichText::imageIds((string) $bodyHtml)) {
        $errors[] = t('Beskriv ärendet.');
    }

    if (!$errors) {
        Tickets::editDescription($ticketId, (int) $user['id'], $form['subject'], $form['body'], $bodyHtml);
        flash('success', t('Ärendet är uppdaterat.'));
        redirect('ticket.php', ['id' => $ticketId]);
    }
}

layout_header(t('Redigera ärende') . ' #' . $ticketId, 'tickets');
?>

<div class="narrow-page">

<div class="page-head">
    <div>
        <a href="<?= h(url('ticket.php', ['id' => $ticketId])) ?>" class="back-link"><?= t('&larr; Tillbaka') ?></a>
        <h1><?= t('Redigera ärende') ?> <span class="muted">#<?= $ticketId ?></span></h1>
    </div>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<form method="post" class="card form">
    <?= csrf_field() ?>

    <label for="subject"><?= t('Ämne') ?></label>
    <input type="text" id="subject" name="subject" value="<?= h($form['subject']) ?>" maxlength="255" required>

    <label for="body"><?= t('Beskrivning') ?></label>
    <textarea id="body" name="body" rows="10" class="rich-input" data-required="1"
              data-html="<?= h(RichText::forEditor($bodyHtml)) ?>"><?= h($form['body']) ?></textarea>

    <p class="hint"><?= t('Du kan redigera ärendet tills någon har svarat eller kommenterat.') ?></p>

    <div class="form-actions">
        <a href="<?= h(url('ticket.php', ['id' => $ticketId])) ?>" class="btn"><?= t('Avbryt') ?></a>
        <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
    </div>
</form>

</div>

<?php layout_footer(); ?>
