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
        flash('error', 'Ogiltiga domäner: ' . implode(', ', $invalid) . '. Skriv t.ex. example.se eller *.example.se.');
        redirect('admin/registration.php');
    }

    if ($enabled && !$domains) {
        flash('error', 'Ange minst en domän för att kunna slå på registrering.');
        redirect('admin/registration.php');
    }

    DB::setSetting('registration_enabled', $enabled ? '1' : '0');
    DB::setSetting('registration_domains', implode("\n", $domains));

    flash('success', 'Inställningarna är sparade.');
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

layout_header('Registrering', 'admin');
admin_nav('registration');
?>

<div class="page-head">
    <div>
        <h1>Registrering</h1>
        <p class="muted">Låt användare skapa konto själva med sin e-postadress, utan Microsoft 365.</p>
    </div>
</div>

<?php if (!$localOn): ?>
    <div class="alert alert-error">
        Lokal inloggning är avstängd (<code>auth.local_enabled</code> i config.php), så registrering fungerar inte.
    </div>
<?php endif; ?>

<div class="grid-2">
    <form method="post" class="card form">
        <?= csrf_field() ?>

        <h3>Självregistrering</h3>

        <label class="checkbox">
            <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
            Tillåt att användare skapar konto själva
        </label>

        <label for="domains">Tillåtna domäner</label>
        <textarea id="domains" name="domains" rows="5" placeholder="example.se&#10;*.example.se"><?= h(implode("\n", $domains)) ?></textarea>
        <p class="hint">
            En domän per rad. <code>example.se</code> tillåter bara adresser som slutar på @example.se.
            <code>*.example.se</code> tillåter även underdomäner, t.ex. @kontor.example.se.
        </p>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Spara</button>
        </div>
    </form>

    <div class="card">
        <h3>Så fungerar det</h3>
        <dl class="details">
            <dt>Länk</dt>
            <dd>
                <?php if (Registration::enabled()): ?>
                    <a href="<?= h(url('register.php')) ?>" target="_blank"><?= h(url('register.php')) ?></a>
                    <span class="muted small">(visas även på inloggningssidan)</span>
                <?php else: ?>
                    <span class="muted">Avstängt</span>
                <?php endif; ?>
            </dd>
            <dt>Aktivering</dt>
            <dd>Användaren anger namn och e-post och får ett mail med en länk där lösenordet väljs. Utan länken går kontot inte att använda.</dd>
            <dt>Roll</dt>
            <dd>Nya konton blir vanliga användare. Ändra roll under Användare.</dd>
            <dt>Befintliga</dt>
            <dd>Finns adressen redan, t.ex. från ett inkommet mail, får personen en länk för att välja lösenord i stället.</dd>
        </dl>
    </div>
</div>

<?php if ($recent): ?>
    <div class="card table-wrap">
        <h3>Senaste lokala användarkonton</h3>
        <table class="table">
            <thead>
                <tr>
                    <th>Namn</th>
                    <th>E-post</th>
                    <th>Skapat</th>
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
