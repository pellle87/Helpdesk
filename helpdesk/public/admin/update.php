<?php
/**
 * Administration: uppdatering från GitHub och backuper.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

$admin       = Auth::requireAdmin();
$isContainer = Updater::isContainer();
$log         = $_SESSION['update_log'] ?? [];
$error       = '';

unset($_SESSION['update_log']);

/**
 * Spara en nedladdad/uppladdad fil i sessionen så att den kan installeras i nästa steg.
 */
function update_stage(string $file): void
{
    $info = Updater::inspect($file);

    if (!version_compare($info['version'], APP_VERSION, '>')) {
        @unlink($file);
        throw new RuntimeException('Filen innehåller version ' . $info['version'] . ', som inte är nyare än ' . APP_VERSION . '.');
    }

    $_SESSION['update_staged'] = [
        'file'    => $file,
        'version' => $info['version'],
    ];
}

// Efter en kontroll visas resultatet som meddelande högst upp, inte en gång till i rutan
$justChecked = !empty($_SESSION['update_just_checked']);
unset($_SESSION['update_just_checked']);

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {

            case 'check':
                $_SESSION['update_just_checked'] = true;
                $release = Updater::autoCheck(true);

                if ($release === null) {
                    $checkError = (string) DB::getSetting('update_error');

                    if ($checkError !== '') {
                        throw new RuntimeException($checkError);
                    }

                    flash('info', 'Det finns inga publicerade releaser på GitHub ännu.');
                    break;
                }

                flash('success', version_compare($release['version'], APP_VERSION, '>')
                    ? 'Version ' . $release['version'] . ' finns att hämta.'
                    : 'Du har senaste versionen (' . APP_VERSION . ').');
                break;

            case 'download':
                if ($isContainer) {
                    break;
                }

                $release = Updater::latestRelease();

                if ($release === null) {
                    throw new RuntimeException('Det finns inga publicerade releaser på GitHub ännu.');
                }

                if (!version_compare($release['version'], APP_VERSION, '>')) {
                    throw new RuntimeException('Du har redan senaste versionen.');
                }

                if ($release['url'] === '') {
                    throw new RuntimeException('Releasen saknar en zip-fil.');
                }

                update_stage(Updater::download($release['url']));
                break;

            case 'upload':
                if ($isContainer) {
                    break;
                }

                $upload = $_FILES['zip'] ?? null;

                if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Uppladdningen misslyckades. Kontrollera upload_max_filesize och post_max_size i php.ini.');
                }

                $target = Updater::tmpDir() . '/release-' . bin2hex(random_bytes(6)) . '.zip';

                if (!move_uploaded_file($upload['tmp_name'], $target)) {
                    throw new RuntimeException('Kunde inte spara den uppladdade filen.');
                }

                update_stage($target);
                break;

            case 'cancel':
                if (!empty($_SESSION['update_staged']['file'])) {
                    @unlink($_SESSION['update_staged']['file']);
                }
                unset($_SESSION['update_staged']);
                break;

            case 'install':
                $staged = $_SESSION['update_staged'] ?? null;

                if (!$staged || !is_file($staged['file'])) {
                    throw new RuntimeException('Ingen uppdatering är förberedd. Hämta eller ladda upp igen.');
                }

                unset($_SESSION['update_staged']);
                session_write_close();

                $result = Updater::install($staged['file']);

                session_start();
                $_SESSION['update_log'] = $result;
                flash('success', 'Uppdateringen är klar.');
                break;

            case 'backup':
                $file = Backup::create('manuell');
                flash('success', 'Backup skapad: ' . basename($file));
                break;

            case 'restore':
                if ($isContainer) {
                    break;
                }

                $file = Backup::path((string) ($_POST['name'] ?? ''));

                if (!$file) {
                    throw new RuntimeException('Backupen hittades inte.');
                }

                $restoreLog = [];
                Updater::setMaintenance(true);

                try {
                    Backup::restore($file, $restoreLog);
                } finally {
                    Updater::setMaintenance(false);
                }

                $_SESSION['update_log'] = $restoreLog;
                flash('success', 'Backupen är återställd.');
                break;

            case 'delete_backup':
                Backup::delete((string) ($_POST['name'] ?? ''));
                flash('success', 'Backupen är borttagen.');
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
        exit('Backupen hittades inte.');
    }

    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($file));
    header('Content-Disposition: attachment; filename="' . basename($file) . '"');
    readfile($file);
    exit;
}

$latest    = (string) DB::getSetting('update_latest');
$checkedAt = (int) DB::getSetting('update_checked_at');
$checkErr  = (string) DB::getSetting('update_error');
$notes     = (string) DB::getSetting('update_notes');
$hasNew    = $latest !== '' && version_compare($latest, APP_VERSION, '>');
$staged    = $_SESSION['update_staged'] ?? null;
$backups   = Backup::all();
$zipOk     = class_exists('ZipArchive');
$problems  = Updater::permissionProblems();
$canWrite  = !$problems;

layout_header('Uppdatering', 'admin');
admin_nav('update');
?>

<div class="page-head">
    <h1>Uppdatering</h1>
</div>

<?php if ($problems): ?>
    <div class="alert alert-error">
        <strong>Webbservern saknar skrivrätt</strong> till: <?= h(implode(', ', $problems)) ?>.
        Backup och uppdatering fungerar inte förrän det är rättat. Kör på servern:
        <pre class="log" style="margin-top: 8px;">sudo chown -R <?= h(Updater::phpUser()) ?>:<?= h(Updater::phpUser()) ?> <?= h(APP_ROOT) ?>

