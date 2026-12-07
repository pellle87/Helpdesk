<?php
/**
 * Bilder för varumärket (logga och bakgrunder).
 * Kräver inte inloggning, eftersom inloggningssidan visar dem.
 */
require __DIR__ . '/../src/bootstrap.php';

$key  = (string) ($_GET['f'] ?? '');
$file = Branding::image($key);

if ($file === null) {
    http_response_code(404);
    exit;
}

$path = Branding::dir() . '/' . $file;
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';

// Bara bilder levereras, aldrig något annat som råkat hamna i mappen
if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');

// Adressen innehåller en version som byts när bilden byts, så den kan cachas länge
header('Cache-Control: public, max-age=31536000, immutable');

readfile($path);
