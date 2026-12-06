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
        $errors[] = "Lösenordet måste vara minst {$minLen} tecken.";
    } elseif ($new !== $repeat) {
        $errors[] = 'Lösenorden matchar inte.';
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

        Auth::login(Users::find((int) $row['user_id']));

        flash('success', 'Ditt lösenord är sparat och du är inloggad.');
        redirect('index.php');
    }
}

// Logga ut eventuell annan inloggad användare innan lösenordet byts
if ($valid && Auth::check() && Auth::id() !== (int) $row['user_id']) {
    Auth::logout();
}

layout_header('Välj lösenord');
?>

<div class="login-box card">
    <?php if (!$valid): ?>
        <h1>Länken fungerar inte</h1>
        <p class="muted">Länken har gått ut eller redan använts. Be om en ny.</p>
        <?php if (config('auth.password_reset_enabled', true)): ?>
            <a href="<?= h(url('forgot_password.php')) ?>" class="btn btn-primary btn-block">Skicka ny länk</a>
        <?php endif; ?>
        <a href="<?= h(url('login.php')) ?>" class="btn btn-block">Till inloggningen</a>
    <?php else: ?>
        <h1><?= $row['purpose'] === 'invite' ? 'Välkommen!' : 'Välj nytt lösenord' ?></h1>
        <p class="muted">
            Konto: <strong><?= h($row['email']) ?></strong>
        </p>

        <?php foreach ($errors as $error): ?>
            <div class="alert alert-error"><?= h($error) ?></div>
        <?php endforeach; ?>

        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= h($token) ?>">
            <input type="email" value="<?= h($row['email']) ?>" autocomplete="username" hidden>

            <label for="new_password">Nytt lösenord (minst <?= $minLen ?> tecken)</label>
            <input type="password" id="new_password" name="new_password" required minlength="<?= $minLen ?>" autocomplete="new-password" autofocus>

            <label for="repeat_password">Upprepa lösenordet</label>
            <input type="password" id="repeat_password" name="repeat_password" required autocomplete="new-password">

            <button type="submit" class="btn btn-primary btn-block">Spara och logga in</button>
        </form>
    <?php endif; ?>
</div>

<?php layout_footer(); ?>
