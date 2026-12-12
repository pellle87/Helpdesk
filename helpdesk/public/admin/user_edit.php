<?php
/**
 * Administration: redigera en användare.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

$admin  = Auth::requireAdmin();
$target = Users::find((int) ($_GET['id'] ?? 0));

if (!$target) {
    flash('error', t('Användaren hittades inte.'));
    redirect('admin/users.php');
}

$errors = [];
$isM365 = in_array($target['auth_source'], ['m365', 'saml'], true);
$isSelf = (int) $target['id'] === (int) $admin['id'];

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? 'save';

    // Tappad telefon: administratören stänger av tvåstegsverifieringen
    if ($action === 'totp_reset') {
        Totp::disable((int) $target['id']);
        Auth::endSessions((int) $target['id']);
        flash('success', t('Tvåstegsverifiering är avstängd för användaren. Hen kan slå på den igen under Min profil.'));
        redirect('admin/user_edit.php', ['id' => (int) $target['id']]);
    }

    if ($action === 'save') {
        $name     = trim((string) ($_POST['name'] ?? ''));
        $email    = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $role     = (string) ($_POST['role'] ?? 'user');
        $isActive = !empty($_POST['is_active']) ? 1 : 0;
        $password = (string) ($_POST['password'] ?? '');
        $manager  = (int) ($_POST['manager_id'] ?? 0);
        $minLen   = (int) config('auth.min_password_length', 10);

        if ($name === '') {
            $errors[] = t('Ange namn.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = t('Ogiltig e-postadress.');
        } elseif (Users::emailTaken($email, (int) $target['id'])) {
            $errors[] = t('E-postadressen används av ett annat konto.');
        }
        if (!array_key_exists($role, role_labels())) {
            $errors[] = t('Ogiltig roll.');
        }
        if ($isSelf && ($role !== 'admin' || !$isActive)) {
            $errors[] = t('Du kan inte ta bort din egen administratörsbehörighet eller inaktivera dig själv.');
        }
        if ($manager === (int) $target['id']) {
            $errors[] = t('En användare kan inte vara sin egen chef.');
        }
        if ($password !== '' && mb_strlen($password) < $minLen) {
            $errors[] = t('Lösenordet måste vara minst {count} tecken.', ['count' => $minLen]);
        }

        if (!$errors) {
            $data = [
                'name'      => $name,
                'email'     => $email,
                'role'       => $role,
                'is_active'  => $isActive,
                'manager_id' => $manager > 0 ? $manager : null,
            ];

            if ($password !== '') {
                $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);

                // Ett konto skapat via mail blir lokalt när det får lösenord
                if ($target['auth_source'] === 'email') {
                    $data['auth_source'] = 'local';
                }
            }

            DB::update('users', $data, 'id = :id', ['id' => $target['id']]);

            // Nytt lösenord eller inaktiverat konto: avsluta användarens inloggningar
            if ($password !== '' || (!$isActive && $target['is_active'])) {
                Auth::endSessions((int) $target['id']);
            }

            flash('success', t('Användaren är sparad.'));
            redirect('admin/user_edit.php', ['id' => $target['id']]);
        }
    }

    if ($action === 'send_link' && PasswordTokens::userCanUsePassword($target)) {
        if (!Mailer::configured()) {
            flash('error', t('Ingen länk skickades eftersom utskick av mail inte är konfigurerat under Administration → E-post.'));
        } elseif (empty($target['password_hash'])) {
            PasswordTokens::sendInvite($target, $admin);
            flash('success', t('En inbjudan har skickats till ') . $target['email'] . '.');
        } else {
            PasswordTokens::sendReset($target);
            flash('success', t('En återställningslänk har skickats till ') . $target['email'] . '.');
        }

        redirect('admin/user_edit.php', ['id' => $target['id']]);
    }

    if ($action === 'remove_passkeys') {
        DB::query('DELETE FROM passkeys WHERE user_id = ?', [$target['id']]);

        flash('success', t('Alla passkeys för användaren är borttagna.'));
        redirect('admin/user_edit.php', ['id' => $target['id']]);
    }
}

$ticketCount  = (int) DB::value('SELECT COUNT(*) FROM ticket_users WHERE user_id = ?', [$target['id']]);
$passkeyCount = (int) DB::value('SELECT COUNT(*) FROM passkeys WHERE user_id = ?', [$target['id']]);

layout_header(t('Redigera användare'), 'admin');
admin_nav('users');
?>

<div class="page-head">
    <div>
        <a href="<?= h(url('admin/users.php')) ?>" class="back-link"><?= t('&larr; Användare') ?></a>
        <h1><?= h($target['name']) ?></h1>
    </div>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<div class="grid-2-1">
    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">

        <label for="name"><?= t('Namn') ?></label>
        <input type="text" id="name" name="name" value="<?= h($target['name']) ?>" required>

        <label for="email"><?= t('E-post') ?></label>
        <input type="email" id="email" name="email" value="<?= h($target['email']) ?>" required>
        <?php if ($isM365): ?>
            <p class="hint"><?= t('Konto från M365/SSO: namn skrivs över vid nästa inloggning.') ?></p>
        <?php endif; ?>

        <label for="role"><?= t('Roll') ?></label>
        <?php if ($target['auth_source'] === 'm365' && M365Roles::groupMap()): ?>
            <p class="hint"><?= t('Rollen styrs av grupperna under Microsoft 365 och sätts om vid nästa inloggning.') ?></p>
        <?php endif; ?>
        <select id="role" name="role">
            <?php foreach (role_labels() as $key => $label): ?>
                <option value="<?= h($key) ?>" <?= $target['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="manager_id"><?= t('Chef') ?></label>
        <select id="manager_id" name="manager_id">
            <option value="0"><?= t('Ingen') ?></option>
            <?php foreach (Groups::managerOptions() as $option): ?>
                <?php if ((int) $option['id'] !== (int) $target['id']): ?>
                    <option value="<?= (int) $option['id'] ?>" <?= (int) ($target['manager_id'] ?? 0) === (int) $option['id'] ? 'selected' : '' ?>>
                        <?= h($option['name']) ?>
                    </option>
                <?php endif; ?>
            <?php endforeach; ?>
        </select>
        <p class="hint"><?= t('Användare med rollen Chef, Operatör eller Administratör. Vad chefen får göra ställs in under Administration > Grupper/bolag.') ?></p>

        <?php $userGroups = Groups::namesFor((int) $target['id']); ?>
        <?php if ($userGroups): ?>
            <p class="muted small"><?= t('Grupper:') ?> <?= h(implode(', ', $userGroups)) ?></p>
        <?php endif; ?>

        <?php if (!$isM365): ?>
            <label for="password"><?= t('Nytt lösenord') ?></label>
            <input type="password" id="password" name="password" autocomplete="new-password" placeholder="<?= t('Lämna tomt för att behålla') ?>">
        <?php endif; ?>

        <label class="checkbox">
            <input type="checkbox" name="is_active" value="1" <?= $target['is_active'] ? 'checked' : '' ?>>
            <?= t('Aktivt konto') ?>
        </label>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
        </div>
    </form>

    <div class="card">
        <h3><?= t('Information') ?></h3>
        <dl class="details">
            <dt><?= t('Inloggning') ?></dt>
            <dd><?= h(['local' => t('Lokal'), 'm365' => t('Microsoft 365'), 'saml' => 'SAML/SSO', 'email' => t('Skapad via mail')][$target['auth_source']] ?? '') ?></dd>
            <dt><?= t('Skapad') ?></dt>
            <dd><?= h(format_datetime($target['created_at'])) ?></dd>
            <dt><?= t('Senast inloggad') ?></dt>
            <dd><?= $target['last_login_at'] ? h(format_datetime($target['last_login_at'])) : t('Aldrig') ?></dd>
            <dt><?= t('Ärenden') ?></dt>
            <dd><?= $ticketCount ?></dd>
            <dt><?= t('Passkeys') ?></dt>
            <dd><?= $passkeyCount ?></dd>
            <dt><?= t('Tvåstegsverifiering') ?></dt>
            <dd><?= Totp::isEnabled($target) ? t('Påslagen') : t('Av') ?></dd>
        </dl>

        <?php if (PasswordTokens::userCanUsePassword($target)): ?>
            <form method="post" class="confirm" data-confirm="<?= t('Skicka mail med länk för att välja lösenord?') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="send_link">
                <button type="submit" class="btn btn-small">
                    <?= empty($target['password_hash']) ? t('Skicka inbjudan') : t('Skicka återställningslänk') ?>
                </button>
            </form>
        <?php endif; ?>

        <?php if (Totp::isEnabled($target)): ?>
            <form method="post" class="confirm" data-confirm="<?= t('Stänga av tvåstegsverifiering för användaren? Gör det bara om du vet att det är personen själv som bett om det.') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="totp_reset">
                <button type="submit" class="btn btn-small btn-danger"><?= t('Stäng av tvåstegsverifiering') ?></button>
            </form>
        <?php endif; ?>

        <?php if ($passkeyCount > 0): ?>
            <form method="post" class="confirm" data-confirm="<?= t('Ta bort alla passkeys för användaren?') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remove_passkeys">
                <button type="submit" class="btn btn-small btn-danger"><?= t('Ta bort alla passkeys') ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php layout_footer(); ?>
