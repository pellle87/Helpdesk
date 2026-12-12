<?php
/**
 * Administration: API-nycklar (tokens) för andra system.
 *
 * Varje token har egna behörigheter: larm från t.ex. VM Monitor (integration.php)
 * och läsning eller ändring via det allmänna REST-API:t (rest.php).
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

$newToken = null;
$editId   = (int) ($_GET['edit'] ?? 0);

/**
 * Fälten från formuläret, gemensamt för ny och ändrad token.
 */
function api_form_values(): array
{
    return [
        (string) ($_POST['name'] ?? ''),
        (int) ($_POST['category_id'] ?? 0) ?: null,
        (string) ($_POST['priority'] ?? 'normal'),
        !empty($_POST['auto_resolve']),
        is_array($_POST['scopes'] ?? null) ? $_POST['scopes'] : [],
        (string) ($_POST['allowed_ips'] ?? ''),
        (string) ($_POST['expires_at'] ?? ''),
    ];
}

if (is_post()) {
    csrf_check();

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        try {
            $created = ApiTokens::create(...api_form_values());

            // Token visas bara en gång, direkt på denna sida
            $newToken = ['name' => trim((string) $_POST['name']), 'token' => $created['token']];
        } catch (InvalidArgumentException $e) {
            flash('error', $e->getMessage());
            redirect('admin/api.php');
        }
    } elseif ($action === 'update') {
        $id = (int) ($_POST['id'] ?? 0);

        try {
            ApiTokens::update($id, ...api_form_values());
            flash('success', t('Token sparad.'));
            redirect('admin/api.php');
        } catch (InvalidArgumentException $e) {
            flash('error', $e->getMessage());
            redirect('admin/api.php?edit=' . $id);
        }
    } elseif ($action === 'delete') {
        ApiTokens::delete((int) ($_POST['id'] ?? 0));
        flash('success', t('Token borttagen. Systemet som använde den kan inte längre anropa API:t.'));
        redirect('admin/api.php');
    }
}

$tokens     = ApiTokens::all();
$categories = DB::all('SELECT id, name FROM categories ORDER BY name');
$alertUrl   = url('integration.php');
$restUrl    = url('rest.php');
$editing    = null;

foreach ($tokens as $row) {
    if ((int) $row['id'] === $editId) {
        $editing = $row;
    }
}

$form = $editing ?? [
    'name'         => '',
    'category_id'  => null,
    'priority'     => 'normal',
    'auto_resolve' => 1,
    'scopes'       => '',
    'allowed_ips'  => '',
    'expires_at'   => null,
];

$formScopes = ApiTokens::scopeList($form);

layout_header('API', 'admin');
admin_nav('api');
?>

<div class="page-head">
    <h1><?= t('API') ?></h1>
</div>

<?php if ($newToken): ?>
    <div class="alert alert-success">
        <strong><?= t('Token för') ?> <?= h($newToken['name']) ?></strong> <?= t('– kopiera den nu, den visas inte igen:') ?>
        <pre style="margin:8px 0 0;white-space:pre-wrap;word-break:break-all;"><code><?= h($newToken['token']) ?></code></pre>
    </div>
<?php endif; ?>

