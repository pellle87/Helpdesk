<?php
require __DIR__ . '/../src/bootstrap.php';

if (Auth::check()) {
    redirect('index.php');
}

// Första start: inget administratörskonto finns ännu
if ((int) DB::value("SELECT COUNT(*) FROM users WHERE role = 'admin'") === 0) {
    redirect('setup.php');
}

$error = '';
$email = '';

if (is_post() && config('auth.local_enabled', true)) {
    csrf_check();

    $email    = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');

    // Broms mot lösenordsgissning, sparad i databasen så att den inte går att kringgå
    // genom att slänga cookien: max 5 misslyckade försök per konto och 15 minuter.
    // Konton som ska logga in med sin passkey: lösenordet kontrolleras inte alls,
    // så att sidan inte avslöjar om det var rätt
    $account         = Users::findByEmail($email);
    $passkeyRequired = $account && $account['is_active'] && Mfa::passwordOnlyBlocked($account);

    if (LoginThrottle::isBlocked($email)) {
        $error = t('För många misslyckade försök. Vänta 15 minuter, eller logga in med passkey eller Microsoft 365.');
    } elseif ($passkeyRequired) {
        $error = t('Ditt konto kräver tvåstegsverifiering. Logga in med din passkey.');
    } else {
        $user = Auth::attemptLocal($email, $password);

        if ($user) {
            LoginThrottle::clear($email);

            // Tvåstegsverifiering: lösenordet räcker inte, koden från appen krävs också
            if (Totp::isEnabled($user)) {
                Totp::startChallenge($user);
            }

            Auth::login($user);
            Auth::redirectAfterLogin();
        } else {
            LoginThrottle::fail($email);
            $error = t('Fel e-post eller lösenord.');
        }
    }
}

layout_header(t('Logga in'));
?>

<div class="login-box card">
    <?= Branding::loginLogo() ?>
    <h1><?= h(config('app.name', 'Helpdesk')) ?></h1>
    <p class="muted"><?= t('Logga in för att se och skapa ärenden.') ?></p>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if (M365Login::enabled()): ?>
        <a class="btn btn-m365 btn-block" href="<?= h(url('oauth_m365.php', ['start' => 1])) ?>">
            <span class="ms-logo"><i></i><i></i><i></i><i></i></span>
            <?= t('Logga in med Microsoft 365') ?>
        </a>
    <?php endif; ?>

    <?php if (Saml::enabled()): ?>
        <a class="btn btn-block" href="<?= h(url('saml_login.php')) ?>">
            &#128274; <?= h(config('saml.button_label', 'Logga in med SSO')) ?>
        </a>
    <?php endif; ?>

    <?php if (config('auth.passkeys_enabled', true)): ?>
        <button type="button" class="btn btn-block" id="passkey-login">
            <?= t('&#128273; Logga in med passkey') ?>
        </button>
    <?php endif; ?>

    <?php if (config('auth.local_enabled', true)): ?>
        <div class="divider"><span><?= t('eller') ?></span></div>
    <?php endif; ?>

    <?php if (config('auth.local_enabled', true)): ?>
        <form method="post" class="form">
            <?= csrf_field() ?>

            <label for="email"><?= t('E-post') ?></label>
            <input type="email" id="email" name="email" value="<?= h($email) ?>" required autofocus autocomplete="username">

            <label for="password"><?= t('Lösenord') ?></label>
            <input type="password" id="password" name="password" required autocomplete="current-password">

            <button type="submit" class="btn btn-primary btn-block"><?= t('Logga in') ?></button>
        </form>

        <?php if (config('auth.password_reset_enabled', true) && Mailer::configured()): ?>
            <p class="small center" style="margin-top: 16px;">
                <a href="<?= h(url('forgot_password.php')) ?>"><?= t('Glömt lösenordet eller har inget?') ?></a>
            </p>
        <?php endif; ?>

        <?php if (Registration::enabled() && Mailer::configured()): ?>
            <p class="small center">
                <?= t('Inget konto?') ?> <a href="<?= h(url('register.php')) ?>"><?= t('Skapa ett konto') ?></a>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php layout_footer(); ?>
