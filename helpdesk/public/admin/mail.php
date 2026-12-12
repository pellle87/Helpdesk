<?php
/**
 * Administration: e-post. Hämtning från M365-brevlåda och utskick av notiser.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

$admin   = Auth::requireAdmin();
$results = [];

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? '';

    // "Spara och skicka testmail" / "Spara och hämta mail" sparar först och
    // kör testet efter omladdningen, så att de nya inställningarna gäller.
    $followUp = [
        'save_test_mail'  => 'test_mail',
        'save_fetch_mail' => 'fetch_mail',
    ][$action] ?? null;

    if ($action === 'save' || $followUp !== null) {
        $mailbox = mb_strtolower(trim((string) ($_POST['mailbox'] ?? '')));
        $from    = mb_strtolower(trim((string) ($_POST['from_email'] ?? '')));
        $driver  = (string) ($_POST['driver'] ?? 'graph');
        $enc     = (string) ($_POST['smtp_encryption'] ?? 'tls');
        $errors  = [];

        if ($mailbox !== '' && !filter_var($mailbox, FILTER_VALIDATE_EMAIL)) {
            $errors[] = t('Brevlådan ska vara en e-postadress.');
        }

        if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $errors[] = t('Avsändaren ska vara en e-postadress.');
        }

        if (!empty($_POST['fetch_enabled']) && $mailbox === '') {
            $errors[] = t('Ange vilken brevlåda som ska läsas.');
        }

        if (!in_array($driver, ['graph', 'smtp', 'none'], true)) {
            $driver = 'graph';
        }

        if (!in_array($enc, ['tls', 'ssl', ''], true)) {
            $enc = 'tls';
        }

        if ($errors) {
            foreach ($errors as $error) {
                flash('error', $error);
            }
            redirect('admin/mail.php');
        }

        AppSettings::save([
            'mail_fetch.enabled'              => !empty($_POST['fetch_enabled']),
            'mail_fetch.mailbox'              => $mailbox,
            'mail_fetch.processed_folder'     => trim((string) ($_POST['processed_folder'] ?? '')),
            'mail_fetch.create_unknown_users' => !empty($_POST['create_unknown_users']),
            'mail_fetch.batch_size'           => max(1, min(100, (int) ($_POST['batch_size'] ?? 25))),
            'mail.driver'                     => $driver,
            'mail.from_email'                 => $from,
            'mail.from_name'                  => trim((string) ($_POST['from_name'] ?? '')),
            'mail.send_on_request'            => !empty($_POST['send_on_request']),
            'mail.smtp.host'                  => trim((string) ($_POST['smtp_host'] ?? '')),
            'mail.smtp.port'                  => (int) ($_POST['smtp_port'] ?? 587),
            'mail.smtp.encryption'            => $enc,
            'mail.smtp.username'              => trim((string) ($_POST['smtp_username'] ?? '')),
            'mail.smtp.password'              => (string) ($_POST['smtp_password'] ?? ''),
        ]);

        // Vid test visas bara testets resultat, inte att inställningarna sparades
        if ($followUp !== null) {
            $_SESSION['mail_follow_up'] = $followUp;
        } else {
            flash('success', t('E-postinställningarna är sparade. Lösenord lagras krypterade.'));
        }

        redirect('admin/mail.php');
    }
}

// Test som ska köras efter att inställningarna sparats
$runTest = null;

if (!is_post() && isset($_SESSION['mail_follow_up'])) {
    $runTest = $_SESSION['mail_follow_up'];
    unset($_SESSION['mail_follow_up']);
}

if ($runTest !== null) {
    $action = $runTest;

    try {
        if ($action === 'test_mail') {
            Mailer::send(
                $admin['email'],
                $admin['name'],
                t('Testmail från ') . config('app.name'),
                '<p>Det här är ett testmail från helpdesken. Utskicket fungerar.</p>'
            );
            $results[] = ['success', t('Testmail skickat till ') . $admin['email'] . '.'];
        }

        if ($action === 'fetch_mail') {
            foreach ((new MailFetcher())->run() as $line) {
                $results[] = ['info', $line];
            }
        }
    } catch (Throwable $e) {
        $results[] = ['error', mb_substr($e->getMessage(), 0, 500)];
    }
}

$driver   = (string) config('mail.driver', 'graph');
$smtpEnc  = (string) config('mail.smtp.encryption', 'tls');
$m365Set  = (string) config('m365.tenant_id') !== '' && (string) config('m365.client_id') !== '';

layout_header(t('E-post'), 'admin');
admin_nav('mail');
?>

<div class="page-head">
    <h1><?= t('E-post') ?></h1>
</div>

<?php foreach ($results as [$type, $message]): ?>
    <div class="alert alert-<?= h($type) ?>"><?= h($message) ?></div>
<?php endforeach; ?>

<?php if (!Modules::enabled('m365')): ?>
    <div class="alert <?= $driver === 'graph' ? 'alert-error' : 'alert-info' ?>">
        <?= $driver === 'graph'
            ? t('Microsoft 365 är avaktiverat, så inga mail skickas via Graph. Välj SMTP nedan eller aktivera modulen under Administration → Moduler.')
            : t('Microsoft 365 är avaktiverat. Mailhämtning och utskick via Graph fungerar inte.') ?>
    </div>
<?php elseif (!$m365Set): ?>
    <div class="alert alert-info">
        <?= t('Mailhämtning och utskick via Graph använder app-registreringen under') ?>
        <a href="<?= h(url('admin/m365.php')) ?>"><?= t('Microsoft 365') ?></a><?= t('. Fyll i den först.') ?>
    </div>
<?php endif; ?>

<?php if (AppSettings::fromConfigFile('mail.smtp.password')): ?>
    <div class="alert alert-error">
        <?= t('SMTP-lösenordet ligger i klartext i config.php. Fyll i det nedan och spara, så lagras det krypterat.
        Ta sedan bort värdet ur config.php.') ?>
    </div>
<?php endif; ?>

<form method="post" class="form" id="mail-settings">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <!-- Enter i ett fält ska spara, inte köra ett test -->
    <button type="submit" name="action" value="save" class="default-submit" tabindex="-1" aria-hidden="true"><?= t('Spara') ?></button>

    <div class="grid-2">
        <div class="card">
            <h3><?= t('Hämta mail till ärenden') ?></h3>

            <label class="checkbox">
                <input type="checkbox" name="fetch_enabled" value="1" <?= config('mail_fetch.enabled') ? 'checked' : '' ?>>
                <?= t('Hämta nya mail och gör dem till ärenden') ?>
            </label>

            <label for="mailbox"><?= t('Brevlåda') ?></label>
            <input type="email" id="mailbox" name="mailbox" value="<?= h((string) config('mail_fetch.mailbox')) ?>" placeholder="support@example.se">

            <label for="processed_folder"><?= t('Flytta hanterade mail till mappen') ?></label>
            <input type="text" id="processed_folder" name="processed_folder" value="<?= h((string) config('mail_fetch.processed_folder')) ?>" placeholder="<?= t('Lämna tomt för att bara markera som lästa') ?>">

            <label class="checkbox">
                <input type="checkbox" name="create_unknown_users" value="1" <?= config('mail_fetch.create_unknown_users', true) ? 'checked' : '' ?>>
                <?= t('Skapa användare automatiskt för okända avsändare') ?>
            </label>

            <label for="batch_size"><?= t('Max antal mail per hämtning') ?></label>
            <input type="number" id="batch_size" name="batch_size" min="1" max="100" value="<?= (int) config('mail_fetch.batch_size', 25) ?>" class="input-small">

            <p class="hint"><?= t('Kräver programbehörigheten') ?> <code>Mail.ReadWrite</code><?= t('. Hämtningen sker varje minut via cron eller worker-containern.') ?></p>

            <div class="card-actions">
                <button type="submit" name="action" value="save_fetch_mail" class="btn btn-small"><?= t('Spara och hämta mail nu') ?></button>
            </div>
        </div>

        <div class="card">
            <h3><?= t('Skicka notiser') ?></h3>

            <label for="driver"><?= t('Skicka via') ?></label>
            <select id="driver" name="driver">
                <option value="graph" <?= $driver === 'graph' ? 'selected' : '' ?>><?= t('Microsoft Graph (rekommenderas)') ?></option>
                <option value="smtp"  <?= $driver === 'smtp' ? 'selected' : '' ?>><?= t('SMTP') ?></option>
                <option value="none"  <?= $driver === 'none' ? 'selected' : '' ?>><?= t('Skicka inga mail') ?></option>
            </select>

            <div class="row">
                <div>
                    <label for="from_email"><?= t('Avsändare') ?></label>
                    <input type="email" id="from_email" name="from_email" value="<?= h((string) config('mail.from_email')) ?>" placeholder="support@example.se">
                </div>
                <div>
                    <label for="from_name"><?= t('Avsändarnamn') ?></label>
                    <input type="text" id="from_name" name="from_name" value="<?= h((string) config('mail.from_name', 'Helpdesk')) ?>">
                </div>
            </div>

            <p class="hint driver-hint" data-driver="graph"><?= t('Kräver programbehörigheten') ?> <code>Mail.Send</code>.</p>

            <label class="checkbox">
                <input type="checkbox" name="send_on_request" value="1" <?= config('mail.send_on_request', true) ? 'checked' : '' ?>>
                <?= t('Skicka direkt (annars skickas mailen av cron/worker inom en minut)') ?>
            </label>

            <div class="card-actions">
                <button type="submit" name="action" value="save_test_mail" class="btn btn-small">
                    <?= t('Spara och skicka testmail till') ?> <?= h($admin['email']) ?>
                </button>
            </div>
        </div>
    </div>

        <div class="card smtp-card">
            <h3><?= t('SMTP-server') ?></h3>
            <p class="muted small smtp-note">
                <?= t('Används när "Skicka via" är') ?> <strong><?= t('SMTP') ?></strong><?= t(', t.ex. för en egen mailserver eller smtp.office365.com.') ?>
            </p>

            <div class="row">
                <div>
                    <label for="smtp_host"><?= t('Server') ?></label>
                    <input type="text" id="smtp_host" name="smtp_host" value="<?= h((string) config('mail.smtp.host')) ?>" placeholder="smtp.example.se">
                </div>
                <div class="row" style="gap: 8px;">
                    <div>
                        <label for="smtp_port"><?= t('Port') ?></label>
                        <input type="number" id="smtp_port" name="smtp_port" value="<?= (int) config('mail.smtp.port', 587) ?>">
                    </div>
                    <div>
                        <label for="smtp_encryption"><?= t('Kryptering') ?></label>
                        <select id="smtp_encryption" name="smtp_encryption">
                            <option value="tls" <?= $smtpEnc === 'tls' ? 'selected' : '' ?>><?= t('STARTTLS (587)') ?></option>
                            <option value="ssl" <?= $smtpEnc === 'ssl' ? 'selected' : '' ?>><?= t('SSL (465)') ?></option>
                            <option value=""    <?= $smtpEnc === '' ? 'selected' : '' ?>><?= t('Ingen (25)') ?></option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="row">
                <div>
                    <label for="smtp_username"><?= t('Användarnamn') ?></label>
                    <input type="text" id="smtp_username" name="smtp_username" value="<?= h((string) config('mail.smtp.username')) ?>" autocomplete="off" placeholder="<?= t('Lämna tomt om servern inte kräver inloggning') ?>">
                </div>
                <div>
                    <label for="smtp_password"><?= t('Lösenord') ?></label>
                    <input type="password" id="smtp_password" name="smtp_password" autocomplete="new-password"
                           placeholder="<?= AppSettings::secretIsSet('mail.smtp.password') ? t('•••••••• sparat, lämna tomt för att behålla') : '' ?>">
                </div>
            </div>
            <p class="hint"><?= t('Lösenordet lagras krypterat och visas aldrig igen.') ?></p>
        </div>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
    </div>
</form>

<?php layout_footer(); ?>
