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
        'save_test_fetch' => 'test_fetch',
    ][$action] ?? null;

    if ($action === 'save' || $followUp !== null) {
        $mailbox = mb_strtolower(trim((string) ($_POST['mailbox'] ?? '')));
        $from    = mb_strtolower(trim((string) ($_POST['from_email'] ?? '')));
        $driver  = (string) ($_POST['driver'] ?? 'none');
        $enc     = (string) ($_POST['smtp_encryption'] ?? 'tls');
        $method  = (string) ($_POST['fetch_method'] ?? 'imap');
        $fetchEnc = (string) ($_POST['fetch_encryption'] ?? 'ssl');
        $fetchHost = mb_strtolower(trim((string) ($_POST['fetch_host'] ?? '')));
        $fetchUser = trim((string) ($_POST['fetch_username'] ?? ''));
        $errors  = [];

        if (!in_array($method, MailSources::METHODS, true)) {
            $method = 'imap';
        }

        // Microsoft 365 går bara att välja när modulen är aktiverad och konfigurerad
        if ($method === 'graph' && !MailSources::graphAvailable()) {
            $errors[] = t('Microsoft 365 kan bara väljas när modulen är aktiverad och app-registreringen är ifylld.');
        }

        if ($driver === 'graph' && !MailSources::graphAvailable()) {
            $errors[] = t('Microsoft 365 kan bara väljas när modulen är aktiverad och app-registreringen är ifylld.');
        }

        if (!in_array($fetchEnc, ['ssl', 'tls', ''], true)) {
            $fetchEnc = 'ssl';
        }

        if ($fetchHost !== '' && !preg_match('/^[a-z0-9.-]{1,253}$/', $fetchHost)) {
            $errors[] = t('Ogiltig serveradress.');
        }

        if (!empty($_POST['fetch_enabled']) && $method !== 'graph' && ($fetchHost === '' || $fetchUser === '')) {
            $errors[] = t('Fyll i server och användarnamn för att hämta mail.');
        }

        if ($mailbox !== '' && !filter_var($mailbox, FILTER_VALIDATE_EMAIL)) {
            $errors[] = t('Brevlådan ska vara en e-postadress.');
        }

        if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $errors[] = t('Avsändaren ska vara en e-postadress.');
        }

        if (!empty($_POST['fetch_enabled']) && $method === 'graph' && $mailbox === '') {
            $errors[] = t('Ange vilken brevlåda som ska läsas.');
        }

        if (!in_array($driver, ['graph', 'smtp', 'none'], true)) {
            $driver = 'none';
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
            'mail_fetch.method'               => $method,
            'mail_fetch.interval'             => in_array((int) ($_POST['fetch_interval'] ?? 1), MailSources::INTERVALS, true) ? (int) $_POST['fetch_interval'] : 1,
            'mail_fetch.push'                 => !empty($_POST['fetch_push']),
            'mail_fetch.host'                 => $fetchHost,
            'mail_fetch.port'                 => max(1, min(65535, (int) ($_POST['fetch_port'] ?? 993))),
            'mail_fetch.encryption'           => $fetchEnc,
            'mail_fetch.username'             => $fetchUser,
            'mail_fetch.password'             => (string) ($_POST['fetch_password'] ?? ''),
            'mail_fetch.folder'               => trim(str_replace(["\r", "\n"], '', (string) ($_POST['fetch_folder'] ?? ''))) ?: 'INBOX',
            'mail_fetch.pop3_delete'          => !empty($_POST['pop3_delete']),
            'mail_fetch.mailbox'              => $mailbox,
            'mail_fetch.processed_folder'     => trim(str_replace(["\r", "\n"], '', (string) ($_POST['processed_folder'] ?? ''))),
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

        // Starta, ändra eller stoppa push från Microsoft 365 direkt
        try {
            $pushResult = GraphPush::ensure();

            if ($pushResult !== null) {
                flash('success', $pushResult);
            }
        } catch (Throwable $e) {
            flash('error', t('Push från Microsoft 365 kunde inte startas: {error}', ['error' => mb_substr($e->getMessage(), 0, 300)]));
        }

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

        if ($action === 'test_fetch') {
            $results[] = ['success', MailSources::test()];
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

$driver   = (string) config('mail.driver', 'none');
$method   = MailSources::method();
$graphOk  = MailSources::graphAvailable();
$fetchEnc = (string) config('mail_fetch.encryption', 'ssl');

// Microsoft 365 är inte valbart: visa något som går att använda i stället
if (!$graphOk && $method === 'graph') {
    $method = 'imap';
}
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
        <div class="card fetch-card">
            <h3><?= t('Hämta mail till ärenden') ?></h3>

            <label class="checkbox">
                <input type="checkbox" name="fetch_enabled" value="1" <?= config('mail_fetch.enabled') ? 'checked' : '' ?>>
                <?= t('Hämta nya mail och gör dem till ärenden') ?>
            </label>

            <label for="fetch_method"><?= t('Hämta via') ?></label>
            <select id="fetch_method" name="fetch_method">
                <option value="imap" <?= $method === 'imap' ? 'selected' : '' ?>>IMAP</option>
                <option value="pop3" <?= $method === 'pop3' ? 'selected' : '' ?>>POP3</option>
                <option value="graph" <?= $method === 'graph' ? 'selected' : '' ?> <?= $graphOk ? '' : 'disabled' ?>>
                    <?= $graphOk ? t('Microsoft 365') : t('Microsoft 365 (inte konfigurerat)') ?>
                </option>
            </select>
            <?php if (!$graphOk): ?>
                <p class="hint">
                    <?= t('Microsoft 365 blir valbart när modulen är aktiverad och app-registreringen är ifylld under') ?>
                    <a href="<?= h(url('admin/m365.php')) ?>"><?= t('Moduler → Microsoft 365') ?></a>.
                </p>
            <?php endif; ?>

            <div class="fetch-method" data-method="graph">
                <label for="mailbox"><?= t('Brevlåda') ?></label>
                <input type="email" id="mailbox" name="mailbox" value="<?= h((string) config('mail_fetch.mailbox')) ?>" placeholder="support@example.se">
                <p class="hint"><?= t('Kräver programbehörigheten') ?> <code>Mail.ReadWrite</code>.</p>

                <?php $push = GraphPush::status(); ?>
                <label class="checkbox">
                    <input type="checkbox" name="fetch_push" value="1" <?= config('mail_fetch.push') ? 'checked' : '' ?>>
                    <?= t('Push: hämta direkt när mail kommer') ?>
                </label>
                <p class="hint">
                    <?= t('Microsoft 365 meddelar helpdesken så fort ett mail kommer, och det hämtas inom några sekunder. Den vanliga hämtningen fortsätter som reserv. Kräver att helpdesken nås från internet via https.') ?>
                </p>
                <?php if (config('mail_fetch.push')): ?>
                    <p class="hint push-status">
                        <?php if ($push['id'] !== ''): ?>
                            <span class="badge badge-success"><?= t('Aktiv') ?></span>
                            <?= t('Förnyas automatiskt, gäller till {date}.', ['date' => date('Y-m-d H:i', $push['expires'])]) ?>
                            <?php if ($push['last'] > 0): ?>
                                <?= t('Senaste push: {date}.', ['date' => date('Y-m-d H:i:s', $push['last'])]) ?>
                            <?php endif; ?>
                        <?php elseif (GraphPush::problem() !== null): ?>
                            <span class="text-error"><?= h(GraphPush::problem()) ?></span>
                        <?php else: ?>
                            <span class="badge"><?= t('Inte startad') ?></span>
                        <?php endif; ?>
                        <?php if ($push['error'] !== ''): ?>
                            <br><span class="text-error"><?= h($push['error']) ?></span>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="fetch-method" data-method="imap pop3">
                <div class="row">
                    <div>
                        <label for="fetch_host"><?= t('Server') ?></label>
                        <input type="text" id="fetch_host" name="fetch_host" value="<?= h((string) config('mail_fetch.host')) ?>"
                               placeholder="imap.example.se" autocomplete="off">
                    </div>
                    <div class="row row-tight">
                        <div>
                            <label for="fetch_port"><?= t('Port') ?></label>
                            <input type="number" id="fetch_port" name="fetch_port" min="1" max="65535"
                                   value="<?= (int) config('mail_fetch.port', 993) ?>">
                        </div>
                        <div>
                            <label for="fetch_encryption"><?= t('Kryptering') ?></label>
                            <select id="fetch_encryption" name="fetch_encryption">
                                <option value="ssl" <?= $fetchEnc === 'ssl' ? 'selected' : '' ?>><?= t('SSL/TLS') ?></option>
                                <option value="tls" <?= $fetchEnc === 'tls' ? 'selected' : '' ?>><?= t('STARTTLS') ?></option>
                                <option value=""    <?= $fetchEnc === '' ? 'selected' : '' ?>><?= t('Ingen') ?></option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div>
                        <label for="fetch_username"><?= t('Användarnamn') ?></label>
                        <input type="text" id="fetch_username" name="fetch_username" value="<?= h((string) config('mail_fetch.username')) ?>"
                               autocomplete="off" placeholder="support@example.se">
                    </div>
                    <div>
                        <label for="fetch_password"><?= t('Lösenord') ?></label>
                        <input type="password" id="fetch_password" name="fetch_password" autocomplete="new-password"
                               placeholder="<?= AppSettings::secretIsSet('mail_fetch.password') ? t('•••••••• sparat, lämna tomt för att behålla') : '' ?>">
                    </div>
                </div>
            </div>

            <div class="fetch-method" data-method="imap">
                <label for="fetch_folder"><?= t('Läs från mappen') ?></label>
                <input type="text" id="fetch_folder" name="fetch_folder" value="<?= h((string) config('mail_fetch.folder', 'INBOX')) ?>" placeholder="INBOX">
            </div>

            <div class="fetch-method" data-method="graph imap">
                <label for="processed_folder"><?= t('Flytta hanterade mail till mappen') ?></label>
                <input type="text" id="processed_folder" name="processed_folder" value="<?= h((string) config('mail_fetch.processed_folder')) ?>" placeholder="<?= t('Lämna tomt för att bara markera som lästa') ?>">
            </div>

            <div class="fetch-method" data-method="pop3">
                <label class="checkbox">
                    <input type="checkbox" name="pop3_delete" value="1" <?= config('mail_fetch.pop3_delete', true) ? 'checked' : '' ?>>
                    <?= t('Ta bort hämtade mail från servern') ?>
                </label>
                <p class="hint"><?= t('POP3 har inga mappar. Lämnas mailen kvar kommer helpdesken ihåg vilka som redan hämtats.') ?></p>
            </div>

            <label class="checkbox">
                <input type="checkbox" name="create_unknown_users" value="1" <?= config('mail_fetch.create_unknown_users', true) ? 'checked' : '' ?>>
                <?= t('Skapa användare automatiskt för okända avsändare') ?>
            </label>

            <div class="row">
                <div>
                    <label for="fetch_interval"><?= t('Hämta mail') ?></label>
                    <select id="fetch_interval" name="fetch_interval">
                        <?php foreach (MailSources::INTERVALS as $minutes): ?>
                            <option value="<?= $minutes ?>" <?= MailSources::interval() === $minutes ? 'selected' : '' ?>>
                                <?= $minutes === 1 ? t('Varje minut') : ($minutes === 60 ? t('Varje timme') : t('Var {minutes}:e minut', ['minutes' => $minutes])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="batch_size"><?= t('Max antal mail per hämtning') ?></label>
                    <input type="number" id="batch_size" name="batch_size" min="1" max="100" value="<?= (int) config('mail_fetch.batch_size', 25) ?>">
                </div>
            </div>

            <p class="hint"><?= t('Hämtningen görs av cron eller worker-containern. Lösenordet lagras krypterat.') ?></p>

            <div class="card-actions">
                <button type="submit" name="action" value="save_test_fetch" class="btn btn-small"><?= t('Spara och testa anslutningen') ?></button>
                <button type="submit" name="action" value="save_fetch_mail" class="btn btn-small"><?= t('Spara och hämta mail nu') ?></button>
            </div>
        </div>

        <div class="card">
            <h3><?= t('Skicka notiser') ?></h3>

            <label for="driver"><?= t('Skicka via') ?></label>
            <select id="driver" name="driver">
                <option value="none"  <?= $driver === 'none' ? 'selected' : '' ?>><?= t('Skicka inga mail') ?></option>
                <option value="smtp"  <?= $driver === 'smtp' ? 'selected' : '' ?>><?= t('SMTP') ?></option>
                <option value="graph" <?= $driver === 'graph' ? 'selected' : '' ?> <?= $graphOk ? '' : 'disabled' ?>>
                    <?= $graphOk ? t('Microsoft 365 (Graph)') : t('Microsoft 365 (inte konfigurerat)') ?>
                </option>
            </select>

            <?php if (!Mailer::configured()): ?>
                <p class="hint mail-off-hint">
                    <?= t('Inga mail skickas förrän utskicket är konfigurerat med avsändare och SMTP-server eller Microsoft 365. Notiser syns ändå i klockan i helpdesken, men Glömt lösenord, Skapa konto och inbjudningar fungerar inte.') ?>
                </p>
            <?php endif; ?>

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
