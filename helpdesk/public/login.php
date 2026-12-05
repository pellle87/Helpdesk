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

    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    // Enkel broms mot lösenordsgissning: max 5 försök per 10 minuter och session
    $attempts = array_filter($_SESSION['login_attempts'] ?? [], fn ($t) => $t > time() - 600);

    if (count($attempts) >= 5) {
        $error = 'För många försök. Vänta några minuter och försök igen.';
    } else {
        $user = Auth::attemptLocal($email, $password);

        if ($user) {
            unset($_SESSION['login_attempts']);
            Auth::login($user);
            Auth::redirectAfterLogin();
        }

        $attempts[] = time();
        $_SESSION['login_attempts'] = $attempts;
        $error = 'Fel e-post eller lösenord.';
    }
}

layout_header('Logga in');
?>

<div class="login-box card">
    <h1><?= h(config('app.name', 'Helpdesk')) ?></h1>
    <p class="muted">Logga in för att se och skapa ärenden.</p>

    <?php if ($error): ?>
        <div class="alert alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if (M365Login::enabled()): ?>
        <a class="btn btn-m365 btn-block" href="<?= h(url('oauth_m365.php', ['start' => 1])) ?>">
            <span class="ms-logo"><i></i><i></i><i></i><i></i></span>
            Logga in med Microsoft 365
        </a>
    <?php endif; ?>

    <?php if (Saml::enabled()): ?>
        <a class="btn btn-block" href="<?= h(url('saml_login.php')) ?>">
            &#128274; <?= h(config('saml.button_label', 'Logga in med SSO')) ?>
        </a>
    <?php endif; ?>

    <?php if (config('auth.passkeys_enabled', true)): ?>
        <button type="button" class="btn btn-block" id="passkey-login">
            &#128273; Logga in med passkey
        </button>
    <?php endif; ?>

    <?php if (config('auth.local_enabled', true)): ?>
        <div class="divider"><span>eller</span></div>
    <?php endif; ?>

    <?php if (config('auth.local_enabled', true)): ?>
        <form method="post" class="form">
            <?= csrf_field() ?>

            <label for="email">E-post</label>
            <input type="email" id="email" name="email" value="<?= h($email) ?>" required autofocus autocomplete="username">

            <label for="password">Lösenord</label>
            <input type="password" id="password" name="password" required autocomplete="current-password">

            <button type="submit" class="btn btn-primary btn-block">Logga in</button>
        </form>

        <?php if (config('auth.password_reset_enabled', true)): ?>
            <p class="small center" style="margin-top: 16px;">
                <a href="<?= h(url('forgot_password.php')) ?>">Glömt lösenordet eller har inget?</a>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php layout_footer(); ?>
