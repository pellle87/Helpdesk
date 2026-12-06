<?php
/**
 * Min profil: namn, e-post, tema, mailnotiser, lösenord och passkeys.
 * E-post och lösenord kan bara ändras för konton som inte är M365-konton.
 */
require __DIR__ . '/../src/bootstrap.php';

$user    = Auth::requireLogin();
// M365- och SAML-konton hanteras av identitetsleverantören
$isM365  = in_array($user['auth_source'], ['m365', 'saml'], true);
$idpName = $user['auth_source'] === 'saml' ? 'organisationens inloggning (SSO)' : 'ditt Microsoft 365-konto';
$errors  = [];
$minLen  = (int) config('auth.min_password_length', 10);

/**
 * Kontrollera nuvarande lösenord (om kontot har något).
 */
function profile_check_password(array $user, string $password): bool
{
    return empty($user['password_hash']) || password_verify($password, $user['password_hash']);
}

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? '';

    // ---------------------------------------------------------
    // Namn, tema och notiser
    // ---------------------------------------------------------
    if ($action === 'profile') {
        $name  = trim((string) ($_POST['name'] ?? ''));
        $theme = (string) ($_POST['theme'] ?? 'auto');

        if (!in_array($theme, ['auto', 'light', 'dark'], true)) {
            $theme = 'auto';
        }

        if ($name === '') {
            $errors[] = 'Namn får inte vara tomt.';
        } else {
            $data = [
                'theme'        => $theme,
                'notify_email' => !empty($_POST['notify_email']) ? 1 : 0,
            ];

            // Namnet för M365-/SAML-konton synkas vid inloggning
            if (!$isM365) {
                $data['name'] = mb_substr($name, 0, 255);
            }

            DB::update('users', $data, 'id = :id', ['id' => $user['id']]);

            flash('success', 'Profilen är sparad.');
            redirect('profile.php');
        }
    }

    // ---------------------------------------------------------
    // Byt e-post
    // ---------------------------------------------------------
    if ($action === 'email' && !$isM365) {
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Ogiltig e-postadress.';
        } elseif (!profile_check_password($user, (string) ($_POST['current_password'] ?? ''))) {
            $errors[] = 'Lösenordet stämmer inte.';
        } elseif (DB::value('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, $user['id']])) {
            $errors[] = 'E-postadressen används redan av ett annat konto.';
        } else {
            DB::update('users', ['email' => $email], 'id = :id', ['id' => $user['id']]);
            Auth::endSessions((int) $user['id'], true);

            flash('success', 'E-postadressen är ändrad. Använd den nya adressen när du loggar in.');
            redirect('profile.php');
        }
    }

    // ---------------------------------------------------------
    // Byt lösenord
    // ---------------------------------------------------------
    if ($action === 'password' && !$isM365) {
        $new    = (string) ($_POST['new_password'] ?? '');
        $repeat = (string) ($_POST['repeat_password'] ?? '');

        if (!profile_check_password($user, (string) ($_POST['current_password'] ?? ''))) {
            $errors[] = 'Nuvarande lösenord stämmer inte.';
        } elseif (mb_strlen($new) < $minLen) {
            $errors[] = "Lösenordet måste vara minst {$minLen} tecken.";
        } elseif ($new !== $repeat) {
            $errors[] = 'Lösenorden matchar inte.';
        } else {
            DB::update('users', [
                'password_hash' => password_hash($new, PASSWORD_DEFAULT),
            ], 'id = :id', ['id' => $user['id']]);

            // Logga ut alla andra enheter, den här fortsätter
            Auth::endSessions((int) $user['id'], true);

            flash('success', 'Lösenordet är ändrat. Du är utloggad på alla andra enheter.');
            redirect('profile.php');
        }
    }

    // ---------------------------------------------------------
    // Logga ut från alla andra enheter
    // ---------------------------------------------------------
    if ($action === 'end_sessions') {
        Auth::endSessions((int) $user['id'], true);

        flash('success', 'Du är utloggad på alla andra enheter.');
        redirect('profile.php');
    }

    // ---------------------------------------------------------
    // Ta bort passkey
    // ---------------------------------------------------------
    if ($action === 'delete_passkey') {
        Passkeys::delete((int) $user['id'], (int) ($_POST['passkey_id'] ?? 0));

        flash('success', 'Passkeyn är borttagen.');
        redirect('profile.php');
    }
}

$passkeys = config('auth.passkeys_enabled', true) ? Passkeys::forUser((int) $user['id']) : [];

layout_header('Min profil', 'profile');
?>