sudo chmod -R u+rwX <?= h(APP_ROOT) ?></pre>
    </div>
<?php endif; ?>

<?php if ($log): ?>
    <div class="card">
        <h3>Logg</h3>
        <pre class="log"><?= h(implode("\n", $log)) ?></pre>
    </div>
<?php endif; ?>

<div class="grid-2">
    <div class="card">
        <h3>Version</h3>

        <dl class="details">
            <dt>Installerad</dt>
            <dd><strong><?= APP_VERSION ?></strong></dd>
            <dt>Senaste på GitHub</dt>
            <dd>
                <?php if ($latest !== ''): ?>
                    <?= h($latest) ?>
                    <?php if ($hasNew): ?>
                        <span class="badge status-new">Ny version</span>
                    <?php endif; ?>
                <?php elseif (DB::getSetting('update_no_release') === '1'): ?>
                    <span class="muted">Inga releaser publicerade ännu</span>
                <?php else: ?>
                    <span class="muted">Inte kontrollerad ännu</span>
                <?php endif; ?>
            </dd>
            <dt>Kontrollerad</dt>
            <dd><?= $checkedAt ? h(date('Y-m-d H:i', $checkedAt)) : '-' ?></dd>
            <dt>Källa</dt>
            <dd><a href="https://github.com/<?= h(Updater::repo()) ?>/releases" target="_blank" rel="noopener">github.com/<?= h(Updater::repo()) ?></a></dd>
        </dl>

        <?php if ($checkErr !== '' && !$justChecked): ?>
            <div class="alert alert-error"><?= h($checkErr) ?></div>
        <?php endif; ?>

        <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="check">
            <button type="submit" class="btn">Sök efter uppdatering</button>
        </form>

        <p class="hint">Systemet kontrollerar själv två gånger per dygn och mailar administratörerna när en ny version finns.</p>
    </div>

    <div class="card">
        <?php if ($isContainer): ?>
            <h3>Docker</h3>
            <p>Helpdesk körs i en container. Uppdatera genom att hämta den nya imagen och starta om:</p>
            <pre class="log">docker compose pull
docker compose up -d</pre>
            <p class="muted small">Databasen migreras automatiskt när containern startar. Data och inställningar ligger kvar i volymerna.</p>
        <?php elseif ($staged): ?>
            <h3>Redo att installera <?= h($staged['version']) ?></h3>
            <p>Innan filerna ersätts tas en backup av filer och databas. Under installationen visas en underhållssida för användarna.</p>

            <div class="button-row">
                <form method="post" class="confirm" data-confirm="Installera version <?= h($staged['version']) ?> nu?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="install">
                    <button type="submit" class="btn btn-primary">Installera <?= h($staged['version']) ?></button>
                </form>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel">
                    <button type="submit" class="btn">Avbryt</button>
                </form>
            </div>
        <?php else: ?>
            <h3>Installera</h3>

            <?php if (!$zipOk): ?>
                <div class="alert alert-error">PHP-tillägget zip saknas. Installera php-zip för att kunna uppdatera härifrån.</div>
            <?php endif; ?>

            <?php if ($hasNew): ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="download">
                    <button type="submit" class="btn btn-primary" <?= $zipOk && $canWrite ? '' : 'disabled' ?>>Hämta version <?= h($latest) ?></button>
                </form>
            <?php else: ?>
                <p class="muted">Det finns ingen ny version att hämta just nu.</p>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data" class="form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="upload">
                <label for="zip">Eller ladda upp en release-zip (Helpdesk_x.xx.zip)</label>
                <div class="inline-form">
                    <input type="file" id="zip" name="zip" accept=".zip" required>
                    <button type="submit" class="btn" <?= $zipOk && $canWrite ? '' : 'disabled' ?>>Ladda upp</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($hasNew && $notes !== ''): ?>
    <div class="card">
        <h3>Nyheter i <?= h($latest) ?></h3>
        <pre class="log"><?= h($notes) ?></pre>
    </div>
<?php endif; ?>

<div class="card table-wrap">
    <div class="page-head" style="padding: 16px 16px 0; margin-bottom: 8px;">
        <h3>Backuper</h3>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="backup">
            <button type="submit" class="btn btn-small" <?= $zipOk && $canWrite ? '' : 'disabled' ?>>Ta backup nu</button>
        </form>
    </div>

    <?php if (!$backups): ?>
        <p class="muted" style="padding: 0 16px 16px;">Inga backuper ännu.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Fil</th>
                    <th>Skapad</th>
                    <th class="num">Storlek</th>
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
                                <a class="btn btn-small" href="<?= h(url('admin/update.php', ['download' => $backup['name']])) ?>">Ladda ner</a>

                                <?php if (!$isContainer): ?>
                                    <form method="post" class="confirm" data-confirm="Återställ filer och databas från denna backup? Allt som hänt efter backupen försvinner.">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="restore">
                                        <input type="hidden" name="name" value="<?= h($backup['name']) ?>">
                                        <button type="submit" class="btn btn-small">Återställ</button>
                                    </form>
                                <?php endif; ?>

                                <form method="post" class="confirm" data-confirm="Ta bort backupen?">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_backup">
                                    <input type="hidden" name="name" value="<?= h($backup['name']) ?>">
                                    <button type="submit" class="btn btn-small btn-danger">Ta bort</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="hint" style="padding: 0 16px 16px;">De fem senaste backuperna sparas. Bilagor ingår inte, säkerhetskopiera storage/attachments separat.</p>
    <?php endif; ?>
</div>

<?php layout_footer(); ?>
