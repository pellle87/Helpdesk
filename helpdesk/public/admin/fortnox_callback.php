<?php
/**
 * Fortnox skickar tillbaka användaren hit efter att kopplingen godkänts.
 */
require __DIR__ . '/../../src/bootstrap.php';

Auth::requireAdmin();

$expected = (string) ($_SESSION['fortnox_state'] ?? '');
$state    = (string) ($_GET['state'] ?? '');
$code     = (string) ($_GET['code'] ?? '');

unset($_SESSION['fortnox_state']);

// state skyddar mot att någon annan startar kopplingen åt oss (CSRF)
if ($expected === '' || !hash_equals($expected, $state)) {
    flash('error', t('Kopplingen till Fortnox kunde inte verifieras. Försök igen.'));
    redirect('admin/fortnox.php');
}

if (isset($_GET['error'])) {
    flash('error', t('Fortnox avbröt kopplingen: {reason}', [
        'reason' => mb_substr((string) ($_GET['error_description'] ?? $_GET['error']), 0, 200),
    ]));
    redirect('admin/fortnox.php');
}

if ($code === '' || strlen($code) > 2000) {
    flash('error', t('Fortnox skickade ingen kod. Försök igen.'));
    redirect('admin/fortnox.php');
}

try {
    Fortnox::activate($code);
    flash('success', t('Helpdesken är kopplad till Fortnox.'));
} catch (FortnoxException $e) {
    flash('error', $e->getMessage());
} catch (Throwable $e) {
    error_log('Helpdesk: Fortnox-koppling misslyckades: ' . $e->getMessage());
    flash('error', t('Kunde inte nå Fortnox.'));
}

redirect('admin/fortnox.php');
