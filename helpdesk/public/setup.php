<?php
/**
 * Första start: skapa administratörskontot.
 * Sidan fungerar bara så länge det inte finns någon administratör.
 */
require __DIR__ . '/../src/bootstrap.php';

if ((int) DB::value("SELECT COUNT(*) FROM users WHERE role = 'admin'") > 0) {
    redirect('login.php');
}

$errors = [];
$form   = ['name' => '', 'email' => ''];
$minLen = (int) config('auth.min_password_length', 10);

if (is_post()) {
    csrf_check();

    $form['name']  = trim((string) ($_POST['name'] ?? ''));
    $form['email'] = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $password      = (string) ($_POST['password'] ?? '');
    $repeat        = (string) ($_POST['repeat_password'] ?? '');

    if ($form['name'] === '') {
        $errors[] = t('Ange ditt namn.');
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = t('Ogiltig e-postadress.');
    }
    if (mb_strlen($password) < $minLen) {
        $errors[] = t('Lösenordet måste vara minst {count} tecken.', ['count' => $minLen]);
    } elseif ($password !== $repeat) {
        $errors[] = t('Lösenorden matchar inte.');
    }

    if (!$errors) {
        $existing = Users::findByEmail($form['email']);

        if ($existing) {
            DB::update('users', [
                'name'          => $form['name'],
                'role'          => 'admin',
                'auth_source'   => 'local',
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ], 'id = :id', ['id' => $existing['id']]);

            $userId = (int) $existing['id'];
        } else {
            $userId = DB::insert('users', [
                'name'          => $form['name'],
                'email'         => $form['email'],
                'role'          => 'admin',
                'auth_source'   => 'local',
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
        }

        remember_trusted_base_url();
        Auth::login(Users::find($userId));

        flash('success', t('Välkommen! Ditt administratörskonto är skapat. Fortsätt gärna i Administration.'));
        redirect('index.php');
    }
}

layout_header(t('Kom igång'));
?>

<div class="login-box card">
    <h1><?= t('Kom igång') ?></h1>
    <p class="muted"><?= t('Skapa administratörskontot för') ?> <?= h(config('app.name', 'Helpdesk')) ?>.</p>

    <?php foreach ($errors as $error): ?>
        <div class="alert alert-error"><?= h($error) ?></div>
    <?php endforeach; ?>

    <form method="post" class="form">
        <?= csrf_field() ?>

        <label for="name"><?= t('Namn') ?></label>
        <input type="text" id="name" name="name" value="<?= h($form['name']) ?>" required autofocus>

        <label for="email"><?= t('E-post') ?></label>
        <input type="email" id="email" name="email" value="<?= h($form['email']) ?>" required autocomplete="username">

        <label for="password"><?= t('Lösenord (minst') ?> <?= $minLen ?> <?= t('tecken)') ?></label>
        <input type="password" id="password" name="password" required minlength="<?= $minLen ?>" autocomplete="new-password">

        <label for="repeat_password"><?= t('Upprepa lösenordet') ?></label>
        <input type="password" id="repeat_password" name="repeat_password" required autocomplete="new-password">

        <button type="submit" class="btn btn-primary btn-block"><?= t('Skapa administratör') ?></button>
    </form>
</div>

<?php layout_footer(); ?>
