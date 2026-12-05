<?php
/**
 * Visa en bild från en instruktion efter behörighetskontroll.
 */
require __DIR__ . '/../src/bootstrap.php';

$user  = Auth::requireLogin();
$image = Kb::findImage((int) ($_GET['id'] ?? 0));

// Bilder i interna instruktioner och ännu ej sparade bilder visas bara för operatörer
$allowed = $image && ($image['is_public'] || Auth::isOperator($user));

if (!$allowed || !is_file(Kb::imagePath($image))) {
    http_response_code(404);
    exit('Bilden hittades inte.');
}

$path = Kb::imagePath($image);

header('Content-Type: ' . $image['mime_type']);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
header('Content-Disposition: inline; filename="' . preg_replace('/[^\w.\-]/', '_', $image['original_name']) . '"');

readfile($path);
