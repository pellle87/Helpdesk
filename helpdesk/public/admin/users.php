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
        $errors[] = 'Ange namn.';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Ogiltig e-postadress.';
    } elseif (Users::findByEmail($form['email'])) {
        $errors[] = 'Det finns redan en användare med den e-postadressen.';
    }
    if (!array_key_exists($form['role'], role_labels())) {
        $errors[] = 'Ogiltig roll.';
    }
    if ($form['password'] !== '' && mb_strlen($form['password']) < $minLen) {
        $errors[] = "Lösenordet måste vara minst {$minLen} tecken.";
    }

    if (!$errors) {
        $newId = DB::insert('users', [
            'name'          => $form['name'],
            'email'         => $form['email'],
            'role'          => $form['role'],
            'auth_source'   => 'local',
            'password_hash' => $form['password'] !== '' ? password_hash($form['password'], PASSWORD_DEFAULT) : null,
        ]);

        if ($invite) {
            PasswordTokens::sendInvite(Users::find($newId), $admin);
            flash('success', 'Användaren ' . $form['name'] . ' har skapats och fått en inbjudan via mail.');
        } else {
            flash('success', 'Användaren ' . $form['name'] . ' har skapats.');
        }
        redirect('admin/users.php');
    }
}

$q      = trim((string) ($_GET['q'] ?? ''));
$role   = (string) ($_GET['role'] ?? '');
$where  = [];
$params = [];

if ($q !== '') {
    $where[]  = '(name LIKE ? OR email LIKE ?)';
    $params[] = '%' . $q . '%';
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

$sourceLabels = ['local' => 'Lokal', 'm365' => 'Microsoft 365', 'saml' => 'SAML/SSO', 'email' => 'Via mail'];

layout_header('Användare', 'admin');
admin_nav('users');
?>

<div class="page-head">
    <h1>Användare</h1>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<div class="grid-2-1">
    <div>
        <form method="get" class="filters card">
            <input type="search" name="q" value="<?= h($q) ?>" placeholder="Sök namn eller e-post">
            <select name="role">
                <option value="">Alla roller</option>
                <?php foreach (role_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $role === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn">Sök</button>
        </form>

        <div class="card table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Namn</th>
                        <th>Roll</th>
                        <th>Inloggning</th>
                        <th>Senast inloggad</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $row): ?>
                        <tr class="clickable <?= $row['is_active'] ? '' : 'inactive' ?>" data-href="<?= h(url('admin/user_edit.php', ['id' => $row['id']])) ?>">
                            <td>
                                <a href="<?= h(url('admin/user_edit.php', ['id' => $row['id']])) ?>"><?= h($row['name']) ?></a>
                                <?php if (!$row['is_active']): ?>
                                    <span class="badge">Inaktiv</span>
                                <?php endif; ?>
                                <div class="small muted"><?= h($row['email']) ?></div>
                            </td>
                            <td><?= h(role_labels()[$row['role']] ?? $row['role']) ?></td>
                            <td>
                                <?= h($sourceLabels[$row['auth_source']] ?? $row['auth_source']) ?>
                                <?php if ($row['passkey_count'] > 0): ?>
                                    <span class="small muted">+ passkey</span>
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
        <h3>Ny lokal användare</h3>

        <label for="name">Namn</label>
        <input type="text" id="name" name="name" value="<?= h($form['name']) ?>" required>

        <label for="email">E-post</label>
        <input type="email" id="email" name="email" value="<?= h($form['email']) ?>" required>

        <label for="role">Roll</label>
        <select id="role" name="role">
            <?php foreach (role_labels() as $key => $label): ?>
                <option value="<?= h($key) ?>" <?= $form['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="password">Lösenord</label>
        <input type="password" id="password" name="password" autocomplete="new-password">
        <p class="hint">Lämna tomt och skicka en inbjudan så väljer användaren lösenord själv.</p>

        <label class="checkbox">
            <input type="checkbox" name="send_invite" value="1" <?= $invite ? 'checked' : '' ?>>
            Skicka inbjudan via mail
        </label>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Skapa</button>
        </div>
    </form>
</div>

<?php layout_footer(); ?>
