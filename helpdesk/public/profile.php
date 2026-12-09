<?php
/**
 * Min profil: namn, e-post, tema, mailnotiser, lösenord och passkeys.
 * E-post och lösenord kan bara ändras för konton som inte är M365-konton.
 */
require __DIR__ . '/../src/bootstrap.php';

$user    = Auth::requireLogin();
// M365- och SAML-konton hanteras av identitetsleverantören
$isM365  = in_array($user['auth_source'], ['m365', 'saml'], true);
$idpName = $user['auth_source'] === 'saml' ? t('organisationens inloggning (SSO)') : t('ditt Microsoft 365-konto');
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

        // Tomt = standardspråket för hela systemet
        $language = (string) ($_POST['language'] ?? '');

        if (!isset(I18n::LANGUAGES[$language])) {
            $language = '';
        }

        if ($name === '') {
            $errors[] = t('Namn får inte vara tomt.');
        } else {
            $data = [
                'theme'        => $theme,
                'language'     => $language !== '' ? $language : null,
                'notify_email' => !empty($_POST['notify_email']) ? 1 : 0,
            ];

            // Namnet för M365-/SAML-konton synkas vid inloggning
            if (!$isM365) {
                $data['name'] = mb_substr($name, 0, 255);
            }

            DB::update('users', $data, 'id = :id', ['id' => $user['id']]);

            // Visa bekräftelsen på det nya språket
            I18n::setLocale($language !== '' ? $language : I18n::defaultLanguage());
            flash('success', t('Profilen är sparad.'));
            redirect('profile.php');
        }
    }

    // ---------------------------------------------------------
    // Byt e-post
    // ---------------------------------------------------------
    if ($action === 'email' && !$isM365) {
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = t('Ogiltig e-postadress.');
        } elseif (!profile_check_password($user, (string) ($_POST['current_password'] ?? ''))) {
            $errors[] = t('Lösenordet stämmer inte.');
        } elseif (DB::value('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, $user['id']])) {
            $errors[] = t('E-postadressen används redan av ett annat konto.');
        } else {
            DB::update('users', ['email' => $email], 'id = :id', ['id' => $user['id']]);
            Auth::endSessions((int) $user['id'], true);

            flash('success', t('E-postadressen är ändrad. Använd den nya adressen när du loggar in.'));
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
            $errors[] = t('Nuvarande lösenord stämmer inte.');
        } elseif (mb_strlen($new) < $minLen) {
            $errors[] = t('Lösenordet måste vara minst {count} tecken.', ['count' => $minLen]);
        } elseif ($new !== $repeat) {
            $errors[] = t('Lösenorden matchar inte.');
        } else {
            DB::update('users', [
                'password_hash' => password_hash($new, PASSWORD_DEFAULT),
            ], 'id = :id', ['id' => $user['id']]);

            // Logga ut alla andra enheter, den här fortsätter
            Auth::endSessions((int) $user['id'], true);

            flash('success', t('Lösenordet är ändrat. Du är utloggad på alla andra enheter.'));
            redirect('profile.php');
        }
    }

    // ---------------------------------------------------------
    // Logga ut från alla andra enheter
    // ---------------------------------------------------------
    if ($action === 'end_session') {
        if (Sessions::end((int) $user['id'], (int) ($_POST['session_id'] ?? 0))) {
            flash('success', t('Enheten är utloggad.'));
        }

        redirect('profile.php');
    }

    if ($action === 'end_sessions') {
        Auth::endSessions((int) $user['id'], true);

        flash('success', t('Du är utloggad på alla andra enheter.'));
        redirect('profile.php');
    }

    // ---------------------------------------------------------
    // Tvåstegsverifiering (TOTP) för inloggning med lösenord
    // ---------------------------------------------------------
    if (str_starts_with((string) $action, 'totp_') && !$isM365) {
        $code = (string) ($_POST['code'] ?? '');

        if ($action === 'totp_start' && !Totp::isEnabled($user)) {
            $_SESSION['totp_setup'] = Totp::newSecret();
        }

        if ($action === 'totp_cancel') {
            unset($_SESSION['totp_setup']);
        }

        if ($action === 'totp_confirm' && !empty($_SESSION['totp_setup'])) {
            $codes = Totp::enable((int) $user['id'], (string) $_SESSION['totp_setup'], $code);

            if ($codes === null) {
                flash('error', t('Fel kod. Kontrollera att klockan i telefonen stämmer och försök igen.'));
            } else {
                unset($_SESSION['totp_setup']);
                $_SESSION['totp_codes'] = $codes;

                // Andra enheter måste logga in igen, nu med kod
                Auth::endSessions((int) $user['id'], true);
                flash('success', t('Tvåstegsverifiering är påslagen.'));
            }
        }

        // Stänga av och nya återställningskoder kräver en giltig kod
        if (in_array($action, ['totp_disable', 'totp_regen'], true) && Totp::isEnabled($user)) {
            if ($action === 'totp_disable' && !Mfa::canRemoveTotp($user)) {
                flash('error', t('Tvåstegsverifiering krävs för ditt konto. Lägg till en passkey först om du vill stänga av koden från appen.'));
            } elseif (Totp::verifyUser($user, $code) === null) {
                flash('error', t('Fel kod. Försök igen.'));
            } elseif ($action === 'totp_disable') {
                Totp::disable((int) $user['id']);
                flash('success', t('Tvåstegsverifiering är avstängd.'));
            } else {
                $_SESSION['totp_codes'] = Totp::regenerateRecovery((int) $user['id']);
                flash('success', t('Nya återställningskoder är skapade. De gamla gäller inte längre.'));
            }
        }

        redirect('profile.php');
    }

    // ---------------------------------------------------------
    // Ta bort passkey
    // ---------------------------------------------------------
    if ($action === 'delete_passkey') {
        if (!Mfa::canRemovePasskey($user)) {
            flash('error', t('Tvåstegsverifiering krävs för ditt konto. Slå på kod från app eller lägg till en annan passkey innan du tar bort den här.'));
            redirect('profile.php');
        }

        Passkeys::delete((int) $user['id'], (int) ($_POST['passkey_id'] ?? 0));

        flash('success', t('Passkeyn är borttagen.'));
        redirect('profile.php');
    }
}

