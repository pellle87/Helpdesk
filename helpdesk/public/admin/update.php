<?php
/**
 * Administration: uppdatering från GitHub och backuper.
 *
 * Flöde: "Sök efter uppdatering" -> finns en ny version visas "Uppdatera till x.xx"
 * -> ett klick hämtar, tar backup, installerar och migrerar databasen.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

$admin       = Auth::requireAdmin();
$isContainer = Updater::isContainer();
$log         = $_SESSION['update_log'] ?? [];

unset($_SESSION['update_log']);

/**
 * Installera en zip-fil och spara loggen till nästa sidvisning.
 */
function update_run(string $file): void
{
    session_write_close();

    try {
        $result = Updater::install($file);
        $ok     = true;
    } catch (Throwable $e) {
        $result = [$e->getMessage()];
        $ok     = false;
    }

    session_start();
    $_SESSION['update_log'] = $result;

    if ($ok) {
        flash('success', t('Uppdateringen är klar.'));
    } else {
        flash('error', t('Uppdateringen misslyckades. Se loggen nedan.'));
    }
}

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {

            case 'integrity':
                $result = Integrity::check();
                flash($result['status'] === 'ok' ? 'success' : ($result['status'] === 'no_manifest' ? 'info' : 'error'), Integrity::summary($result));
                redirect('admin/update.php#integrity');
                break;

            case 'check':
                $release = Updater::autoCheck(true);

                if ($release === null) {
                    $checkError = (string) DB::getSetting('update_error');

                    if ($checkError !== '') {
                        throw new RuntimeException($checkError);
                    }

                    flash('info', t('Det finns inga publicerade releaser på GitHub ännu.'));
                } elseif (!version_compare($release['version'], APP_VERSION, '>')) {
                    flash('success', t('Du har senaste versionen (') . APP_VERSION . ').');
                }
                break;

            // Hämta, ta backup och installera i ett steg
            case 'update':
                if ($isContainer) {
                    break;
                }

                $release = Updater::latestRelease();

                if ($release === null || !version_compare($release['version'], APP_VERSION, '>')) {
                    throw new RuntimeException(t('Det finns ingen nyare version att installera.'));
                }

                if ($release['url'] === '') {
                    throw new RuntimeException(t('Releasen saknar en zip-fil.'));
                }

                // Releasen måste vara signerad (Ed25519 + ML-DSA-65) innan den installeras
                $file      = Updater::download($release['url']);
                $signature = Updater::verifyDownload($release, $file);

                update_run($file);
                array_unshift($_SESSION['update_log'], '🔏 ' . t('Signerad av Helpdesk-projektet') . ': ' . implode(' · ', $signature));
                break;

            // Installera från en uppladdad zip i ett steg
            case 'upload':
                if ($isContainer) {
                    break;
                }

                $upload = $_FILES['zip'] ?? null;

                if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException(t('Uppladdningen misslyckades. Kontrollera upload_max_filesize och post_max_size i php.ini.'));
                }

                $target = Updater::tmpDir() . '/release-' . bin2hex(random_bytes(6)) . '.zip';

                if (!move_uploaded_file($upload['tmp_name'], $target)) {
                    throw new RuntimeException(t('Kunde inte spara den uppladdade filen.'));
                }

                update_run($target);
                break;

            case 'backup_settings':
                DB::setSetting('backup_keep', (string) max(1, min(50, (int) ($_POST['keep'] ?? 5))));
                DB::setSetting('backup_attachments', !empty($_POST['attachments']) ? '1' : '0');

                $backupDir = rtrim(trim((string) ($_POST['backup_dir'] ?? '')), '/\\');

                if ($backupDir !== Backup::customDir()) {
                    $problem = $backupDir === '' ? null : Backup::validateDir($backupDir);

                    if ($problem !== null) {
                        flash('error', $problem);
                        break;
                    }

                    DB::setSetting('backup_dir', $backupDir);
                }

                flash('success', t('Backupinställningarna är sparade.'));
                break;

            case 'backup':
                $file = Backup::create('manuell');
                flash('success', t('Backup skapad: ') . basename($file));
                break;

            case 'restore':
                if ($isContainer) {
                    break;
                }

                $file = Backup::path((string) ($_POST['name'] ?? ''));

                if (!$file) {
                    throw new RuntimeException(t('Backupen hittades inte.'));
                }

                $restoreLog = [];
                Updater::setMaintenance(true);

                try {
                    Backup::restore($file, $restoreLog);
                } finally {
                    Updater::setMaintenance(false);
                }

                $_SESSION['update_log'] = $restoreLog;
                flash('success', t('Backupen är återställd.'));
                break;

            case 'delete_backup':
                Backup::delete((string) ($_POST['name'] ?? ''));
                flash('success', t('Backupen är borttagen.'));
                break;
        }
    } catch (Throwable $e) {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        flash('error', $e->getMessage());
    }

    redirect('admin/update.php');
}

