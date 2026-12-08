<?php
/**
 * Produktbild för en artikel i beställningskatalogen.
 */
require __DIR__ . '/../src/bootstrap.php';

Auth::requireLogin();

$item = Catalog::find((int) ($_GET['id'] ?? 0));
$path = $item ? Catalog::imagePath($item) : null;

if (!$path || !is_file($path)) {
    http_response_code(404);
    exit(t('Bilden hittades inte.'));
}

header('Content-Type: ' . ($item['image_mime'] ?: 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=604800');

readfile($path);