<div class="page-head">
    <h1>Min profil</h1>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<div class="grid-2">

    <!-- Uppgifter och inställningar -->
    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="profile">

        <h3>Uppgifter</h3>

        <label for="name">Namn</label>
        <input type="text" id="name" name="name" value="<?= h($user['name']) ?>" required <?= $isM365 ? 'readonly' : '' ?>>
        <?php if ($isM365): ?>
            <p class="hint">Namn och e-post hämtas från <?= h($idpName) ?>.</p>
        <?php endif; ?>

        <label for="theme">Tema</label>
        <select id="theme" name="theme">
            <option value="auto"  <?= $user['theme'] === 'auto' ? 'selected' : '' ?>>Följ systemet</option>
            <option value="light" <?= $user['theme'] === 'light' ? 'selected' : '' ?>>Ljust</option>
            <option value="dark"  <?= $user['theme'] === 'dark' ? 'selected' : '' ?>>Mörkt</option>
        </select>

        <label class="checkbox">
            <input type="checkbox" name="notify_email" value="1" <?= $user['notify_email'] ? 'checked' : '' ?>>
            Skicka mail när något händer i mina ärenden
        </label>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Spara</button>
        </div>
    </form>

    <?php if ($isM365): ?>
        <div class="card">
            <h3>E-post och lösenord</h3>
            <p class="muted">
                Du loggar in med <?= h($idpName) ?> (<?= h($user['email']) ?>).
                E-post och lösenord hanteras där.
            </p>
        </div>
    <?php else: ?>
        <div>
            <!-- Byt e-post -->
            <form method="post" class="card form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="email">

                <h3>E-post</h3>

                <label for="email">E-postadress</label>
                <input type="email" id="email" name="email" value="<?= h($user['email']) ?>" required>

                <?php if (!empty($user['password_hash'])): ?>
                    <label for="email_password">Bekräfta med lösenord</label>
                    <input type="password" id="email_password" name="current_password" required autocomplete="current-password">
                <?php endif; ?>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">Byt e-post</button>
                </div>
            </form>

            <!-- Byt lösenord -->
            <form method="post" class="card form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="password">

                <h3><?= empty($user['password_hash']) ? 'Sätt lösenord' : 'Byt lösenord' ?></h3>

                <?php if (!empty($user['password_hash'])): ?>
                    <label for="current_password">Nuvarande lösenord</label>
                    <input type="password" id="current_password" name="current_password" required autocomplete="current-password">
                <?php endif; ?>

                <label for="new_password">Nytt lösenord (minst <?= $minLen ?> tecken)</label>
                <input type="password" id="new_password" name="new_password" required minlength="<?= $minLen ?>" autocomplete="new-password">

                <label for="repeat_password">Upprepa nytt lösenord</label>
                <input type="password" id="repeat_password" name="repeat_password" required autocomplete="new-password">

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">Spara lösenord</button>
                </div>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php if (config('auth.passkeys_enabled', true)): ?>
    <div class="card">
        <h3>Passkeys</h3>
        <p class="muted">
            Logga in med fingeravtryck, ansiktsigenkänning, PIN eller säkerhetsnyckel i stället för lösenord.
        </p>

        <?php if ($passkeys): ?>
            <div class="table-scroll">
            <table class="table">
                <thead>
                    <tr>
                        <th>Namn</th>
                        <th>Skapad</th>
                        <th>Senast använd</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($passkeys as $passkey): ?>
                        <tr>
                            <td><?= h($passkey['name']) ?></td>
                            <td><?= h(format_datetime($passkey['created_at'])) ?></td>
                            <td><?= $passkey['last_used_at'] ? h(time_ago($passkey['last_used_at'])) : '<span class="muted">Aldrig</span>' ?></td>
                            <td class="right">
                                <form method="post" class="confirm" data-confirm="Ta bort passkeyn?">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_passkey">
                                    <input type="hidden" name="passkey_id" value="<?= (int) $passkey['id'] ?>">
                                    <button type="submit" class="btn btn-small btn-danger">Ta bort</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>

        <div class="inline-form passkey-add">
            <input type="text" id="passkey-name" placeholder="Namn, t.ex. Jobbdatorn" maxlength="100">
            <button type="button" class="btn btn-primary" id="passkey-register">Lägg till passkey</button>
        </div>
    </div>
<?php endif; ?>

<div class="card test-connection">
    <div>
        <h3 style="margin-bottom: 4px;">Inloggningar</h3>
        <span class="muted small">
            Du förblir inloggad tills webbläsaren stängs, eller i <?= (int) config('auth.session_idle_days', 7) ?> dagar utan aktivitet.
            Har du loggat in på en dator du inte kontrollerar? Logga ut överallt.
        </span>
    </div>
    <form method="post" class="confirm" data-confirm="Logga ut från alla andra enheter?">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="end_sessions">
        <button type="submit" class="btn">Logga ut från alla andra enheter</button>
    </form>
</div>

<?php layout_footer(); ?>
