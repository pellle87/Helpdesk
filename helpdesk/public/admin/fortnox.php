<?php
/**
 * Administration: koppling till Fortnox för fakturautkast från tidrapporteringen.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

$admin = Auth::requireAdmin();

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'save_app':
                Fortnox::saveApp((string) ($_POST['client_id'] ?? ''), (string) ($_POST['client_secret'] ?? ''));
                flash('success', t('Uppgifterna är sparade. Klienthemligheten lagras krypterad.'));
                break;

            case 'connect':
                if (!Fortnox::configured()) {
                    throw new InvalidArgumentException(t('Fyll i Client-ID och Client-Secret först.'));
                }

                $state = bin2hex(random_bytes(16));
                $_SESSION['fortnox_state'] = $state;

                // Fast adress till Fortnox, ingen adress från indata
                header('Location: ' . Fortnox::authorizeUrl($state));
                exit;

            case 'disconnect':
                Fortnox::disconnect();
                flash('success', t('Kopplingen till Fortnox är borttagen.'));
                break;

            case 'save_article':
                $article = trim((string) ($_POST['article'] ?? ''));

                if ($article !== '' && !preg_match('/^[A-Za-z0-9_.-]{1,50}$/', $article)) {
                    throw new InvalidArgumentException(t('Ogiltigt artikelnummer.'));
                }

                DB::setSetting('fortnox_article', $article === '' ? null : $article);
                flash('success', t('Artikeln är sparad.'));
                break;

            case 'save_mapping':
                $mapping = $_POST['customer'] ?? [];
                Fortnox::saveMapping(is_array($mapping) ? $mapping : []);
                flash('success', t('Kopplingen mellan bolag och kunder är sparad.'));
                break;

            case 'release':
                $number = (string) ($_POST['invoice'] ?? '');
                $count  = Fortnox::releaseInvoice($number);
                flash('success', t('{count} tidposter kan faktureras igen.', ['count' => $count]));
                break;
        }
    } catch (InvalidArgumentException | FortnoxException $e) {
        flash('error', $e->getMessage());
    }

    redirect('admin/fortnox.php');
}

// Kunder och artiklar hämtas från Fortnox när kopplingen finns
$customers  = [];
$articles   = [];
$fetchError = null;

if (Fortnox::connected()) {
    try {
        $customers = Fortnox::customers();
        $articles  = Fortnox::articles();
    } catch (FortnoxException $e) {
        $fetchError = $e->getMessage();
    } catch (Throwable $e) {
        $fetchError = t('Kunde inte nå Fortnox.');
        error_log('Helpdesk: Fortnox: ' . $e->getMessage());
    }
}

$companies = TimeEntries::companies();
$mapping   = Fortnox::mapping();
$invoices  = Fortnox::invoices();
$article   = Fortnox::article();

// Bolag som har en koppling men inte längre finns som bolag visas också
foreach (array_keys($mapping) as $company) {
    if (!in_array($company, $companies, true)) {
        $companies[] = $company;
    }
}

layout_header('Fortnox', 'admin');
admin_nav('fortnox');
?>

<div class="page-head">
    <h1>Fortnox</h1>
</div>

<?php if (!TimeEntries::enabled()): ?>
    <div class="alert alert-info">
        <?= t('Tidrapporteringen är avstängd. Slå på den under Administration → Ärenden för att kunna fakturera tid.') ?>
    </div>
<?php endif; ?>

<form method="post" class="card form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_app">

    <h3><?= t('1. Integration i Fortnox') ?></h3>
    <ol class="fortnox-steps small">
        <li><?= t('Logga in på Fortnox utvecklarportal och skapa en integration.') ?></li>
        <li><?= t('Lägg in omdirigerings-URI:n nedan.') ?></li>
        <li><?= t('Ge integrationen behörigheterna Faktura, Kund, Artikel och Företagsinformation.') ?></li>
        <li><?= t('Kopiera Client-ID och Client-Secret hit och spara. Klicka sedan på Koppla till Fortnox.') ?></li>
    </ol>

    <label for="redirect-uri"><?= t('Omdirigerings-URI') ?></label>
    <div class="copy-field">
        <input type="text" id="redirect-uri" value="<?= h(Fortnox::redirectUri()) ?>" readonly class="mono copy-source">
        <button type="button" class="btn copy-btn" data-copy="#redirect-uri"><?= t('Kopiera') ?></button>
    </div>

    <div class="row">
        <div>
            <label for="client_id">Client-ID</label>
            <input type="text" id="client_id" name="client_id" class="mono" autocomplete="off"
                   value="<?= h(Fortnox::clientId()) ?>">
        </div>
        <div>
            <label for="client_secret">Client-Secret</label>
            <input type="password" id="client_secret" name="client_secret" autocomplete="new-password"
                   placeholder="<?= Fortnox::hasSecret() ? h(t('•••••••• sparad, lämna tomt för att behålla')) : '' ?>">
        </div>
    </div>
    <p class="hint"><?= t('Om du byter Client-ID eller Client-Secret behöver du koppla till Fortnox igen.') ?></p>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
    </div>
</form>

<div class="card">
    <h3><?= t('2. Koppling') ?></h3>

    <div class="fortnox-status">
        <?php if (Fortnox::connected()): ?>
            <span class="badge badge-success"><?= t('Kopplad') ?></span>
            <span><?= Fortnox::companyName() !== '' ? h(Fortnox::companyName()) : '' ?></span>
        <?php else: ?>
            <span class="badge"><?= t('Inte kopplad') ?></span>
        <?php endif; ?>
    </div>

    <?php if (Fortnox::connected()): ?>
        <form method="post" class="confirm" data-confirm="<?= h(t('Ta bort kopplingen till Fortnox? Inga fakturor påverkas.')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="disconnect">
            <button type="submit" class="btn"><?= t('Koppla från') ?></button>
        </form>
    <?php else: ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="connect">
            <button type="submit" class="btn btn-primary" <?= Fortnox::configured() ? '' : 'disabled' ?>>
                <?= t('Koppla till Fortnox') ?>
            </button>
        </form>
        <p class="hint"><?= t('Du loggar in i Fortnox och godkänner kopplingen med en användare som får skapa fakturor.') ?></p>
    <?php endif; ?>
</div>

<?php if (Fortnox::connected()): ?>
    <?php if ($fetchError): ?>
        <div class="alert alert-error"><?= h($fetchError) ?></div>
    <?php endif; ?>

    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_article">

        <h3><?= t('3. Artikel för tid') ?></h3>
        <p class="hint">
            <?= t('Varje tidpost blir en fakturarad med den här artikeln. Antalet är timmarna, och priset kommer från artikeln eller kundens prislista i Fortnox.') ?>
        </p>

        <?php if ($articles): ?>
            <select name="article" aria-label="<?= h(t('Artikel')) ?>">
                <option value=""><?= t('Välj artikel') ?></option>
                <?php foreach ($articles as $number => $label): ?>
                    <option value="<?= h((string) $number) ?>" <?= (string) $number === $article ? 'selected' : '' ?>>
                        <?= h($number . ' – ' . $label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        <?php else: ?>
            <input type="text" name="article" value="<?= h($article) ?>" placeholder="<?= h(t('Artikelnummer')) ?>" aria-label="<?= h(t('Artikel')) ?>">
        <?php endif; ?>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
        </div>
    </form>

    <form method="post" class="card form fortnox-mapping">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_mapping">

        <h3><?= t('4. Bolag och kunder') ?></h3>
        <p class="hint">
            <?= t('Välj vilken kund i Fortnox varje bolag ska faktureras som. Bolag utan kund hoppas över när du fakturerar.') ?>
        </p>

        <?php if (!$companies): ?>
            <p class="muted"><?= t('Det finns inga bolag ännu. Bolag är grupper av typen bolag, eller beställarbolag på användarna.') ?></p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th><?= t('Bolag') ?></th>
                        <th><?= t('Kund i Fortnox') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($companies as $company): ?>
                        <?php $current = $mapping[$company] ?? ''; ?>
                        <tr>
                            <td><?= h($company) ?></td>
                            <td>
                                <?php if ($customers): ?>
                                    <select name="customer[<?= h($company) ?>]" aria-label="<?= h(t('Kund för {company}', ['company' => $company])) ?>">
                                        <option value=""><?= t('Ingen') ?></option>
                                        <?php if ($current !== '' && !isset($customers[$current])): ?>
                                            <option value="<?= h($current) ?>" selected><?= h($current . ' – ' . t('finns inte i Fortnox')) ?></option>
                                        <?php endif; ?>
                                        <?php foreach ($customers as $number => $label): ?>
                                            <option value="<?= h((string) $number) ?>" <?= (string) $number === $current ? 'selected' : '' ?>>
                                                <?= h($number . ' – ' . $label) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <input type="text" name="customer[<?= h($company) ?>]" value="<?= h($current) ?>"
                                           placeholder="<?= h(t('Kundnummer')) ?>" aria-label="<?= h(t('Kund för {company}', ['company' => $company])) ?>">
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            </div>
        <?php endif; ?>
    </form>
<?php endif; ?>

<div class="card table-wrap">
    <h3><?= t('Skapade fakturautkast') ?></h3>
    <p class="hint">
        <?= t('Fakturera tid under Rapporter → Tidrapport. Om ett utkast tas bort i Fortnox kan du släppa tidposterna här, så att de kan faktureras igen.') ?>
    </p>

    <?php if (!$invoices): ?>
        <p class="muted"><?= t('Inga fakturautkast ännu.') ?></p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Faktura') ?></th>
                    <th><?= t('Bolag') ?></th>
                    <th><?= t('Period') ?></th>
                    <th class="num"><?= t('Poster') ?></th>
                    <th class="num"><?= t('Tid') ?></th>
                    <th><?= t('Skapad') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($invoices as $invoice): ?>
                    <tr>
                        <td><?= $invoice['invoice'] === 'pending' ? h(t('Pågår')) : h($invoice['invoice']) ?></td>
                        <td><?= h((string) $invoice['company']) ?></td>
                        <td><?= h($invoice['first_date'] . ' – ' . $invoice['last_date']) ?></td>
                        <td class="num"><?= (int) $invoice['entries'] ?></td>
                        <td class="num"><?= h(TimeEntries::format((int) $invoice['minutes'])) ?></td>
                        <td><?= h(format_datetime((string) $invoice['invoiced_at'])) ?></td>
                        <td>
                            <form method="post" class="confirm" data-confirm="<?= h(t('Släppa tidposterna på faktura {number}? Gör bara det om utkastet är borttaget i Fortnox, annars kan tiden faktureras två gånger.', ['number' => $invoice['invoice']])) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="release">
                                <input type="hidden" name="invoice" value="<?= h($invoice['invoice']) ?>">
                                <button type="submit" class="btn btn-small"><?= t('Släpp') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php layout_footer(); ?>
