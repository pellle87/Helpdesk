<?php
/**
 * Ladda ner en bilaga till en instruktion. Samma behörighet som instruktionen.
 */
require __DIR__ . '/../src/bootstrap.php';

$user       = Auth::requireLogin();
$attachment = Kb::findAttachment((int) ($_GET['id'] ?? 0));
$article    = $attachment ? Kb::find((int) $attachment['article_id']) : null;
$path       = $attachment ? Kb::attachmentPath($attachment) : null;

if (!$attachment || !$article || !Kb::canRead($article, $user) || !is_file($path)) {
    http_response_code(404);
    exit(t('Filen finns inte eller så saknar du behörighet.'));
}

// PDF och bilder kan visas direkt i webbläsaren, allt annat laddas ner
$inline   = in_array($attachment['mime_type'], ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'], true);
$filename = str_replace(['"', "\r", "\n"], '', $attachment['original_name']);

header('Content-Type: ' . ($inline ? $attachment['mime_type'] : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
    . '; filename="' . preg_replace('/[^\x20-\x7e]/', '_', (string) (@iconv('UTF-8', 'ASCII//TRANSLIT', $filename) ?: $filename)) . '"'
    . "; filename*=UTF-8''" . rawurlencode($filename));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: private, max-age=3600');

readfile($path);
