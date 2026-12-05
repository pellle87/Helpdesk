<?php
/**
 * Administration: Microsoft 365-konton och roller via Entra ID-grupper.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

$admin      = Auth::requireAdmin();
$testResult = null;
$testError  = null;
$testValue  = '';

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $rows = is_array($_POST['map'] ?? null) ? $_POST['map'] : [];

        M365Roles::saveSettings(
            (string) ($_POST['default_role'] ?? 'user'),
            !empty($_POST['auto_provision']),
            $rows
        );

        flash('success', 'Inställningarna är sparade. De gäller från nästa inloggning.');
        redirect('admin/m365.php');
    }

    if ($action === 'test') {
        $testValue = trim((string) ($_POST['who'] ?? ''));

        try {
            $testResult = M365Roles::test($testValue);
        } catch (Throwable $e) {
            $testError = $e->getMessage();
        }
    }
}

$map         = M365Roles::groupMap();
$defaultRole = M365Roles::defaultRole();
$loginOn     = M365Login::enabled();
$m365Count   = (int) DB::value("SELECT COUNT(*) FROM users WHERE auth_source = 'm365'");

layout_header('Microsoft 365', 'admin');
admin_nav('m365');
?>

<div class="page-head">
    <div>
        <h1>Microsoft 365</h1>
        <p class="muted">Vilken roll får de som loggar in med sitt Microsoft-konto?</p>
    </div>
</div>

<?php if (!$loginOn): ?>
    <div class="alert alert-info">
        Inloggning med Microsoft 365 är avstängd. Slå på den med <code>m365.login_enabled</code> i config.php.
        Inställningarna nedan kan ändå förberedas.
    </div>
<?php endif; ?>

<form method="post" class="card form" id="m365-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">

    <h3>Nya konton</h3>

    <div class="row">
        <div>
            <label for="default_role">Standardroll</label>
            <select id="default_role" name="default_role">
                <?php foreach (role_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $defaultRole === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="hint">Rollen för den som inte är med i någon av grupperna nedan.</p>
        </div>
        <div>
            <label>&nbsp;</label>
            <label class="checkbox">
                <input type="checkbox" name="auto_provision" value="1" <?= M365Roles::autoProvision() ? 'checked' : '' ?>>
                Skapa konto automatiskt vid första inloggningen
            </label>
            <p class="hint">Av: bara personer som redan finns under Användare kan logga in.</p>
        </div>
    </div>

    <h3 style="margin-top: 24px;">Roller via grupper i Entra ID</h3>
    <p class="muted small">
        Är någon grupp tillagd sätts rollen vid varje inloggning: den högsta rollen bland användarens grupper,
        annars standardrollen. Lämna listan tom för att sätta rollerna för hand under Användare.
        Den sista administratören degraderas aldrig.
    </p>

    <div class="table-scroll">
        <table class="table group-map">
            <thead>
                <tr>
                    <th>Grupp</th>
                    <th>Grupp-id (Object ID)</th>
                    <th>Roll</th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="group-rows">
                <?php foreach ($map as $i => $row): ?>
                    <tr>
                        <td><input type="text" name="map[<?= $i ?>][group_name]" value="<?= h($row['group_name']) ?>" placeholder="Namn (valfritt)"></td>
                        <td><input type="text" name="map[<?= $i ?>][group_id]" value="<?= h($row['group_id']) ?>" class="mono" required></td>
                        <td>
                            <select name="map[<?= $i ?>][role]">
                                <?php foreach (role_labels() as $key => $label): ?>
                                    <option value="<?= h($key) ?>" <?= $row['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td><button type="button" class="icon-btn remove-group" title="Ta bort">&times;</button></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <p class="muted small" id="no-groups" <?= $map ? 'hidden' : '' ?>>Inga grupper tillagda. Rollerna sätts för hand.</p>

    <div class="group-add">
        <label for="group-search">Lägg till grupp</label>
        <div class="inline-form" style="margin-top: 0;">
            <input type="text" id="group-search" placeholder="Sök på gruppens namn eller klistra in grupp-id" autocomplete="off">
            <button type="button" class="btn" id="group-add-id">Lägg till id</button>
        </div>
        <ul class="autocomplete-list group-results" hidden></ul>
        <p class="hint">Sökningen kräver behörigheten GroupMember.Read.All. Annars: kopiera gruppens Object ID från Entra admin center.</p>
    </div>

    <template id="group-row-template">
        <tr>
            <td><input type="text" data-field="group_name" placeholder="Namn (valfritt)"></td>
            <td><input type="text" data-field="group_id" class="mono" required></td>
            <td>
                <select data-field="role">
                    <?php foreach (role_labels() as $key => $label): ?>
                        <option value="<?= h($key) ?>" <?= $key === 'operator' ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td><button type="button" class="icon-btn remove-group" title="Ta bort">&times;</button></td>
        </tr>
    </template>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary">Spara</button>
    </div>
</form>

<div class="grid-2">
    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="test">

        <h3>Testa en användare</h3>
        <p class="muted small">Se vilken roll någon skulle få vid nästa inloggning. Frågar Entra ID direkt.</p>

        <div class="inline-form">
            <input type="text" name="who" value="<?= h($testValue) ?>" placeholder="E-post eller Object ID" required>
            <button type="submit" class="btn">Testa</button>
        </div>

        <?php if ($testError): ?>
            <div class="alert alert-error" style="margin-top: 12px;"><?= h($testError) ?></div>
        <?php elseif ($testResult): ?>
            <div class="alert alert-info" style="margin-top: 12px;">
                <?php if ($testResult['role'] === null): ?>
                    Inga grupper är tillagda, så rollen ändras inte vid inloggning.
                <?php else: ?>
                    Får rollen <strong><?= h(role_labels()[$testResult['role']]) ?></strong>.
                    <?php if ($testResult['groups']): ?>
                        Medlem i: <?= h(implode(', ', array_map(fn ($g) => $g['group_name'] ?: $g['group_id'], $testResult['groups']))) ?>.
                    <?php else: ?>
                        Inte med i någon av grupperna, så standardrollen gäller.
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </form>

    <div class="card">
        <h3>Krav i Entra ID</h3>
        <ol class="small">
            <li>
                <strong>Gruppanspråk i token</strong> (rekommenderas): App-registreringen &rarr; Token configuration
                &rarr; Add groups claim &rarr; Security groups. Då behövs inga extra anrop vid inloggning.
            </li>
            <li>
                <strong>Eller</strong> programbehörigheten <code>GroupMember.Read.All</code> under API permissions,
                med administratörsmedgivande. Den används också för sökningen och testet på den här sidan,
                och när någon är med i fler än 200 grupper.
            </li>
        </ol>
        <p class="muted small"><?= $m365Count ?> konton loggar in med Microsoft 365.</p>
    </div>
</div>

<?php layout_footer(); ?>
