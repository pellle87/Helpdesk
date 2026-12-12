<?php
/**
 * Glömt lösenord: skickar en återställningslänk till lokala konton.
 * Svaret är alltid detsamma så att man inte kan ta reda på vilka konton som finns.
 */
require __DIR__ . '/../src/bootstrap.php';

if (Auth::check()) {
    redirect('profile.php');
}

// Länken skickas med mail, så det kräver fungerande utskick
if (!config('auth.password_reset_enabled', true) || !config('auth.local_enabled', true) || !Mailer::configured()) {
    redirect('login.php');
}

$sent  = false;
$error = '';

if (is_post()) {
    csrf_check();

    // Max 3 förfrågningar per 15 minuter och session, och dessutom per adress och IP i databasen
    $requests = array_filter($_SESSION['reset_requests'] ?? [], fn ($t) => $t > time() - 900);
    $email    = mb_strtolower(trim((string) ($_POST['email'] ?? '')));

    if (count($requests) >= 3 || LoginThrottle::mailBlocked($email)) {
        $error = t('För många försök. Vänta en stund och försök igen.');
    } else {
        $requests[] = time();
        $_SESSION['reset_requests'] = $requests;
        LoginThrottle::mailSent($email);

        $user = filter_var($email, FILTER_VALIDATE_EMAIL) ? Users::findByEmail($email) : null;

        if ($user && PasswordTokens::userCanUsePassword($user)) {
            PasswordTokens::sendReset($user);
        }

        $sent = true;
    }
}

layout_header(t('Glömt lösenord'));
?>

<div class="login-box card">
    <?= Branding::loginLogo() ?>
    <h1><?= t('Glömt lösenord') ?></h1>

    <?php if ($sent): ?>
        <div class="alert alert-success">
            <?= t('Om adressen finns hos oss har vi skickat ett mail med en länk. Kolla även skräpposten.') ?>
        </div>
        <a href="<?= h(url('login.php')) ?>" class="btn btn-block"><?= t('Tillbaka till inloggningen') ?></a>
    <?php else: ?>
        <p class="muted">
            <?= t('Ange din e-postadress så skickar vi en länk där du kan välja ett nytt lösenord.
            Har du inget lösenord än fungerar det likadant.') ?>
        </p>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= h($error) ?></div>
        <?php endif; ?>

        <form method="post" class="form">
            <?= csrf_field() ?>

            <label for="email"><?= t('E-post') ?></label>
            <input type="email" id="email" name="email" required autofocus autocomplete="username">

            <button type="submit" class="btn btn-primary btn-block"><?= t('Skicka länk') ?></button>
        </form>

        <p class="small" style="margin-top: 16px;">
            <a href="<?= h(url('login.php')) ?>"><?= t('&larr; Tillbaka till inloggningen') ?></a>
        </p>
    <?php endif; ?>
</div>

<?php layout_footer(); ?>
