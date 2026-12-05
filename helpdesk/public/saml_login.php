<?php
/**
 * Starta SAML-inloggning: skicka användaren till IdP:n med en AuthnRequest.
 */
require __DIR__ . '/../src/bootstrap.php';

if (!Saml::enabled()) {
    redirect('login.php');
}

// Vart användaren ska efter inloggning (bara relativa sökvägar)
$relayState = $_SESSION['after_login'] ?? '/';
unset($_SESSION['after_login']);

if (!is_string($relayState) || !str_starts_with($relayState, '/') || str_starts_with($relayState, '//')) {
    $relayState = '/';
}

$login = Saml::buildLoginRedirect($relayState);

// Spara request-id i databasen. Sessionskakan skickas inte med när IdP:n
// postar tillbaka (SameSite=Lax), så sessionen kan inte användas här.
DB::query('DELETE FROM saml_requests WHERE created_at < NOW() - INTERVAL 1 HOUR');
DB::insert('saml_requests', ['request_id' => $login['request_id']]);

header('Location: ' . $login['url']);
exit;
