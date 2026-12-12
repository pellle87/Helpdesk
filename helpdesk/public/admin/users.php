<?php
/**
 * Administration: lista och skapa användare.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

$admin  = Auth::requireAdmin();
$errors = [];
$form   = ['name' => '', 'email' => '', 'role' => 'user', 'password' => ''];
$invite = true;

if (is_post()) {
    csrf_check();

    foreach ($form as $key => $default) {
        $form[$key] = trim((string) ($_POST[$key] ?? $default));
    }

    $form['email'] = mb_strtolower($form['email']);
    $invite        = !empty($_POST['send_invite']);
    $minLen        = (int) config('auth.min_password_length', 10);

    if ($form['name'] === '') {
        $errors[] = t('Ange namn.');
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = t('Ogiltig e-postadress.');
    } elseif (Users::findByEmail($form['email'])) {
        $errors[] = t('Det finns redan en användare med den e-postadressen.');
    }
    if (!array_key_exists($form['role'], role_labels())) {
        $errors[] = t('Ogiltig roll.');
    }
    if ($form['password'] !== '' && mb_strlen($form['password']) < $minLen) {
        $errors[] = t('Lösenordet måste vara minst {count} tecken.', ['count' => $minLen]);
    }

    if (!$errors) {
        $newId = DB::insert('users', [
            'name'          => $form['name'],
            'email'         => $form['email'],
            'role'          => $form['role'],
            'auth_source'   => 'local',
            'password_hash' => $form['password'] !== '' ? password_hash($form['password'], PASSWORD_DEFAULT) : null,
        ]);

        if ($invite && !Mailer::configured()) {
            flash('success', t('Användaren ') . $form['name'] . t(' har skapats.'));
            flash('error', t('Ingen inbjudan skickades eftersom utskick av mail inte är konfigurerat under Administration → E-post.'));
        } elseif ($invite) {
            PasswordTokens::sendInvite(Users::find($newId), $admin);
            flash('success', t('Användaren ') . $form['name'] . t(' har skapats och fått en inbjudan via mail.'));
        } else {
            flash('success', t('Användaren ') . $form['name'] . t(' har skapats.'));
        }
        redirect('admin/users.php');
    }
}

$q      = trim((string) ($_GET['q'] ?? ''));
$role   = (string) ($_GET['role'] ?? '');
$where  = [];
$params = [];

if ($q !== '') {
    // E-post är krypterad, så delsökning på adressen görs i PHP
    $where[]  = '(name LIKE ? OR ' . Users::idListSql('u.id', Users::idsWithEmailLike($q)) . ')';
    $params[] = '%' . $q . '%';
}

if (array_key_exists($role, role_labels())) {
    $where[]  = 'role = ?';
    $params[] = $role;
}

$users = DB::all(
    'SELECT u.*, (SELECT COUNT(*) FROM passkeys p WHERE p.user_id = u.id) AS passkey_count
     FROM users u ' . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . '
     ORDER BY u.is_active DESC, u.name
     LIMIT 500',
    $params
);

$sourceLabels = ['local' => t('Lokal'), 'm365' => t('Microsoft 365'), 'saml' => 'SAML/SSO', 'email' => t('Via mail')];

layout_header(t('Användare'), 'admin');
admin_nav('users');
?>

<div class="page-head">
    <h1><?= t('Användare') ?></h1>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<div class="grid-2-1">
    <div>
        <form method="get" class="filters card">
            <input type="search" name="q" value="<?= h($q) ?>" placeholder="<?= t('Sök namn eller e-post') ?>">
            <select name="role">
                <option value=""><?= t('Alla roller') ?></option>
                <?php foreach (role_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $role === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn"><?= t('Sök') ?></button>
        </form>

        <div class="card table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th><?= t('Namn') ?></th>
                        <th><?= t('Roll') ?></th>
                        <th><?= t('Inloggning') ?></th>
                        <th><?= t('Senast inloggad') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $row): ?>
                        <tr class="clickable <?= $row['is_active'] ? '' : 'inactive' ?>" data-href="<?= h(url('admin/user_edit.php', ['id' => $row['id']])) ?>">
                            <td>
                                <a href="<?= h(url('admin/user_edit.php', ['id' => $row['id']])) ?>"><?= h($row['name']) ?></a>
                                <?php if (!$row['is_active']): ?>
                                    <span class="badge"><?= t('Inaktiv') ?></span>
                                <?php endif; ?>
                                <div class="small muted"><?= h($row['email']) ?></div>
                            </td>
                            <td><?= h(role_labels()[$row['role']] ?? $row['role']) ?></td>
                            <td>
                                <?= h($sourceLabels[$row['auth_source']] ?? $row['auth_source']) ?>
                                <?php if ($row['passkey_count'] > 0): ?>
                                    <span class="small muted"><?= t('+ passkey') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="nowrap"><?= $row['last_login_at'] ? h(time_ago($row['last_login_at'])) : '<span class="muted">Aldrig</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <form method="post" class="card form">
        <?= csrf_field() ?>
        <h3><?= t('Ny lokal användare') ?></h3>

        <label for="name"><?= t('Namn') ?></label>
        <input type="text" id="name" name="name" value="<?= h($form['name']) ?>" required>

        <label for="email"><?= t('E-post') ?></label>
        <input type="email" id="email" name="email" value="<?= h($form['email']) ?>" required>

        <label for="role"><?= t('Roll') ?></label>
        <select id="role" name="role">
            <?php foreach (role_labels() as $key => $label): ?>
                <option value="<?= h($key) ?>" <?= $form['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="password"><?= t('Lösenord') ?></label>
        <input type="password" id="password" name="password" autocomplete="new-password">
        <p class="hint"><?= t('Lämna tomt och skicka en inbjudan så väljer användaren lösenord själv.') ?></p>

        <label class="checkbox">
            <input type="checkbox" name="send_invite" value="1" <?= $invite ? 'checked' : '' ?>>
            <?= t('Skicka inbjudan via mail') ?>
        </label>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Skapa') ?></button>
        </div>
    </form>
</div>

<?php layout_footer(); ?>
