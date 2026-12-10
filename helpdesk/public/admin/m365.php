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

    // App-registrering och inloggning
    if ($action === 'save_app') {
        $tenant = trim((string) ($_POST['tenant_id'] ?? ''));
        $client = trim((string) ($_POST['client_id'] ?? ''));
        $secret = (string) ($_POST['client_secret'] ?? '');
        $errors = [];

        if ($tenant !== '' && !M365Roles::isGuid($tenant)) {
            $errors[] = t('Katalog-id (tenant) ska vara ett GUID.');
        }

        if ($client !== '' && !M365Roles::isGuid($client)) {
            $errors[] = t('Program-id (client) ska vara ett GUID.');
        }

        if (!empty($_POST['login_enabled']) && ($tenant === '' || $client === '' || (!AppSettings::secretIsSet('m365.client_secret') && $secret === ''))) {
            $errors[] = t('Fyll i katalog-id, program-id och klienthemlighet innan inloggningen slås på.');
        }

        if ($errors) {
            foreach ($errors as $error) {
                flash('error', $error);
            }
            redirect('admin/m365.php');
        }

        $changed = $tenant !== (string) config('m365.tenant_id')
            || $client !== (string) config('m365.client_id')
            || $secret !== '';

        AppSettings::save([
            'm365.tenant_id'     => $tenant,
            'm365.client_id'     => $client,
            'm365.client_secret' => $secret,
            'm365.login_enabled' => !empty($_POST['login_enabled']),
        ]);

        if ($changed) {
            Graph::forgetToken();
        }

        flash('success', t('App-registreringen är sparad. Klienthemligheten lagras krypterad.'));
        redirect('admin/m365.php');
    }

    if ($action === 'test_connection') {
        try {
            Graph::testConnection();
            flash('success', t('Anslutningen fungerar. Helpdesk fick en token från Microsoft.'));
        } catch (Throwable $e) {
            flash('error', t('Anslutningen misslyckades: ') . mb_substr($e->getMessage(), 0, 400));
        }
        redirect('admin/m365.php');
    }

    if ($action === 'save') {
        $rows = is_array($_POST['map'] ?? null) ? $_POST['map'] : [];

        M365Roles::saveSettings(
            (string) ($_POST['default_role'] ?? 'user'),
            !empty($_POST['auto_provision']),
            $rows
        );

        flash('success', t('Inställningarna är sparade. De gäller från nästa inloggning.'));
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

layout_header(t('Microsoft 365'), 'admin');
admin_nav('m365');
?>

<div class="page-head">
    <h1><?= t('Microsoft 365') ?></h1>
</div>

<?php if (AppSettings::fromConfigFile('m365.client_secret')): ?>
    <div class="alert alert-error">
        <?= t('Klienthemligheten ligger i klartext i config.php. Klistra in den nedan och spara,
        så lagras den krypterad. Ta sedan bort värdet ur config.php.') ?>
    </div>
<?php endif; ?>

<form method="post" class="card form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_app">

    <h3><?= t('App-registrering i Entra ID') ?></h3>
    <p class="muted small">
        <?= t('Skapa en app-registrering i Entra admin center och kopiera värdena hit. Samma app används för
        inloggning, mailhämtning och utskick via Graph.') ?>
    </p>

    <div class="row">
        <div>
            <label for="tenant_id"><?= t('Katalog-id (tenant)') ?></label>
            <input type="text" id="tenant_id" name="tenant_id" class="mono" autocomplete="off"
                   value="<?= h((string) config('m365.tenant_id')) ?>" placeholder="00000000-0000-0000-0000-000000000000">
        </div>
        <div>
            <label for="client_id"><?= t('Program-id (client)') ?></label>
            <input type="text" id="client_id" name="client_id" class="mono" autocomplete="off"
                   value="<?= h((string) config('m365.client_id')) ?>" placeholder="00000000-0000-0000-0000-000000000000">
        </div>
    </div>

    <label for="client_secret"><?= t('Klienthemlighet (value)') ?></label>
    <input type="password" id="client_secret" name="client_secret" autocomplete="new-password"
           placeholder="<?= AppSettings::secretIsSet('m365.client_secret') ? t('•••••••• sparad, lämna tomt för att behålla') : t('Klistra in hemlighetens Value') ?>">
    <p class="hint"><?= t('Lagras krypterad och visas aldrig igen. Kom ihåg att förnya den innan den går ut i Entra.') ?></p>

    <label><?= t('Omdirigerings-URI (lägg in under Authentication → Web i app-registreringen)') ?></label>
    <div class="inline-form" style="margin-top: 0;">
        <input type="text" value="<?= h(M365Login::redirectUri()) ?>" readonly class="mono copy-source" id="redirect-uri">
        <button type="button" class="btn copy-btn" data-copy="#redirect-uri"><?= t('Kopiera') ?></button>
    </div>

    <label class="checkbox">
        <input type="checkbox" name="login_enabled" value="1" <?= $loginOn ? 'checked' : '' ?>>
        <?= t('Visa "Logga in med Microsoft 365" på inloggningssidan') ?>
    </label>

    <?php foreach (['m365.tenant_id', 'm365.client_id', 'm365.client_secret', 'm365.login_enabled'] as $cfgKey): ?>
        <?php if (AppSettings::fromConfigFile($cfgKey)): ?>
            <p class="hint"><?= t('Vissa värden kommer från config.php. När du sparar här gäller värdena i webbgränssnittet.') ?></p>
            <?php break; ?>
        <?php endif; ?>
    <?php endforeach; ?>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
    </div>
</form>

<form method="post" class="card test-connection">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="test_connection">
    <span class="muted"><?= t('Kontrollera att katalog-id, program-id och hemlighet stämmer.') ?></span>
    <button type="submit" class="btn"><?= t('Testa anslutningen') ?></button>
</form>

<form method="post" class="card form" id="m365-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">

    <h3><?= t('Roller för Microsoft 365-konton') ?></h3>

    <h4 class="sub-h"><?= t('Nya konton') ?></h4>

    <div class="row">
        <div>
            <label for="default_role"><?= t('Standardroll') ?></label>
            <select id="default_role" name="default_role">
                <?php foreach (role_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>" <?= $defaultRole === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="hint"><?= t('Rollen för den som inte är med i någon av grupperna nedan.') ?></p>
        </div>
        <div>
            <label>&nbsp;</label>
            <label class="checkbox">
                <input type="checkbox" name="auto_provision" value="1" <?= M365Roles::autoProvision() ? 'checked' : '' ?>>
                <?= t('Skapa konto automatiskt vid första inloggningen') ?>
            </label>
            <p class="hint"><?= t('Av: bara personer som redan finns under Användare kan logga in.') ?></p>
        </div>
    </div>

    <h4 class="sub-h" style="margin-top: 24px;"><?= t('Roller via grupper i Entra ID') ?></h4>
    <p class="muted small">
        <?= t('Är någon grupp tillagd sätts rollen vid varje inloggning: den högsta rollen bland användarens grupper,
        annars standardrollen. Lämna listan tom för att sätta rollerna för hand under Användare.
        Den sista administratören degraderas aldrig.') ?>
    </p>

    <div class="table-scroll">
        <table class="table group-map">
            <thead>
                <tr>
                    <th><?= t('Grupp') ?></th>
                    <th><?= t('Grupp-id (Object ID)') ?></th>
                    <th><?= t('Roll') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="group-rows">
                <?php foreach ($map as $i => $row): ?>
                    <tr>
                        <td><input type="text" name="map[<?= $i ?>][group_name]" value="<?= h($row['group_name']) ?>" placeholder="<?= t('Namn (valfritt)') ?>"></td>
                        <td><input type="text" name="map[<?= $i ?>][group_id]" value="<?= h($row['group_id']) ?>" class="mono" required></td>
                        <td>
                            <select name="map[<?= $i ?>][role]">
                                <?php foreach (role_labels() as $key => $label): ?>
                                    <option value="<?= h($key) ?>" <?= $row['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td><button type="button" class="icon-btn remove-group" title="<?= t('Ta bort') ?>">&times;</button></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <p class="muted small" id="no-groups" <?= $map ? 'hidden' : '' ?>><?= t('Inga grupper tillagda. Rollerna sätts för hand.') ?></p>

    <div class="group-add">
        <label for="group-search"><?= t('Lägg till grupp') ?></label>
        <div class="inline-form" style="margin-top: 0;">
            <input type="text" id="group-search" placeholder="<?= t('Sök på gruppens namn eller klistra in grupp-id') ?>" autocomplete="off">
            <button type="button" class="btn" id="group-add-id"><?= t('Lägg till id') ?></button>
        </div>
        <ul class="autocomplete-list group-results" hidden></ul>
        <p class="hint"><?= t('Sökningen kräver behörigheten GroupMember.Read.All. Annars: kopiera gruppens Object ID från Entra admin center.') ?></p>
    </div>

    <template id="group-row-template">
        <tr>
            <td><input type="text" data-field="group_name" placeholder="<?= t('Namn (valfritt)') ?>"></td>
            <td><input type="text" data-field="group_id" class="mono" required></td>
            <td>
                <select data-field="role">
                    <?php foreach (role_labels() as $key => $label): ?>
                        <option value="<?= h($key) ?>" <?= $key === 'operator' ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td><button type="button" class="icon-btn remove-group" title="<?= t('Ta bort') ?>">&times;</button></td>
        </tr>
    </template>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
    </div>
</form>

<div class="grid-2">
    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="test">

        <h3><?= t('Testa en användare') ?></h3>
        <p class="muted small"><?= t('Se vilken roll någon skulle få vid nästa inloggning. Frågar Entra ID direkt.') ?></p>

        <div class="inline-form">
            <input type="text" name="who" value="<?= h($testValue) ?>" placeholder="<?= t('E-post eller Object ID') ?>" required>
            <button type="submit" class="btn"><?= t('Testa') ?></button>
        </div>

        <?php if ($testError): ?>
            <div class="alert alert-error" style="margin-top: 12px;"><?= h($testError) ?></div>
        <?php elseif ($testResult): ?>
            <div class="alert alert-info" style="margin-top: 12px;">
                <?php if ($testResult['role'] === null): ?>
                    <?= t('Inga grupper är tillagda, så rollen ändras inte vid inloggning.') ?>
                <?php else: ?>
                    <?= t('Får rollen') ?> <strong><?= h(role_labels()[$testResult['role']]) ?></strong>.
                    <?php if ($testResult['groups']): ?>
                        <?= t('Medlem i:') ?> <?= h(implode(', ', array_map(fn ($g) => $g['group_name'] ?: $g['group_id'], $testResult['groups']))) ?>.
                    <?php else: ?>
                        <?= t('Inte med i någon av grupperna, så standardrollen gäller.') ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </form>

    <div class="card">
        <h3><?= t('Inställningar i Entra ID') ?></h3>
        <p class="small"><?= t('Gör så här i appregistreringen:') ?></p>
        <ol class="small entra-steps">
            <li>
                <strong>API permissions &rarr; Add a permission &rarr; Microsoft Graph &rarr; Application permissions.</strong>
                <?= t('Lägg till:') ?>
                <ul>
                    <li><code>User.Read.All</code> &ndash; <?= t('namn, fält som avdelning och testet här') ?></li>
                    <li><code>GroupMember.Read.All</code> &ndash; <?= t('grupper för roller och sökningen här') ?></li>
                    <li><code>Mail.Send</code> &ndash; <?= t('om mail skickas via Microsoft 365') ?></li>
                    <li><code>Mail.ReadWrite</code> &ndash; <?= t('om ärenden hämtas från en brevlåda') ?></li>
                </ul>
                <?= t('Klicka sedan på') ?> <strong>Grant admin consent</strong>.
            </li>
            <li>
                <strong>Token configuration &rarr; Add groups claim.</strong>
                <?= t('Kryssa i') ?> <strong>Security groups</strong>. <?= t('Låt') ?> <strong>Group ID</strong> <?= t('vara valt under ID, Access och SAML, och kryssa inte i något annat.') ?>
            </li>
        </ol>
        <p class="muted small"><?= $m365Count ?> <?= t('konton loggar in med Microsoft 365.') ?></p>
    </div>
</div>

<?php layout_footer(); ?>
