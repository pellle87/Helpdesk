<?php
/**
 * Leverera en bilaga efter behörighetskontroll.
 */
require __DIR__ . '/../src/bootstrap.php';

$user       = Auth::requireLogin();
$attachment = Attachments::find((int) ($_GET['id'] ?? 0));

if (!$attachment) {
    http_response_code(404);
    exit(t('Bilagan hittades inte.'));
}

// Inklistrad bild som ännu inte sparats i ett ärende: bara den som laddade upp den
if ($attachment['ticket_id'] === null) {
    if ((int) $attachment['uploaded_by'] !== (int) $user['id']) {
        http_response_code(404);
        exit(t('Bilagan hittades inte.'));
    }

    $ticket = null;
} else {
    $ticket = Tickets::find((int) $attachment['ticket_id']);
}

if ($attachment['ticket_id'] !== null && (!$ticket || !Tickets::canView($ticket, $user))) {
    http_response_code(404);
    exit(t('Bilagan hittades inte.'));
}

// Bilagor på interna anteckningar visas bara för operatörer
if ($attachment['comment_id'] && !Auth::isOperator($user)) {
    $internal = DB::value('SELECT is_internal FROM comments WHERE id = ?', [$attachment['comment_id']]);

    if ($internal) {
        http_response_code(404);
        exit(t('Bilagan hittades inte.'));
    }
}

$path = Attachments::fullPath($attachment);

if (!is_file($path)) {
    http_response_code(404);
    exit(t('Filen saknas på disken.'));
}

// Visa bara bilder inline, allt annat laddas ner
$inline   = !empty($_GET['inline']) && Attachments::isImage($attachment);
$filename = $attachment['original_name'];

header('Content-Type: ' . ($inline ? $attachment['mime_type'] : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
header(sprintf(
    'Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s',
    $inline ? 'inline' : 'attachment',
    preg_replace('/[^\x20-\x7E]/', '_', str_replace('"', '', $filename)),
    rawurlencode($filename)
));

readfile($path);
