<?php
/**
 * Välj nytt lösenord via länk (återställning eller inbjudan).
 */
require __DIR__ . '/../src/bootstrap.php';

$token  = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
$row    = PasswordTokens::findValid($token);
$minLen = (int) config('auth.min_password_length', 10);
$errors = [];

$valid = $row
    && $row['is_active']
    && in_array($row['auth_source'], ['local', 'email'], true);

if ($valid && is_post()) {
    csrf_check();

    $new    = (string) ($_POST['new_password'] ?? '');
    $repeat = (string) ($_POST['repeat_password'] ?? '');

    if (mb_strlen($new) < $minLen) {
        $errors[] = t('Lösenordet måste vara minst {count} tecken.', ['count' => $minLen]);
    } elseif ($new !== $repeat) {
        $errors[] = t('Lösenorden matchar inte.');
    } else {
        DB::transaction(function () use ($row, $new) {
            DB::update('users', [
                'password_hash' => password_hash($new, PASSWORD_DEFAULT),
                // Konton som skapats via mail blir lokala när de får lösenord
                'auth_source'   => 'local',
            ], 'id = :id', ['id' => $row['user_id']]);

            PasswordTokens::markUsed((int) $row['id']);
        });

        // Alla tidigare inloggningar avslutas när lösenordet återställs
        Auth::endSessions((int) $row['user_id']);

        $resetUser = Users::find((int) $row['user_id']);

        // Ett nytt lösenord kringgår inte tvåstegsverifieringen
        if (Totp::isEnabled($resetUser)) {
            flash('success', t('Ditt lösenord är sparat. Ange koden från din autentiseringsapp för att logga in.'));
            Totp::startChallenge($resetUser);
        }

        // Kontot ska logga in med sin passkey (krav på tvåstegsverifiering)
        if (Mfa::passwordOnlyBlocked($resetUser)) {
            flash('success', t('Ditt lösenord är sparat. Logga in med din passkey.'));
            redirect('login.php');
        }

        Auth::login($resetUser);

        flash('success', t('Ditt lösenord är sparat och du är inloggad.'));
        redirect('index.php');
    }
}

// Logga ut eventuell annan inloggad användare innan lösenordet byts
if ($valid && Auth::check() && Auth::id() !== (int) $row['user_id']) {
    Auth::logout();
}

layout_header(t('Välj lösenord'));
?>

<div class="login-box card">
    <?= Branding::loginLogo() ?>
    <?php if (!$valid): ?>
        <h1><?= t('Länken fungerar inte') ?></h1>
        <p class="muted"><?= t('Länken har gått ut eller redan använts. Be om en ny.') ?></p>
        <?php if (config('auth.password_reset_enabled', true)): ?>
            <a href="<?= h(url('forgot_password.php')) ?>" class="btn btn-primary btn-block"><?= t('Skicka ny länk') ?></a>
        <?php endif; ?>
        <a href="<?= h(url('login.php')) ?>" class="btn btn-block"><?= t('Till inloggningen') ?></a>
    <?php else: ?>
        <h1><?= $row['purpose'] === 'invite' ? t('Välkommen!') : t('Välj nytt lösenord') ?></h1>
        <p class="muted">
            <?= t('Konto:') ?> <strong><?= h($row['email']) ?></strong>
        </p>

        <?php foreach ($errors as $error): ?>
            <div class="alert alert-error"><?= h($error) ?></div>
        <?php endforeach; ?>

        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= h($token) ?>">
            <input type="email" value="<?= h($row['email']) ?>" autocomplete="username" hidden>

            <label for="new_password"><?= t('Nytt lösenord (minst') ?> <?= $minLen ?> <?= t('tecken)') ?></label>
            <input type="password" id="new_password" name="new_password" required minlength="<?= $minLen ?>" autocomplete="new-password" autofocus>

            <label for="repeat_password"><?= t('Upprepa lösenordet') ?></label>
            <input type="password" id="repeat_password" name="repeat_password" required autocomplete="new-password">

            <button type="submit" class="btn btn-primary btn-block"><?= t('Spara och logga in') ?></button>
        </form>
    <?php endif; ?>
</div>

<?php layout_footer(); ?>