$passkeys = config('auth.passkeys_enabled', true) ? Passkeys::forUser((int) $user['id']) : [];

// Inloggade enheter
$sessions         = Sessions::forUser((int) $user['id']);
$currentSessionId = Sessions::currentId();

// Tvåstegsverifiering: hemlighet under inställning och nya återställningskoder (visas en gång)
$totpSetup = $_SESSION['totp_setup'] ?? null;
$totpCodes = $_SESSION['totp_codes'] ?? null;
unset($_SESSION['totp_codes']);

layout_header(t('Min profil'), 'profile');
?>

<div class="page-head">
    <h1><?= t('Min profil') ?></h1>
</div>

<?php if (Mfa::mustEnroll($user)): ?>
    <div class="alert alert-warning">
        <strong><?= t('Tvåstegsverifiering krävs') ?></strong><br>
        <?php if (config('auth.passkeys_enabled', true)): ?>
            <?= t('Slå på tvåstegsverifiering med en autentiseringsapp eller lägg till en passkey innan du kan använda helpdesken.') ?>
        <?php else: ?>
            <?= t('Slå på tvåstegsverifiering med en autentiseringsapp innan du kan använda helpdesken.') ?>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<div class="grid-2 profile-grid">

    <!-- Vänster: uppgifter, passkeys och tvåstegsverifiering -->
    <div class="stack">
        <form method="post" class="card form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="profile">

            <h3><?= t('Uppgifter') ?></h3>

            <label for="name"><?= t('Namn') ?></label>
            <input type="text" id="name" name="name" value="<?= h($user['name']) ?>" required <?= $isM365 ? 'readonly' : '' ?>>
            <?php if ($isM365): ?>
                <p class="hint"><?= t('Namn och e-post hämtas från') ?> <?= h($idpName) ?>.</p>
            <?php endif; ?>

            <label for="theme"><?= t('Tema') ?></label>
            <select id="theme" name="theme">
                <option value="auto"  <?= $user['theme'] === 'auto' ? 'selected' : '' ?>><?= t('Följ systemet') ?></option>
                <option value="light" <?= $user['theme'] === 'light' ? 'selected' : '' ?>><?= t('Ljust') ?></option>
                <option value="dark"  <?= $user['theme'] === 'dark' ? 'selected' : '' ?>><?= t('Mörkt') ?></option>
            </select>

            <label for="language"><?= t('Språk') ?></label>
            <select id="language" name="language">
                <option value=""><?= t('Standard ({language})', ['language' => I18n::LANGUAGES[I18n::defaultLanguage()]]) ?></option>
                <?php foreach (I18n::LANGUAGES as $code => $languageName): ?>
                    <option value="<?= h($code) ?>" <?= ($user['language'] ?? '') === $code ? 'selected' : '' ?>><?= h($languageName) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="hint"><?= t('Gäller både webben och mailen du får.') ?></p>

            <label class="checkbox">
                <input type="checkbox" name="notify_email" value="1" <?= $user['notify_email'] ? 'checked' : '' ?>>
                <?= t('Skicka mail när något händer i mina ärenden') ?>
            </label>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            </div>
        </form>

        <?php if (config('auth.passkeys_enabled', true) || !$isM365): ?>
            <div class="card security-card" id="totp">
                <?php if (config('auth.passkeys_enabled', true)): ?>
                    <h3><?= t('Passkeys') ?></h3>
                <p class="muted">
                    <?= t('Logga in med fingeravtryck, ansiktsigenkänning, PIN eller säkerhetsnyckel i stället för lösenord.') ?>
                </p>

                <?php if ($passkeys): ?>
                    <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th><?= t('Namn') ?></th>
                                <th><?= t('Skapad') ?></th>
                                <th><?= t('Senast använd') ?></th>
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
                                        <form method="post" class="confirm" data-confirm="<?= t('Ta bort passkeyn?') ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_passkey">
                                            <input type="hidden" name="passkey_id" value="<?= (int) $passkey['id'] ?>">
                                            <button type="submit" class="btn btn-small btn-danger"><?= t('Ta bort') ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                <?php endif; ?>

                <div class="inline-form passkey-add">
                    <input type="text" id="passkey-name" placeholder="<?= t('Namn, t.ex. Jobbdatorn') ?>" maxlength="100">
                    <button type="button" class="btn btn-primary" id="passkey-register"><?= t('Lägg till passkey') ?></button>
                </div>
                <?php endif; ?>

                <?php if (!$isM365): ?>
                    <h3 class="card-subhead"><?= t('Tvåstegsverifiering') ?></h3>
                <?php if ($totpCodes): ?>
                    <div class="alert alert-info">
                        <strong><?= t('Spara dina återställningskoder') ?></strong><br>
                        <?= t('Varje kod fungerar en gång om du tappar bort telefonen. De visas bara nu.') ?>
                    </div>
                    <ul class="totp-codes">
                        <?php foreach ($totpCodes as $recoveryCode): ?>
                            <li><code><?= h($recoveryCode) ?></code></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <?php if (Totp::isEnabled($user)): ?>
                    <p>
                        <span class="badge badge-success"><?= t('Påslagen') ?></span>
                        <?= t('Vid inloggning med lösenord krävs också en kod från din autentiseringsapp.') ?>
                        <span class="muted"><?= t('Återställningskoder kvar: {count}', ['count' => Totp::recoveryLeft($user)]) ?></span>
                    </p>

                    <form method="post" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="12"
                               placeholder="<?= t('Kod från appen') ?>" required>
                        <button type="submit" name="action" value="totp_regen" class="btn"><?= t('Nya återställningskoder') ?></button>
                        <button type="submit" name="action" value="totp_disable" class="btn btn-danger"><?= t('Stäng av') ?></button>
                    </form>
                <?php elseif ($totpSetup): ?>
                    <ol class="totp-steps">
                        <li><?= t('Skanna QR-koden med din autentiseringsapp, t.ex. Microsoft Authenticator, Google Authenticator eller Aegis.') ?></li>
                        <li><?= t('Ange den 6-siffriga koden som appen visar.') ?></li>
                    </ol>

                    <div class="totp-qr" data-uri="<?= h(Totp::uri((string) $totpSetup, (string) $user['email'])) ?>"></div>

                    <p class="hint">
                        <?= t('Går det inte att skanna? Ange nyckeln manuellt:') ?>
                        <code class="totp-secret"><?= h(trim(chunk_split((string) $totpSetup, 4, ' '))) ?></code>
                    </p>

                    <form method="post" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7"
                               placeholder="<?= t('6 siffror') ?>" required autofocus>
                        <button type="submit" name="action" value="totp_confirm" class="btn btn-primary"><?= t('Slå på') ?></button>
                        <button type="submit" name="action" value="totp_cancel" class="btn" formnovalidate><?= t('Avbryt') ?></button>
                    </form>
                <?php elseif (empty($user['password_hash'])): ?>
                    <p class="muted"><?= t('Sätt ett lösenord först. Tvåstegsverifiering gäller inloggning med lösenord.') ?></p>
                <?php else: ?>
                    <p class="muted"><?= t('Skydda kontot med en engångskod från en autentiseringsapp när du loggar in med lösenord. Passkeys räknas redan som tvåstegsverifiering.') ?></p>
                    <form method="post">
                        <?= csrf_field() ?>
                        <button type="submit" name="action" value="totp_start" class="btn btn-primary"><?= t('Slå på tvåstegsverifiering') ?></button>
                    </form>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Höger: e-post, lösenord och inloggningar -->
    <div class="stack">
        <!-- Byt e-post (gråat för konton från Microsoft 365 och SSO) -->
        <form method="post" class="card form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="email">

            <h3><?= t('E-post') ?></h3>

            <fieldset <?= $isM365 ? 'disabled' : '' ?>>
                <label for="email"><?= t('E-postadress') ?></label>
                <input type="email" id="email" name="email" value="<?= h($user['email']) ?>" required>

                <?php if (!empty($user['password_hash']) && !$isM365): ?>
                    <label for="email_password"><?= t('Bekräfta med lösenord') ?></label>
                    <input type="password" id="email_password" name="current_password" required autocomplete="current-password">
                <?php endif; ?>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?= t('Byt e-post') ?></button>
                </div>
            </fieldset>
        </form>

        <!-- Byt lösenord -->
        <form method="post" class="card form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="password">

            <h3><?= empty($user['password_hash']) && !$isM365 ? t('Sätt lösenord') : t('Byt lösenord') ?></h3>

            <fieldset <?= $isM365 ? 'disabled' : '' ?>>
                <?php if (!empty($user['password_hash']) || $isM365): ?>
                    <label for="current_password"><?= t('Nuvarande lösenord') ?></label>
                    <input type="password" id="current_password" name="current_password" required autocomplete="current-password">
                <?php endif; ?>

                <label for="new_password"><?= t('Nytt lösenord (minst') ?> <?= $minLen ?> <?= t('tecken)') ?></label>
                <input type="password" id="new_password" name="new_password" required minlength="<?= $minLen ?>" autocomplete="new-password">

                <label for="repeat_password"><?= t('Upprepa nytt lösenord') ?></label>
                <input type="password" id="repeat_password" name="repeat_password" required autocomplete="new-password">

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary"><?= t('Spara lösenord') ?></button>
                </div>
            </fieldset>
        </form>

        <!-- Inloggade enheter -->
        <div class="card sessions-card">
            <h3><?= t('Inloggningar') ?></h3>

            <ul class="session-list">
                <?php foreach ($sessions as $session): ?>
                    <?php $isCurrent = (int) $session['id'] === $currentSessionId; ?>
                    <li>
                        <div>
                            <strong><?= h($session['device']) ?></strong>
                            <?php if ($isCurrent): ?>
                                <span class="badge badge-success"><?= t('Den här enheten') ?></span>
                            <?php endif; ?>
                            <div class="muted small">
                                <?= h($session['ip'] ?: '-') ?>
                                &middot; <?= t('Inloggad {when}', ['when' => format_datetime($session['created_at'])]) ?>
                                &middot; <?= t('Aktiv {when}', ['when' => time_ago($session['last_seen_at'])]) ?>
                            </div>
                        </div>
                        <?php if (!$isCurrent): ?>
                            <form method="post" class="confirm" data-confirm="<?= t('Logga ut den här enheten?') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="end_session">
                                <input type="hidden" name="session_id" value="<?= (int) $session['id'] ?>">
                                <button type="submit" class="btn btn-small"><?= t('Logga ut') ?></button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php if (count($sessions) > 1): ?>
                <form method="post" class="confirm form-actions" data-confirm="<?= t('Logga ut från alla andra enheter?') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="end_sessions">
                    <button type="submit" class="btn btn-danger"><?= t('Logga ut från alla andra enheter') ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php layout_footer(); ?>
