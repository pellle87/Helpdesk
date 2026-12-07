<?php
/**
 * Administration: API-tokens för system som skapar ärenden, t.ex. larm från VM Monitor.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

$newToken = null;

if (is_post()) {
    csrf_check();

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        try {
            $created = ApiTokens::create(
                (string) ($_POST['name'] ?? ''),
                (int) ($_POST['category_id'] ?? 0) ?: null,
                (string) ($_POST['priority'] ?? 'normal'),
                !empty($_POST['auto_resolve'])
            );

            // Token visas bara en gång, direkt på denna sida
            $newToken = ['name' => trim((string) $_POST['name']), 'token' => $created['token']];
        } catch (InvalidArgumentException $e) {
            flash('error', $e->getMessage());
            redirect('admin/api.php');
        }
    } elseif ($action === 'delete') {
        ApiTokens::delete((int) ($_POST['id'] ?? 0));
        flash('success', t('Token borttagen. Systemet som använde den kan inte längre skapa ärenden.'));
        redirect('admin/api.php');
    }
}

$tokens     = ApiTokens::all();
$categories = DB::all('SELECT id, name FROM categories ORDER BY name');
$endpoint   = url('integration.php');

layout_header('API', 'admin');
admin_nav('api');
?>

<div class="page-head">
    <div>
        <h1><?= t('API') ?></h1>
        <p class="muted"><?= t('Låt andra system skapa ärenden, till exempel larm från VM Monitor.') ?></p>
    </div>
</div>

<?php if ($newToken): ?>
    <div class="alert alert-success">
        <strong><?= t('Token för') ?> <?= h($newToken['name']) ?></strong> <?= t('– kopiera den nu, den visas inte igen:') ?>
        <pre style="margin:8px 0 0;white-space:pre-wrap;word-break:break-all;"><code><?= h($newToken['token']) ?></code></pre>
    </div>
<?php endif; ?>

<div class="grid-2">
    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">

        <h3><?= t('Ny token') ?></h3>

        <label for="name"><?= t('Namn') ?></label>
        <input type="text" id="name" name="name" maxlength="100" required placeholder="<?= t('VM Monitor') ?>">

        <label for="category_id"><?= t('Kategori för nya ärenden') ?></label>
        <select id="category_id" name="category_id">
            <option value=""><?= t('(ingen)') ?></option>
            <?php foreach ($categories as $cat): ?>
                <option value="<?= (int) $cat['id'] ?>"><?= h($cat['name']) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="priority"><?= t('Standardprioritet') ?></label>
        <select id="priority" name="priority">
            <?php foreach (priority_labels() as $key => $label): ?>
                <option value="<?= h($key) ?>" <?= $key === 'normal' ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>

        <label class="checkbox">
            <input type="checkbox" name="auto_resolve" value="1" checked>
            <?= t('Markera ärendet som löst när larmet är åtgärdat') ?>
        </label>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Skapa token') ?></button>
        </div>
    </form>

    <div class="card">
        <h3><?= t('Så fungerar det') ?></h3>
        <dl class="details">
            <dt><?= t('Adress') ?></dt>
            <dd><code><?= h($endpoint) ?></code></dd>
            <dt><?= t('Inloggning') ?></dt>
            <dd><?= t('Rubriken') ?> <code>Authorization: Bearer &lt;token&gt;</code><?= t('. Bara en hash av token sparas.') ?></dd>
            <dt><?= t('Ett ärende per larm') ?></dt>
            <dd><?= t('Larmet har ett id (') ?><code>ref</code><?= t('). Så länge ärendet är öppet läggs nya händelser som kommentarer i det, i stället för nya ärenden.') ?></dd>
            <dt><?= t('Åtgärdat') ?></dt>
            <dd><?= t('Ett ok-meddelande löser ärendet (om det är valt på token) eller lägger en kommentar.') ?></dd>
            <dt><?= t('Beställare') ?></dt>
            <dd><?= t('Ärendena skapas av ett eget konto med tokens namn. Kontot har inget lösenord och får inga mail.') ?></dd>
        </dl>
        <p class="hint"><?= t('Testa:') ?> <code>curl -H "Authorization: Bearer &lt;token&gt;" <?= h($endpoint) ?></code></p>
    </div>
</div>

<div class="card table-wrap">
    <h3><?= t('Tokens') ?></h3>
    <?php if (!$tokens): ?>
        <p class="muted"><?= t('Inga tokens ännu.') ?></p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Namn') ?></th>
                    <th><?= t('Börjar med') ?></th>
                    <th><?= t('Kategori') ?></th>
                    <th><?= t('Prioritet') ?></th>
                    <th><?= t('Löser vid ok') ?></th>
                    <th><?= t('Senast använd') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tokens as $row): ?>
                    <tr>
                        <td><?= h($row['name']) ?></td>
                        <td><code><?= h($row['token_prefix']) ?>…</code></td>
                        <td><?= h($row['category_name'] ?? '–') ?></td>
                        <td><?= h(priority_label((string) $row['priority'])) ?></td>
                        <td><?= $row['auto_resolve'] ? t('Ja') : t('Nej') ?></td>
                        <td class="nowrap"><?= $row['last_used_at'] ? h(format_datetime($row['last_used_at'])) : t('Aldrig') ?></td>
                        <td>
                            <form method="post" class="confirm" data-confirm="<?= t('Ta bort token? Systemet som använder den slutar fungera.') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                <button type="submit" class="btn btn-small btn-danger"><?= t('Ta bort') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php layout_footer(); ?>