<div class="grid-2">
    <form method="post" class="card form" action="<?= h(url('admin/api.php')) ?>">
        <?= csrf_field() ?>
        <?php if ($editing): ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
            <h3><?= t('Ändra token') ?>: <?= h($editing['name']) ?></h3>
            <p class="hint"><?= t('Nyckeln är densamma, så systemet som använder den behöver inte ändras.') ?></p>
        <?php else: ?>
            <input type="hidden" name="action" value="create">
            <h3><?= t('Ny token') ?></h3>
        <?php endif; ?>

        <label for="name"><?= t('Namn') ?></label>
        <input type="text" id="name" name="name" maxlength="100" required value="<?= h($form['name']) ?>" placeholder="<?= t('VM Monitor') ?>">

        <fieldset class="api-scopes">
            <legend><?= t('Behörigheter') ?></legend>
            <?php foreach (ApiTokens::scopes() as $scope => $label): ?>
                <label class="checkbox<?= $scope === 'tickets.internal' ? ' api-scope-sub' : '' ?>">
                    <input type="checkbox" name="scopes[]" value="<?= h($scope) ?>"
                           <?= in_array($scope, $formScopes, true) ? 'checked' : '' ?>>
                    <span><code><?= h($scope) ?></code> <?= h($label) ?></span>
                </label>
            <?php endforeach; ?>
        </fieldset>

        <details class="api-alert-settings" <?= in_array('alerts', $formScopes, true) || !$editing ? 'open' : '' ?>>
            <summary><?= t('Inställningar för larm och nya ärenden') ?></summary>

            <label for="category_id"><?= t('Kategori för nya ärenden') ?></label>
            <select id="category_id" name="category_id">
                <option value=""><?= t('(ingen)') ?></option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int) $cat['id'] ?>" <?= (int) $form['category_id'] === (int) $cat['id'] ? 'selected' : '' ?>><?= h($cat['name']) ?></option>
                <?php endforeach; ?>
            </select>

            <label for="priority"><?= t('Standardprioritet') ?></label>
            <select id="priority" name="priority">
                <?php foreach (priority_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $key === $form['priority'] ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>

            <label class="checkbox">
                <input type="checkbox" name="auto_resolve" value="1" <?= $form['auto_resolve'] ? 'checked' : '' ?>>
                <?= t('Markera ärendet som löst när larmet är åtgärdat') ?>
            </label>
        </details>

        <label for="allowed_ips"><?= t('Tillåtna adresser') ?></label>
        <textarea id="allowed_ips" name="allowed_ips" rows="2" placeholder="192.168.1.20&#10;10.0.0.0/24"><?= h((string) $form['allowed_ips']) ?></textarea>
        <p class="hint"><?= t('En IP-adress eller ett nät (CIDR) per rad. Tomt = alla adresser.') ?></p>

        <label for="expires_at"><?= t('Giltig till och med') ?></label>
        <input type="date" id="expires_at" name="expires_at" value="<?= h($form['expires_at'] ? substr((string) $form['expires_at'], 0, 10) : '') ?>">
        <p class="hint"><?= t('Tomt = ingen sista dag.') ?></p>

        <div class="form-actions">
            <?php if ($editing): ?>
                <a href="<?= h(url('admin/api.php')) ?>" class="btn"><?= t('Avbryt') ?></a>
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            <?php else: ?>
                <button type="submit" class="btn btn-primary"><?= t('Skapa token') ?></button>
            <?php endif; ?>
        </div>
    </form>

    <div class="card">
        <h3><?= t('Så fungerar det') ?></h3>
        <dl class="details">
            <dt><?= t('Inloggning') ?></dt>
            <dd><?= t('Rubriken') ?> <code>Authorization: Bearer &lt;token&gt;</code><?= t('. Bara en hash av token sparas.') ?></dd>
            <dt><?= t('REST-API') ?></dt>
            <dd><code><?= h($restUrl) ?>?path=&lt;<?= t('sökväg') ?>&gt;</code></dd>
            <dt><?= t('Larm') ?></dt>
            <dd><code><?= h($alertUrl) ?></code> (<code>alerts</code>). <?= t('Larmet har ett id (') ?><code>ref</code><?= t('). Så länge ärendet är öppet läggs nya händelser som kommentarer i det, i stället för nya ärenden.') ?></dd>
            <dt><?= t('Författare') ?></dt>
            <dd><?= t('Det som token skapar står på ett eget konto med tokens namn. Kontot har inget lösenord och får inga mail.') ?></dd>
            <dt><?= t('Gränser') ?></dt>
            <dd><?= t('{requests} anrop och {writes} ändringar per token och 10 minuter.', ['requests' => RestApi::LIMIT_REQUESTS, 'writes' => RestApi::LIMIT_WRITES]) ?></dd>
        </dl>

        <h4><?= t('Adresser i REST-API:t') ?></h4>
        <table class="table api-endpoints">
            <tbody>
                <?php
                $endpoints = [
                    ['GET',   'me',                         '',                 t('Tokens namn och behörigheter')],
                    ['GET',   'tickets',                    'tickets.read',     t('Lista ärenden. Filter: status, priority, type, assigned_to, requester_id, category_id, in_inbox, q, created_since, updated_since, page, per_page')],
                    ['GET',   'tickets/{id}',               'tickets.read',     t('Ett ärende med beskrivning, kommentarer, bilagor och checklista')],
                    ['GET',   'tickets/{id}/comments',      'tickets.read',     t('Kommentarer')],
                    ['GET',   'tickets/{id}/attachments/{id}', 'tickets.read',  t('Ladda ner en bilaga')],
                    ['POST',  'tickets',                    'tickets.write',    t('Skapa ärende: subject, body, requester_email, priority, type, category_ids')],
                    ['PATCH', 'tickets/{id}',               'tickets.write',    t('Ändra: status, priority, assigned_to, category_ids, subject (resolution_code och resolution_text vid Löst/Stängd)')],
                    ['POST',  'tickets/{id}/comments',      'tickets.write',    t('Kommentera: body, internal')],
                    ['GET',   'categories',                 'tickets.read',     t('Kategorier')],
                    ['GET',   'inbox/count',                'inbox.read',       t('Antal ärenden i inkorgen')],
                    ['GET',   'inbox',                      'inbox.read',       t('Ärendena i inkorgen')],
                    ['GET',   'stats',                      'stats.read',       t('Antal ärenden per status, prioritet och typ, försenade, skapade och lösta')],
                    ['GET',   'users',                      'users.read',       t('Användare. Filter: q, role, active')],
                    ['GET',   'operators',                  'users.read',       t('Handläggare')],
                    ['GET',   'kb',                         'kb.read',          t('Instruktioner. Filter: q, category')],
                    ['GET',   'calendar',                   'calendar.read',    t('Gemensamma händelser. Filter: from, to')],
                    ['GET',   'time',                       'time.read',        t('Tidrapporter. Filter: from, to, user_id, invoiced')],
                ];
                ?>
                <?php foreach ($endpoints as [$method, $path, $scope, $text]): ?>
                    <tr>
                        <td class="nowrap"><code><?= h($method) ?></code></td>
                        <td class="nowrap"><code><?= h($path) ?></code></td>
                        <td><?= h($text) ?><?php if ($scope !== ''): ?> <span class="muted small">(<?= h($scope) ?>)</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="hint"><?= t('Testa:') ?> <code>curl -H "Authorization: Bearer &lt;token&gt;" "<?= h($restUrl) ?>?path=inbox/count"</code></p>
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
                    <th><?= t('Behörigheter') ?></th>
                    <th><?= t('Adresser') ?></th>
                    <th><?= t('Giltig till') ?></th>
                    <th><?= t('Senast använd') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tokens as $row): ?>
                    <tr>
                        <td><?= h($row['name']) ?></td>
                        <td><code><?= h($row['token_prefix']) ?>…</code></td>
                        <td>
                            <?php foreach (ApiTokens::scopeList($row) as $scope): ?>
                                <span class="badge" title="<?= h(ApiTokens::scopes()[$scope]) ?>"><?= h($scope) ?></span>
                            <?php endforeach; ?>
                        </td>
                        <td class="small"><?= $row['allowed_ips'] ? nl2br(h((string) $row['allowed_ips'])) : t('Alla') ?></td>
                        <td class="nowrap">
                            <?php if (!$row['expires_at']): ?>
                                –
                            <?php elseif (ApiTokens::isExpired($row)): ?>
                                <span class="badge badge-danger"><?= t('Utgången') ?></span>
                            <?php else: ?>
                                <?= h(substr((string) $row['expires_at'], 0, 10)) ?>
                            <?php endif; ?>
                        </td>
                        <td class="nowrap"><?= $row['last_used_at'] ? h(format_datetime($row['last_used_at'])) : t('Aldrig') ?></td>
                        <td class="nowrap">
                            <a href="<?= h(url('admin/api.php', ['edit' => (int) $row['id']])) ?>" class="btn btn-small"><?= t('Ändra') ?></a>
                            <form method="post" class="confirm api-token-actions" data-confirm="<?= t('Ta bort token? Systemet som använder den slutar fungera.') ?>">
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
