<?php
/**
 * Administration: självregistrering och tillåtna domäner.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

if (is_post()) {
    csrf_check();

    $invalid = [];
    $domains = Registration::parseDomains((string) ($_POST['domains'] ?? ''), $invalid);
    $enabled = !empty($_POST['enabled']);

    if ($invalid) {
        flash('error', t('Ogiltiga domäner: ') . implode(', ', $invalid) . t('. Skriv t.ex. example.se eller *.example.se.'));
        redirect('admin/registration.php');
    }

    if ($enabled && !$domains) {
        flash('error', t('Ange minst en domän för att kunna slå på registrering.'));
        redirect('admin/registration.php');
    }

    DB::setSetting('registration_enabled', $enabled ? '1' : '0');
    DB::setSetting('registration_domains', implode("\n", $domains));

    flash('success', t('Inställningarna är sparade.'));
    redirect('admin/registration.php');
}

$enabled  = DB::getSetting('registration_enabled') === '1';
$domains  = Registration::domains();
$localOn  = (bool) config('auth.local_enabled', true);
$recent   = DB::all(
    "SELECT name, email, created_at FROM users
     WHERE auth_source = 'local' AND role = 'user'
     ORDER BY created_at DESC, id DESC
     LIMIT 10"
);

layout_header(t('Registrering'), 'admin');
admin_nav('registration');
?>

<div class="page-head">
    <div>
        <h1><?= t('Registrering') ?></h1>
        <p class="muted"><?= t('Låt användare skapa konto själva med sin e-postadress, utan Microsoft 365.') ?></p>
    </div>
</div>

<?php if (!$localOn): ?>
    <div class="alert alert-error">
        <?= t('Lokal inloggning är avstängd (') ?><code>auth.local_enabled</code> <?= t('i config.php), så registrering fungerar inte.') ?>
    </div>
<?php endif; ?>

<div class="grid-2">
    <form method="post" class="card form">
        <?= csrf_field() ?>

        <h3><?= t('Självregistrering') ?></h3>

        <label class="checkbox">
            <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
            <?= t('Tillåt att användare skapar konto själva') ?>
        </label>

        <label for="domains"><?= t('Tillåtna domäner') ?></label>
        <textarea id="domains" name="domains" rows="5" placeholder="example.se&#10;*.example.se"><?= h(implode("\n", $domains)) ?></textarea>
        <p class="hint">
            <?= t('En domän per rad.') ?> <code>example.se</code> <?= t('tillåter bara adresser som slutar på @example.se.') ?>
            <code>*.example.se</code> <?= t('tillåter även underdomäner, t.ex. @kontor.example.se.') ?>
        </p>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
        </div>
    </form>

    <div class="card">
        <h3><?= t('Så fungerar det') ?></h3>
        <dl class="details">
            <dt><?= t('Länk') ?></dt>
            <dd>
                <?php if (Registration::enabled()): ?>
                    <a href="<?= h(url('register.php')) ?>" target="_blank"><?= h(url('register.php')) ?></a>
                    <span class="muted small"><?= t('(visas även på inloggningssidan)') ?></span>
                <?php else: ?>
                    <span class="muted"><?= t('Avstängt') ?></span>
                <?php endif; ?>
            </dd>
            <dt><?= t('Aktivering') ?></dt>
            <dd><?= t('Användaren anger namn och e-post och får ett mail med en länk där lösenordet väljs. Utan länken går kontot inte att använda.') ?></dd>
            <dt><?= t('Roll') ?></dt>
            <dd><?= t('Nya konton blir vanliga användare. Ändra roll under Användare.') ?></dd>
            <dt><?= t('Befintliga') ?></dt>
            <dd><?= t('Finns adressen redan, t.ex. från ett inkommet mail, får personen en länk för att välja lösenord i stället.') ?></dd>
        </dl>
    </div>
</div>

<?php if ($recent): ?>
    <div class="card table-wrap">
        <h3><?= t('Senaste lokala användarkonton') ?></h3>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Namn') ?></th>
                    <th><?= t('E-post') ?></th>
                    <th><?= t('Skapat') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recent as $row): ?>
                    <tr>
                        <td><?= h($row['name']) ?></td>
                        <td><?= h($row['email']) ?></td>
                        <td class="nowrap"><?= h(format_datetime($row['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php layout_footer(); ?>
