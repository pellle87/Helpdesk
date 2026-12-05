<?php
/**
 * Start och retur för inloggning med Microsoft 365.
 */
require __DIR__ . '/../src/bootstrap.php';

if (!M365Login::enabled()) {
    redirect('login.php');
}

// Steg 1: skicka användaren till Microsoft
if (isset($_GET['start'])) {
    header('Location: ' . M365Login::authorizeUrl());
    exit;
}

// Steg 2: Microsoft skickar tillbaka användaren hit
try {
    $user = M365Login::handleCallback($_GET);
    Auth::login($user);
    Auth::redirectAfterLogin();
} catch (Throwable $e) {
    error_log('M365-inloggning: ' . $e->getMessage());
    flash('error', $e->getMessage());
    redirect('login.php');
}