// Ladda ner en backup
if (isset($_GET['download'])) {
    $file = Backup::path((string) $_GET['download']);

    if (!$file) {
        http_response_code(404);
        exit(t('Backupen hittades inte.'));
    }

    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($file));
    header('Content-Disposition: attachment; filename="' . basename($file) . '"');
    readfile($file);
    exit;
}

$latest    = (string) DB::getSetting('update_latest');
$checkedAt = (int) DB::getSetting('update_checked_at');
$notes     = (string) DB::getSetting('update_notes');
$noRelease = DB::getSetting('update_no_release') === '1';
$hasNew    = $latest !== '' && version_compare($latest, APP_VERSION, '>');
$backups   = Backup::all();
$zipOk     = class_exists('ZipArchive');
$problems  = Updater::permissionProblems();
$canUpdate = $zipOk && !$problems && !$isContainer;

layout_header(t('Uppdatering'), 'admin');
admin_nav('update');
?>

<div class="page-head">
    <h1><?= t('Uppdatering') ?></h1>
</div>

<?php if ($problems): ?>
    <div class="alert alert-error">
        <strong><?= t('Webbservern saknar skrivrätt') ?></strong> <?= t('till:') ?> <?= h(implode(', ', $problems)) ?><?= t('.
        Backup och uppdatering fungerar inte förrän det är rättat. Kör på servern:') ?>
        <pre class="log" style="margin-top: 8px;">sudo chown -R <?= h(Updater::phpUser()) ?>:<?= h(Updater::phpUser()) ?> <?= h(APP_ROOT) ?>

sudo chmod -R u+rwX <?= h(APP_ROOT) ?></pre>
    </div>
<?php endif; ?>

<?php if (!$zipOk): ?>
    <div class="alert alert-error"><?= t('PHP-tillägget zip saknas. Installera php-zip för att kunna uppdatera härifrån.') ?></div>
<?php endif; ?>

<div class="card update-card">
    <div class="update-status">
        <div>
            <div class="muted small"><?= t('Installerad version') ?></div>
            <div class="update-version"><?= APP_VERSION ?></div>
        </div>

        <div class="update-state">
            <?php if ($hasNew): ?>
                <span class="badge status-new"><?= t('Version {version} finns', ['version' => h($latest)]) ?></span>
            <?php elseif ($noRelease): ?>
                <span class="muted"><?= t('Inga releaser publicerade ännu') ?></span>
            <?php elseif ($latest !== ''): ?>
                <span class="badge status-resolved"><?= t('Senaste versionen') ?></span>
            <?php endif; ?>

            <div class="muted small">
                <?= $checkedAt ? t('Kontrollerad ') . h(time_ago(date('Y-m-d H:i:s', $checkedAt))) : t('Inte kontrollerad ännu') ?>
                &middot;
                <a href="https://github.com/<?= h(Updater::repo()) ?>/releases" target="_blank" rel="noopener"><?= t('Releaser på GitHub') ?></a>
            </div>
        </div>

        <div class="update-actions">
            <?php if ($hasNew && !$isContainer): ?>
                <form method="post" class="confirm update-form"
                      data-confirm="Uppdatera till <?= h($latest) ?>? En backup tas först och sidan visar underhåll en kort stund.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update">
                    <button type="submit" class="btn btn-primary" <?= $canUpdate ? '' : 'disabled' ?>>
                        <?= t('Uppdatera till') ?> <?= h($latest) ?>
                    </button>
                </form>
            <?php else: ?>
                <form method="post" class="update-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="check">
                    <button type="submit" class="btn"><?= t('Sök efter uppdatering') ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($isContainer): ?>
        <div class="alert alert-info container-hint">
            <strong><?= t('Helpdesk körs i en container') ?></strong><?= t(', så uppdatering inifrån programmet är avstängd.
            Uppdatera genom att hämta en ny image:') ?>
            <pre class="log">docker compose pull
docker compose up -d</pre>
            <?= t('Databasen migreras automatiskt när containern startar. Här kan du fortfarande se om det finns en ny version
            och ta backuper.') ?>
        </div>
    <?php endif; ?>

    <?php if ($hasNew && $notes !== ''): ?>
        <div class="update-notes">
            <strong><?= t('Nyheter i') ?> <?= h($latest) ?></strong>
            <pre class="log"><?= h($notes) ?></pre>
        </div>
    <?php endif; ?>

    <div id="update-progress" class="alert alert-info" hidden style="margin: 16px 0 0;">
        <?= t('Uppdaterar: hämtar, tar backup och installerar. Det kan ta en minut, stäng inte sidan.') ?>
    </div>

    <?php if ($log): ?>
        <div class="update-notes">
            <strong><?= t('Logg') ?></strong>
            <pre class="log"><?= h(implode("\n", $log)) ?></pre>
        </div>
    <?php endif; ?>

    <?php if (!$isContainer): ?>
        <details class="update-upload">
            <summary><?= t('Installera från en zip-fil i stället') ?></summary>

            <form method="post" enctype="multipart/form-data" class="inline-form update-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="upload">
                <input type="file" name="zip" accept=".zip" required>
                <button type="submit" class="btn" <?= $canUpdate ? '' : 'disabled' ?>><?= t('Ladda upp och installera') ?></button>
            </form>
            <p class="hint"><?= t('Använd en Helpdesk_x.xx.zip från GitHub. En backup tas innan filerna ersätts.') ?></p>
        </details>
    <?php endif; ?>

</div>

<?php $integrity = Integrity::last(); ?>
<div class="card integrity-card" id="integrity">
    <div class="integrity-head">
        <h3><?= t('Integritetskontroll') ?></h3>

        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="integrity">
            <button type="submit" class="btn btn-small"><?= t('Kontrollera nu') ?></button>
        </form>
    </div>

    <p class="hint"><?= t('Programfilerna jämförs med releasens signerade fillista (Ed25519 och ML-DSA-65). Ändrade, saknade och extra filer pekas ut. Kontrollen körs varje dygn och efter varje uppdatering, och administratörerna får mejl när den hittar något nytt. Den är en varningslampa, inte ett skydd: den upptäcker ändringar men stoppar inte någon som redan kan skriva i programmappen.') ?></p>

    <?php if ($integrity === null): ?>
        <p class="muted"><?= t('Kontrollen har inte körts ännu.') ?></p>
    <?php else: ?>
        <?php
        $integrityClass = match ($integrity['status']) {
            'ok'          => 'alert-success',
            'no_manifest' => 'alert-info',
            default       => 'alert-error',
        };
        ?>
        <div class="alert <?= $integrityClass ?>">
            <?= h(Integrity::summary($integrity)) ?>
            <div class="muted small">
                <?= t('Kontrollerad') ?> <?= h(format_datetime($integrity['checked_at'])) ?>
                <?php if (!empty($integrity['signature'])): ?>
                    &middot; <?= h(implode(', ', $integrity['signature'])) ?>
                <?php endif; ?>
            </div>
        </div>

        <?php
        $integrityLists = [
            'modified' => t('Ändrade filer'),
            'missing'  => t('Saknade filer'),
            'extra'    => t('Extra filer (finns inte i releasen)'),
        ];
        ?>
        <?php foreach ($integrityLists as $key => $title): ?>
            <?php if (!empty($integrity[$key])): ?>
                <details class="integrity-list" open>
                    <summary><strong><?= h($title) ?></strong> (<?= (int) ($integrity[$key . '_count'] ?? count($integrity[$key])) ?>)</summary>
                    <pre class="log"><?= h(implode("\n", $integrity[$key])) ?><?= ($integrity[$key . '_count'] ?? 0) > count($integrity[$key]) ? "\n…" : '' ?></pre>
                </details>
            <?php endif; ?>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<div class="card table-wrap">
    <div class="card-head">
        <h3><?= t('Backuper') ?></h3>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="backup">
            <button type="submit" class="btn btn-small" <?= $zipOk && !$problems ? '' : 'disabled' ?>><?= t('Ta backup nu') ?></button>
        </form>
    </div>

    <?php if (!$backups): ?>
        <p class="muted" style="padding: 0 16px 16px;"><?= t('Inga backuper ännu.') ?></p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Fil') ?></th>
                    <th><?= t('Skapad') ?></th>
                    <th class="num"><?= t('Storlek') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($backups as $backup): ?>
                    <tr>
                        <td class="small"><?= h($backup['name']) ?></td>
                        <td class="nowrap"><?= h(date('Y-m-d H:i', $backup['created'])) ?></td>
                        <td class="num"><?= h(format_bytes((int) $backup['size'])) ?></td>
                        <td class="right">
                            <div class="button-row" style="justify-content: flex-end; margin: 0;">
                                <a class="btn btn-small" href="<?= h(url('admin/update.php', ['download' => $backup['name']])) ?>"><?= t('Ladda ner') ?></a>

                                <?php if (!$isContainer): ?>
                                    <form method="post" class="confirm" data-confirm="<?= t('Återställ filer och databas från denna backup? Allt som hänt efter backupen försvinner.') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="restore">
                                        <input type="hidden" name="name" value="<?= h($backup['name']) ?>">
                                        <button type="submit" class="btn btn-small"><?= t('Återställ') ?></button>
                                    </form>
                                <?php endif; ?>

                                <form method="post" class="confirm" data-confirm="<?= t('Ta bort backupen?') ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_backup">
                                    <input type="hidden" name="name" value="<?= h($backup['name']) ?>">
                                    <button type="submit" class="btn btn-small btn-danger"><?= t('Ta bort') ?></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php $badBackupDir = Backup::customDirProblem(); ?>
    <?php if ($badBackupDir !== null): ?>
        <div class="alert alert-error backup-dir-alert">
            <?= h(t('Backupmappen {dir} kan inte skrivas av webbservern. Backuperna sparas i standardmappen tills den fungerar.', ['dir' => $badBackupDir])) ?>
        </div>
    <?php endif; ?>

    <form method="post" class="backup-settings">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="backup_settings">

        <label for="keep"><?= t('Spara de senaste') ?></label>
        <input type="number" id="keep" name="keep" min="1" max="50" value="<?= Backup::keep() ?>" class="input-small">
        <span><?= t('backuperna') ?></span>

        <label class="checkbox">
            <input type="checkbox" name="attachments" value="1" <?= Backup::includeAttachments() ? 'checked' : '' ?>>
            <?= t('Ta med bilagor') ?>
        </label>

        <div class="backup-dir">
            <label for="backup_dir"><?= t('Backupmapp') ?></label>
            <input type="text" id="backup_dir" name="backup_dir" maxlength="240"
                   value="<?= h(Backup::customDir()) ?>" placeholder="<?= h(Backup::defaultDir()) ?>">
            <button type="submit" class="btn btn-small"><?= t('Spara') ?></button>
        </div>
    </form>
</div>

<div class="card crypto-card">
    <h3><?= t('Kryptering') ?></h3>
    <ul class="crypto-list">
        <li>
            <?= t('Signerade uppdateringar') ?>:
            Ed25519 <?= ReleaseSignature::canVerifyEd25519() ? '<span class="ok">✔</span>' : '<span class="bad">✖</span>' ?>
            &middot; ML-DSA-65 (<?= t('post-kvant') ?>)
            <?php if (ReleaseSignature::canVerifyMlDsa()): ?>
                <span class="ok">✔</span>
            <?php else: ?>
                <span class="bad" title="openssl <?= h(ReleaseSignature::cliVersion() ?: '-') ?>">✖</span>
            <?php endif; ?>
        </li>
        <li>
            <?= t('Utgående HTTPS (GitHub, Microsoft 365, mail m.m.)') ?>:
            <?= h(ReleaseSignature::tlsLibrary() ?: '-') ?>
            <?php if (ReleaseSignature::postQuantumTls()): ?>
                &ndash; <span class="ok"><?= t('kvantsäker nyckelutväxling (X25519MLKEM768) när mottagaren stöder det') ?></span>
            <?php endif; ?>
        </li>
    </ul>
</div>

<?php layout_footer(); ?>
