<?php
/**
 * Administration: systemstatus, mailkö och test av mail/Graph.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

$admin   = Auth::requireAdmin();
$results = [];

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? '';

    // Bakgrundsjobb: läge och manuell körning
    if ($action === 'jobs_mode') {
        DB::setSetting('jobs_mode', ($_POST['jobs_mode'] ?? '') === 'cron' ? 'cron' : 'auto');
        flash('success', t('Inställningen för bakgrundsjobb är sparad.'));
        redirect('admin/system.php');
    }

    if ($action === 'jobs_run') {
        @set_time_limit(300);
        $lines = BackgroundJobs::run('manual');
        flash('success', t('Bakgrundsjobben har körts.') . ($lines ? ' ' . implode(' ', array_slice($lines, 0, 5)) : ''));
        redirect('admin/system.php');
    }

    // Standardspråk för alla som inte valt eget språk på sin profil
    if ($action === 'language') {
        $language = (string) ($_POST['language'] ?? 'sv');

        if (isset(I18n::LANGUAGES[$language])) {
            DB::setSetting('language', $language);
        }

        I18n::setLocale(I18n::forUser(Auth::user()));
        flash('success', t('Standardspråket är sparat.'));
        redirect('admin/system.php');
    }

    // Länken till fjärrsupport i menyn och på inloggningssidan
    if ($action === 'remote_support') {
        $name = mb_substr(trim((string) ($_POST['remote_support_name'] ?? '')), 0, 50);
        $url  = trim((string) ($_POST['remote_support_url'] ?? ''));

        if ($url !== '' && !preg_match('~^https?://~i', $url)) {
            flash('error', t('Länken måste börja med http:// eller https://.'));
            redirect('admin/system.php');
        }

        DB::setSetting('remote_support_name', $name !== '' ? $name : REMOTE_SUPPORT_DEFAULT_NAME);

        // "-" betyder avstängd, så att en tom ruta inte blir standardlänken igen
        DB::setSetting('remote_support_url', $url !== '' ? mb_substr($url, 0, 500) : '-');

        flash('success', t('Länken till fjärrsupport är sparad.'));
        redirect('admin/system.php');
    }

    // Självregistrering och tillåtna domäner
    if ($action === 'registration') {
        $invalid = [];
        $domains = Registration::parseDomains((string) ($_POST['domains'] ?? ''), $invalid);
        $enabled = !empty($_POST['enabled']);

        if ($invalid) {
            flash('error', t('Ogiltiga domäner: ') . implode(', ', $invalid) . t('. Skriv t.ex. example.se eller *.example.se.'));
            redirect('admin/system.php');
        }

        if ($enabled && !$domains) {
            flash('error', t('Ange minst en domän för att kunna slå på registrering.'));
            redirect('admin/system.php');
        }

        DB::setSetting('registration_enabled', $enabled ? '1' : '0');
        DB::setSetting('registration_domains', implode("\n", $domains));

        flash('success', t('Inställningarna är sparade.'));
        redirect('admin/system.php');
    }

    // Krav på tvåstegsverifiering per roll
    if ($action === 'mfa') {
        foreach (Mfa::SETTINGS as $group => $key) {
            DB::setSetting($key, !empty($_POST['mfa'][$group]) ? '1' : '0');
        }

        flash('success', t('Kraven på tvåstegsverifiering är sparade.'));
        redirect('admin/system.php');
    }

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

        if ($action === 'process_queue') {
            $results[] = ['success', Mailer::processQueue(100) . t(' mail skickades.')];
        }

        if ($action === 'retry_failed') {
            DB::query("UPDATE mail_queue SET status = 'pending', attempts = 0 WHERE status = 'failed'");
            $results[] = ['success', t('Misslyckade mail är tillbaka i kön.')];
        }
    } catch (Throwable $e) {
        $results[] = ['error', $e->getMessage()];
    }
}

$queue = DB::one(
    "SELECT SUM(status = 'pending') AS pending, SUM(status = 'failed') AS failed, SUM(status = 'sent') AS sent
     FROM mail_queue"
);
$failed = DB::all("SELECT * FROM mail_queue WHERE status = 'failed' ORDER BY id DESC LIMIT 10");
$lastMails = DB::all('SELECT * FROM processed_mail ORDER BY id DESC LIMIT 10');

layout_header(t('System'), 'admin');
admin_nav('system');
?>

<div class="page-head">
    <h1><?= t('System') ?></h1>
</div>

<?php foreach ($results as [$type, $message]): ?>
    <div class="alert alert-<?= h($type) ?>"><?= h($message) ?></div>
<?php endforeach; ?>

<div class="grid-2 system-grid">
    <div class="stack">
        <form method="post" class="card form language-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="language">

            <h3><?= t('Språk') ?></h3>
            <label for="language"><?= t('Standardspråk') ?></label>
            <div class="inline-row">
                <select id="language" name="language">
                    <?php foreach (I18n::LANGUAGES as $code => $languageName): ?>
                        <option value="<?= h($code) ?>" <?= I18n::defaultLanguage() === $code ? 'selected' : '' ?>><?= h($languageName) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            </div>
        </form>

        <form method="post" class="card form remote-support-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="remote_support">

            <h3><?= t('Fjärrsupport') ?></h3>
            <p class="hint"><?= t('Länken visas i menyn och uppe till höger på inloggningssidan.') ?></p>

            <label for="remote_support_name"><?= t('Namn') ?></label>
            <input type="text" id="remote_support_name" name="remote_support_name" maxlength="50"
                   value="<?= h(remote_support_name()) ?>" placeholder="<?= h(REMOTE_SUPPORT_DEFAULT_NAME) ?>">

            <label for="remote_support_url"><?= t('Länk') ?></label>
            <input type="text" inputmode="url" id="remote_support_url" name="remote_support_url" maxlength="500"
                   value="<?= h(remote_support_url()) ?>" placeholder="<?= h(REMOTE_SUPPORT_DEFAULT_URL) ?>">
            <p class="hint"><?= t('Lämna länken tom för att dölja den.') ?></p>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            </div>
        </form>

        <form method="post" class="card form registration-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="registration">

            <h3><?= t('Självregistrering') ?></h3>

            <?php if (!config('auth.local_enabled', true)): ?>
                <div class="alert alert-error">
                    <?= t('Lokal inloggning är avstängd (') ?><code>auth.local_enabled</code> <?= t('i config.php), så registrering fungerar inte.') ?>
                </div>
            <?php endif; ?>

            <label class="checkbox">
                <input type="checkbox" name="enabled" value="1" <?= DB::getSetting('registration_enabled') === '1' ? 'checked' : '' ?>>
                <?= t('Tillåt att användare skapar konto själva') ?>
            </label>

            <label for="domains"><?= t('Tillåtna domäner') ?></label>
            <textarea id="domains" name="domains" rows="4" placeholder="example.se&#10;*.example.se"><?= h(implode("\n", Registration::domains())) ?></textarea>
            <p class="hint">
                <?= t('En domän per rad.') ?> <code>example.se</code> <?= t('tillåter bara adresser som slutar på @example.se.') ?>
                <code>*.example.se</code> <?= t('tillåter även underdomäner, t.ex. @kontor.example.se.') ?>
            </p>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            </div>
        </form>
    </div>

    <div class="stack">
        <?php
        $jobs     = BackgroundJobs::status();
        $triggers = ['cron' => t('cron/worker'), 'web' => t('sidvisning'), 'manual' => t('manuellt')];
        ?>
        <div class="card jobs-card">
            <h3><?= t('Bakgrundsjobb') ?></h3>
            <p class="hint">
                <?= t('Mailhämtning, utskick, påminnelser och automatisk stängning. Utan cron körs jobben när någon använder helpdesken, högst en gång per minut.') ?>
            </p>

            <dl class="details">
                <dt><?= t('Körs av') ?></dt>
                <dd>
                    <?php if ($jobs['cron']): ?>
                        <span class="badge badge-success"><?= t('Cron/worker') ?></span>
                    <?php elseif ($jobs['mode'] === 'auto'): ?>
                        <span class="badge"><?= t('Sidvisningar') ?></span>
                    <?php else: ?>
                        <span class="badge badge-danger"><?= t('Ingenting') ?></span>
                        <div class="muted small"><?= t('Cron har inte kört de senaste minuterna och sidvisningar är avstängda.') ?></div>
                    <?php endif; ?>
                </dd>
                <dt><?= t('Senast') ?></dt>
                <dd>
                    <?php if ($jobs['last_run'] > 0): ?>
                        <?= h(date('Y-m-d H:i:s', $jobs['last_run'])) ?>
                        <span class="muted">&middot; <?= h($triggers[$jobs['trigger']] ?? $jobs['trigger']) ?>, <?= h($jobs['duration']) ?> s</span>
                    <?php else: ?>
                        <span class="muted"><?= t('Aldrig') ?></span>
                    <?php endif; ?>
                </dd>
                <dt><?= t('Senaste cron') ?></dt>
                <dd><?= $jobs['last_cron'] > 0 ? h(date('Y-m-d H:i:s', $jobs['last_cron'])) : '<span class="muted">' . h(t('Aldrig')) . '</span>' ?></dd>
                <?php if ($jobs['errors'] !== ''): ?>
                    <dt><?= t('Fel') ?></dt>
                    <dd class="jobs-errors"><?= nl2br(h($jobs['errors'])) ?></dd>
                <?php endif; ?>
            </dl>

            <form method="post" class="form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="jobs_mode">
                <label for="jobs_mode"><?= t('Utan cron') ?></label>
                <select id="jobs_mode" name="jobs_mode">
                    <option value="auto" <?= $jobs['mode'] === 'auto' ? 'selected' : '' ?>><?= t('Kör jobben via sidvisningar (rekommenderas)') ?></option>
                    <option value="cron" <?= $jobs['mode'] === 'cron' ? 'selected' : '' ?>><?= t('Kör bara via cron eller worker') ?></option>
                </select>
                <p class="hint"><?= t('När cron eller worker-containern kör används den, och sidvisningarna gör ingenting.') ?></p>
                <div class="button-row">
                    <button type="submit" class="btn btn-small"><?= t('Spara') ?></button>
                </div>
            </form>

            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="jobs_run">
                <button type="submit" class="btn btn-small"><?= t('Kör jobben nu') ?></button>
            </form>
        </div>

        <div class="card">
            <h3><?= t('Mailkö') ?></h3>
            <dl class="details">
                <dt><?= t('Väntar') ?></dt>
                <dd><?= (int) ($queue['pending'] ?? 0) ?></dd>
                <dt><?= t('Skickade') ?></dt>
                <dd><?= (int) ($queue['sent'] ?? 0) ?></dd>
                <dt><?= t('Misslyckade') ?></dt>
                <dd><?= (int) ($queue['failed'] ?? 0) ?></dd>
            </dl>

            <div class="button-row">
                <?php foreach (['process_queue' => t('Skicka kön nu'), 'retry_failed' => t('Försök igen med misslyckade')] as $action => $label): ?>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="<?= h($action) ?>">
                        <button type="submit" class="btn btn-small"><?= h($label) ?></button>
                    </form>
                <?php endforeach; ?>
            </div>

            <h3 class="card-subhead"><?= t('Testa') ?></h3>
            <div class="button-row">
                <?php foreach (['test_mail' => t('Skicka testmail till mig'), 'fetch_mail' => t('Hämta mail nu')] as $action => $label): ?>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="<?= h($action) ?>">
                        <button type="submit" class="btn btn-small"><?= h($label) ?></button>
                    </form>
                <?php endforeach; ?>
            </div>
            <p class="hint"><?= t('Inställningarna för utskick och hämtning finns under') ?> <a href="<?= h(url('admin/mail.php')) ?>"><?= t('E-post') ?></a>.</p>
        </div>

        <form method="post" class="card form mfa-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="mfa">

            <h3><?= t('Krav på tvåstegsverifiering') ?></h3>
            <?php
            $mfaGroups = [
                'user'     => t('Användare'),
                'operator' => t('Operatörer och administratörer'),
                'manager'  => t('Chefer'),
            ];
            ?>
            <?php foreach ($mfaGroups as $group => $label): ?>
                <label class="checkbox">
                    <input type="checkbox" name="mfa[<?= h($group) ?>]" value="1" <?= Mfa::setting($group) ? 'checked' : '' ?>>
                    <?= h($label) ?>
                </label>
            <?php endforeach; ?>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            </div>
        </form>

        <div class="card">
            <h3><?= t('Systeminformation') ?></h3>
            <dl class="details">
                <dt><?= t('Adress (base_url)') ?></dt>
                <dd>
                    <?php if (trim((string) config('app.base_url')) === ''): ?>
                        <?= h(base_url()) ?> <span class="muted small"><?= t('(automatisk, fyll i config.php för korrekta länkar i mail från cron)') ?></span>
                    <?php else: ?>
                        <?= h(config('app.base_url')) ?>
                    <?php endif; ?>
                </dd>
                <dt><?= t('Krypteringsnyckel') ?></dt>
                <dd>
                    <?php if (getenv('HELPDESK_SECRET_KEY')): ?>
                        <?= t('Miljövariabeln HELPDESK_SECRET_KEY') ?>
                    <?php elseif (is_file(Secrets::keyFile())): ?>
                        storage/secret.key
                    <?php else: ?>
                        <span class="muted"><?= t('Skapas när första hemligheten sparas') ?></span>
                    <?php endif; ?>
                    <br><span class="muted small"><?= t('Säkerhetskopiera nyckeln tillsammans med databasen. Utan den går användarnas e-postadresser och sparade hemligheter inte att läsa.') ?></span>
                </dd>
                <dt><?= t('Version') ?></dt>
                <dd><?= APP_VERSION ?></dd>
                <dt><?= t('PHP') ?></dt>
                <dd><?= h(PHP_VERSION) ?></dd>
                <dt><?= t('Databas') ?></dt>
                <dd><?= h((string) DB::value('SELECT VERSION()')) ?></dd>
                <dt><?= t('Lokal inloggning') ?></dt>
                <dd><?= config('auth.local_enabled') ? t('På') : t('Av') ?></dd>
                <dt><?= t('Passkeys') ?></dt>
                <dd><?= config('auth.passkeys_enabled', true) ? t('På') : t('Av') ?></dd>
                <dt><?= t('SAML') ?></dt>
                <dd>
                    <?php if (Saml::enabled()): ?>
                        <?= t('På &middot;') ?> <a href="<?= h(url('saml_metadata.php')) ?>" target="_blank"><?= t('SP-metadata') ?></a>
                    <?php else: ?>
                        <?= t('Av') ?>
                    <?php endif; ?>
                </dd>
                <dt><?= t('M365-inloggning') ?></dt>
                <dd><?= config('m365.login_enabled') ? t('På') : t('Av') ?></dd>
                <dt><?= t('Mailhämtning') ?></dt>
                <dd><?= config('mail_fetch.enabled') ? t('På (') . h(config('mail_fetch.mailbox')) . ')' : t('Av') ?></dd>
                <dt><?= t('Utskick') ?></dt>
                <dd><?= h(config('mail.driver')) ?></dd>
            </dl>
        </div>
    </div>
</div>

<?php if ($failed): ?>
    <div class="card table-wrap">
        <h3><?= t('Senaste misslyckade utskick') ?></h3>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Mottagare') ?></th>
                    <th><?= t('Ämne') ?></th>
                    <th><?= t('Fel') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($failed as $row): ?>
                    <tr>
                        <td><?= h($row['to_email']) ?></td>
                        <td><?= h($row['subject']) ?></td>
                        <td class="small"><?= h(mb_substr((string) $row['last_error'], 0, 300)) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php if ($lastMails): ?>
    <div class="card table-wrap">
        <h3><?= t('Senast hämtade mail') ?></h3>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Tid') ?></th>
                    <th><?= t('Resultat') ?></th>
                    <th><?= t('Ärende') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lastMails as $row): ?>
                    <tr>
                        <td><?= h(format_datetime($row['created_at'])) ?></td>
                        <td><?= h($row['result']) ?></td>
                        <td>
                            <?php if ($row['ticket_id']): ?>
                                <a href="<?= h(url('ticket.php', ['id' => $row['ticket_id']])) ?>">#<?= (int) $row['ticket_id'] ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php layout_footer(); ?>
