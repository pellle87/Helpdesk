<?php
/**
 * JSON-endpoint för passkeys: registrering (inloggad) och inloggning.
 */
require __DIR__ . '/../src/bootstrap.php';

if (!config('auth.passkeys_enabled', true)) {
    json_response(['ok' => false, 'error' => 'Passkeys är avstängda.'], 403);
}

$action = $_GET['action'] ?? '';

if (!is_post()) {
    json_response(['ok' => false, 'error' => 'Fel metod.'], 405);
}

csrf_check();

$input = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];

try {
    switch ($action) {

        case 'login_options':
            json_response(['ok' => true, 'options' => Passkeys::loginOptions()]);

        case 'login':
            $user = Passkeys::login($input);
            Auth::login($user);

            $target = $_SESSION['after_login'] ?? '';
            unset($_SESSION['after_login']);

            if (!is_string($target) || !str_starts_with($target, '/') || str_starts_with($target, '//')) {
                $target = url('index.php');
            }

            json_response(['ok' => true, 'redirect' => $target]);

        case 'register_options':
            $user = Auth::user() ?? json_response(['ok' => false, 'error' => 'Inte inloggad.'], 401);
            json_response(['ok' => true, 'options' => Passkeys::registrationOptions($user)]);

        case 'register':
            $user = Auth::user() ?? json_response(['ok' => false, 'error' => 'Inte inloggad.'], 401);
            Passkeys::register($user, $input, (string) ($input['name'] ?? ''));
            json_response(['ok' => true]);

        default:
            json_response(['ok' => false, 'error' => 'Okänd åtgärd.'], 400);
    }
} catch (RuntimeException $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('Passkey: ' . $e->getMessage());
    json_response(['ok' => false, 'error' => 'Ett fel uppstod.'], 500);
}
