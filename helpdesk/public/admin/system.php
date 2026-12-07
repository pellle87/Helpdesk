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

    try {
        if ($action === 'test_mail') {
            Mailer::send(
                $admin['email'],
                $admin['name'],
                'Testmail från ' . config('app.name'),
                '<p>Det här är ett testmail från helpdesken. Utskicket fungerar.</p>'
            );
            $results[] = ['success', 'Testmail skickat till ' . $admin['email'] . '.'];
        }

        if ($action === 'fetch_mail') {
            foreach ((new MailFetcher())->run() as $line) {
                $results[] = ['info', $line];
            }
        }

        if ($action === 'process_queue') {
            $results[] = ['success', Mailer::processQueue(100) . ' mail skickades.'];
        }

        if ($action === 'retry_failed') {
            DB::query("UPDATE mail_queue SET status = 'pending', attempts = 0 WHERE status = 'failed'");
            $results[] = ['success', 'Misslyckade mail är tillbaka i kön.'];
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

layout_header('System', 'admin');
admin_nav('system');
?>

<div class="page-head">
    <h1>System</h1>
</div>

<?php foreach ($results as [$type, $message]): ?>
    <div class="alert alert-<?= h($type) ?>"><?= h($message) ?></div>
<?php endforeach; ?>

<div class="grid-2">
    <div class="card">
        <h3>Inställningar</h3>
        <dl class="details">
            <dt>Adress (base_url)</dt>
            <dd>
                <?php if (trim((string) config('app.base_url')) === ''): ?>
                    <?= h(base_url()) ?> <span class="muted small">(automatisk, fyll i config.php för korrekta länkar i mail från cron)</span>
                <?php else: ?>
                    <?= h(config('app.base_url')) ?>
                <?php endif; ?>
            </dd>
            <dt>Krypteringsnyckel</dt>
            <dd>
                <?php if (getenv('HELPDESK_SECRET_KEY')): ?>
                    Miljövariabeln HELPDESK_SECRET_KEY
                <?php elseif (is_file(Secrets::keyFile())): ?>
                    storage/secret.key
                <?php else: ?>
                    <span class="muted">Skapas när första hemligheten sparas</span>
                <?php endif; ?>
            </dd>
            <dt>Version</dt>
            <dd><?= APP_VERSION ?></dd>
            <dt>PHP</dt>
            <dd><?= h(PHP_VERSION) ?></dd>
            <dt>Databas</dt>
            <dd><?= h((string) DB::value('SELECT VERSION()')) ?></dd>
            <dt>Lokal inloggning</dt>
            <dd><?= config('auth.local_enabled') ? 'På' : 'Av' ?></dd>
            <dt>Passkeys</dt>
            <dd><?= config('auth.passkeys_enabled', true) ? 'På' : 'Av' ?></dd>
            <dt>SAML</dt>
            <dd>
                <?php if (Saml::enabled()): ?>
                    På &middot; <a href="<?= h(url('saml_metadata.php')) ?>" target="_blank">SP-metadata</a>
                <?php else: ?>
                    Av
                <?php endif; ?>
            </dd>
            <dt>M365-inloggning</dt>
            <dd><?= config('m365.login_enabled') ? 'På' : 'Av' ?></dd>
            <dt>Mailhämtning</dt>
            <dd><?= config('mail_fetch.enabled') ? 'På (' . h(config('mail_fetch.mailbox')) . ')' : 'Av' ?></dd>
            <dt>Utskick</dt>
            <dd><?= h(config('mail.driver')) ?></dd>
        </dl>
    </div>

    <div class="card">
        <h3>Mailkö</h3>
        <dl class="details">
            <dt>Väntar</dt>
            <dd><?= (int) ($queue['pending'] ?? 0) ?></dd>
            <dt>Skickade</dt>
            <dd><?= (int) ($queue['sent'] ?? 0) ?></dd>
            <dt>Misslyckade</dt>
            <dd><?= (int) ($queue['failed'] ?? 0) ?></dd>
        </dl>

        <div class="button-row">
            <?php foreach (['process_queue' => 'Skicka kön nu', 'retry_failed' => 'Försök igen med misslyckade'] as $action => $label): ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= h($action) ?>">
                    <button type="submit" class="btn btn-small"><?= h($label) ?></button>
                </form>
            <?php endforeach; ?>
        </div>

        <h3 class="card-subhead">Testa</h3>
        <div class="button-row">
            <?php foreach (['test_mail' => 'Skicka testmail till mig', 'fetch_mail' => 'Hämta mail nu'] as $action => $label): ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= h($action) ?>">
                    <button type="submit" class="btn btn-small"><?= h($label) ?></button>
                </form>
            <?php endforeach; ?>
        </div>
        <p class="hint">Inställningarna för utskick och hämtning finns under <a href="<?= h(url('admin/mail.php')) ?>">E-post</a>.</p>
    </div>
</div>

<?php if ($failed): ?>
    <div class="card table-wrap">
        <h3>Senaste misslyckade utskick</h3>
        <table class="table">
            <thead>
                <tr>
                    <th>Mottagare</th>
                    <th>Ämne</th>
                    <th>Fel</th>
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
        <h3>Senast hämtade mail</h3>
        <table class="table">
            <thead>
                <tr>
                    <th>Tid</th>
                    <th>Resultat</th>
                    <th>Ärende</th>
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
