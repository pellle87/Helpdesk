<?php
/**
 * Steg två vid inloggning med lösenord: koden från autentiseringsappen
 * (eller en återställningskod).
 */
require __DIR__ . '/../src/bootstrap.php';

if (Auth::check()) {
    redirect('index.php');
}

$user = Totp::pendingUser();

if (!$user) {
    flash('error', t('Inloggningen tog för lång tid. Logga in igen.'));
    redirect('login.php');
}

// Egen räknare för koder, så att gissningar spärras efter 5 försök
$throttleKey = 'totp:' . mb_strtolower((string) $user['email']);
$error       = '';

if (is_post()) {
    csrf_check();

    if (($_POST['action'] ?? '') === 'cancel') {
        Totp::clearChallenge();
        redirect('login.php');
    }

    if (LoginThrottle::isBlocked($throttleKey)) {
        Totp::clearChallenge();
        flash('error', t('För många felaktiga koder. Vänta 15 minuter och logga in igen.'));
        redirect('login.php');
    }

    $result = Totp::verifyUser($user, (string) ($_POST['code'] ?? ''));

    if ($result !== null) {
        LoginThrottle::clear($throttleKey);
        Totp::clearChallenge();
        Auth::login($user);

        if ($result === 'recovery') {
            $left = Totp::recoveryLeft(Users::find((int) $user['id']) ?? $user);
            flash('info', t('Du loggade in med en återställningskod. {count} koder återstår. Skapa nya under Min profil om du tappat bort telefonen.', ['count' => $left]));
        }

        Auth::redirectAfterLogin();
    }

    LoginThrottle::fail($throttleKey);
    $error = t('Fel kod. Försök igen.');
}

layout_header(t('Tvåstegsverifiering'));
?>

<div class="login-box card">
    <?= Branding::loginLogo() ?>
    <h1><?= t('Tvåstegsverifiering') ?></h1>
    <p class="muted"><?= t('Ange den 6-siffriga koden från din autentiseringsapp.') ?></p>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="post" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="verify">

        <label for="code"><?= t('Kod') ?></label>
        <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code"
               maxlength="12" required autofocus>

        <button type="submit" class="btn btn-primary btn-block"><?= t('Logga in') ?></button>
    </form>

    <p class="hint"><?= t('Har du tappat bort telefonen? Ange en av dina återställningskoder i stället.') ?></p>

    <form method="post" class="center">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="cancel">
        <button type="submit" class="btn btn-link"><?= t('Avbryt och logga in på annat sätt') ?></button>
    </form>
</div>

<?php layout_footer(); ?>
