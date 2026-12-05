<?php
/**
 * SAML Assertion Consumer Service: tar emot svaret från IdP:n (HTTP-POST).
 */
require __DIR__ . '/../src/bootstrap.php';

if (!Saml::enabled() || !is_post() || empty($_POST['SAMLResponse'])) {
    redirect('login.php');
}

try {
    $result = Saml::validateResponse((string) $_POST['SAMLResponse']);

    // InResponseTo måste matcha en AuthnRequest vi skickat (inom en timme)
    if ($result['in_response_to'] !== null) {
        $deleted = DB::query(
            'DELETE FROM saml_requests WHERE request_id = ? AND created_at > NOW() - INTERVAL 1 HOUR',
            [$result['in_response_to']]
        )->rowCount();

        if ($deleted !== 1) {
            throw new RuntimeException('Inloggningen hör inte till en förfrågan härifrån. Försök igen.');
        }
    } elseif (!config('saml.allow_idp_initiated', false)) {
        throw new RuntimeException('Inloggning som startas från IdP:n är inte tillåten. Logga in härifrån i stället.');
    }

    // Samma assertion får bara användas en gång
    DB::query('DELETE FROM saml_assertions WHERE expires_at < NOW()');

    $inserted = DB::query(
        'INSERT IGNORE INTO saml_assertions (assertion_id, expires_at) VALUES (?, ?)',
        [mb_substr($result['assertion_id'], 0, 255), date('Y-m-d H:i:s', $result['expires_at'] + 600)]
    )->rowCount();

    if ($inserted !== 1) {
        throw new RuntimeException('Svaret har redan använts.');
    }

    // Hitta eller skapa användaren
    $mapped = Saml::mapUser($result);

    if (!filter_var($mapped['email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Identitetsleverantören skickade ingen giltig e-postadress.');
    }

    $user = Users::findByEmail($mapped['email']);

    if ($user) {
        if (!$user['is_active']) {
            throw new RuntimeException('Ditt konto är inaktiverat.');
        }

        $update = ['name' => $mapped['name']];

        // Konton skapade via mail tas över av SAML. Lokala konton behåller sitt lösenord.
        if ($user['auth_source'] === 'email') {
            $update['auth_source'] = 'saml';
        }

        DB::update('users', $update, 'id = :id', ['id' => $user['id']]);
        $user = Users::find((int) $user['id']);
    } else {
        if (!config('saml.auto_provision', true)) {
            throw new RuntimeException('Det finns inget konto för ' . $mapped['email'] . '. Kontakta supporten.');
        }

        $role = (string) config('saml.default_role', 'user');

        $id = DB::insert('users', [
            'email'       => $mapped['email'],
            'name'        => $mapped['name'],
            'role'        => array_key_exists($role, role_labels()) ? $role : 'user',
            'auth_source' => 'saml',
        ]);

        $user = Users::find($id);
    }

    Auth::login($user);

    $relay = (string) ($_POST['RelayState'] ?? '/');

    if (!str_starts_with($relay, '/') || str_starts_with($relay, '//')) {
        $relay = '/';
    }

    header('Location: ' . ($relay === '/' ? url('index.php') : $relay));
    exit;
} catch (RuntimeException $e) {
    error_log('SAML: ' . $e->getMessage());
    flash('error', 'SSO-inloggningen misslyckades: ' . $e->getMessage());
    redirect('login.php');
} catch (Throwable $e) {
    error_log('SAML (oväntat fel): ' . $e->getMessage());
    flash('error', 'SSO-inloggningen misslyckades. Kontakta supporten.');
    redirect('login.php');
}
