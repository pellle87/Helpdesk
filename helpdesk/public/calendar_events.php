<?php
/**
 * Gemensamma kalenderhändelser (operatörer): lägg till, importera från Excel/CSV
 * och ta bort. Alla användare ser händelserna i kalendern.
 */
require __DIR__ . '/../src/bootstrap.php';

$user    = Auth::requireOperator();
$preview = null;

// Mall för importen
if (($_GET['template'] ?? '') === 'xlsx') {
    $xlsx = new Xlsx();
    $xlsx->addSheet(t('Händelser'), [
        [t('Titel'), t('Datum'), t('Starttid'), t('Slutdatum'), t('Sluttid'), t('Beskrivning')],
        [t('Patchdag servrar'), date('Y-m-d', strtotime('second tuesday of next month')), '18:00', '', '22:00', t('Servrar kan starta om under kvällen.')],
        [t('Patchdag klienter'), date('Y-m-d', strtotime('second wednesday of next month')), '', '', '', t('Datorer startar om efter uppdatering.')],
    ], [28, 14, 10, 14, 10, 50]);
    $xlsx->download('kalenderimport-mall.xlsx');
}

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'add':
                $event = CalendarEvents::normalize($_POST);
                CalendarEvents::create($event, (int) $user['id']);
                flash('success', t('Händelsen är tillagd i kalendern.'));
                redirect('calendar_events.php');

            case 'preview':
                $file = $_FILES['file'] ?? null;

                if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                    throw new InvalidArgumentException(t('Välj en fil att importera.'));
                }

                if ($file['size'] > 5 * 1024 * 1024) {
                    throw new InvalidArgumentException(t('Filen är för stor (högst 5 MB).'));
                }

                // Kontrollera innehållet, inte bara filändelsen
                $mime      = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
                $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
                $allowed   = $extension === 'xlsx'
                    ? in_array($mime, ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/octet-stream'], true)
                    : in_array($extension, ['csv', 'txt'], true) && str_starts_with($mime, 'text/');

                if (!$allowed) {
                    throw new InvalidArgumentException(t('Filen måste vara en Excel-fil (.xlsx) eller CSV.'));
                }

                $parsed = CalendarEvents::parseFile($file['tmp_name'], (string) $file['name']);

                foreach ($parsed['events'] as &$event) {
                    $event['duplicate'] = CalendarEvents::exists($event);
                }
                unset($event);

                // Händelserna sparas i sessionen tills importen bekräftas
                $token = bin2hex(random_bytes(12));
                $_SESSION['calendar_import'] = [
                    'token'  => $token,
                    'name'   => mb_substr(basename((string) $file['name']), 0, 120),
                    'events' => $parsed['events'],
                ];

                $preview = $parsed + ['token' => $token, 'name' => $_SESSION['calendar_import']['name']];
                break;

            case 'import':
                $import = $_SESSION['calendar_import'] ?? null;

                if (!$import || !hash_equals((string) $import['token'], (string) ($_POST['token'] ?? ''))) {
                    throw new InvalidArgumentException(t('Importen har gått ut. Välj filen igen.'));
                }

                unset($_SESSION['calendar_import']);

                $skipDuplicates = !empty($_POST['skip_duplicates']);
                $importId       = bin2hex(random_bytes(8));
                $count          = 0;

                DB::transaction(function () use ($import, $skipDuplicates, $importId, $user, &$count) {
                    foreach ($import['events'] as $event) {
                        if ($skipDuplicates && CalendarEvents::exists($event)) {
                            continue;
                        }

                        CalendarEvents::create($event, (int) $user['id'], $importId);
                        $count++;
                    }
                });

                flash('success', t('{count} händelser importerades till kalendern.', ['count' => $count]));
                redirect('calendar_events.php');

            case 'delete':
                CalendarEvents::delete((int) ($_POST['id'] ?? 0));
                flash('success', t('Händelsen är borttagen.'));
                redirect('calendar_events.php');

            case 'delete_import':
                $count = CalendarEvents::deleteImport((string) ($_POST['import_id'] ?? ''));
                flash('success', t('{count} händelser togs bort.', ['count' => $count]));
                redirect('calendar_events.php');
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());

        if ($action !== 'preview') {
            redirect('calendar_events.php');
        }
    }
}

$upcoming = CalendarEvents::between(date('Y-m-d'), date('Y-m-d', strtotime('+2 years')));
$imports  = CalendarEvents::imports();

layout_header(t('Gemensamma händelser'), 'calendar');
?>

<div class="page-head">
    <div>
        <a href="<?= h(url('calendar.php')) ?>" class="back-link"><?= t('&larr; Kalender') ?></a>
        <h1><?= t('Gemensamma händelser') ?></h1>
        <p class="muted"><?= t('Händelser som alla användare ser i kalendern, till exempel patchdagar. Nya användare ser dem också.') ?></p>
    </div>
</div>

<?php if ($preview !== null): ?>
    <?php
    $duplicates = count(array_filter($preview['events'], fn ($e) => $e['duplicate']));
    ?>
    <form method="post" class="card table-wrap">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="import">
        <input type="hidden" name="token" value="<?= h($preview['token']) ?>">

        <h3><?= t('Förhandsgranska import: {name}', ['name' => $preview['name']]) ?></h3>

        <p>
            <?= t('{count} händelser kan importeras.', ['count' => count($preview['events'])]) ?>
            <?php if ($preview['errors']): ?>
                <span class="text-error"><?= t('{count} rader har fel och hoppas över.', ['count' => count($preview['errors'])]) ?></span>
            <?php endif; ?>
            <?php if (!$preview['has_header']): ?>
                <br><span class="muted small"><?= t('Ingen rubrikrad hittades, så kolumnerna läses i ordningen Titel, Datum, Starttid, Slutdatum, Sluttid, Beskrivning.') ?></span>
            <?php endif; ?>
        </p>

        <?php if ($preview['events']): ?>
            <table class="table">
                <thead>
                    <tr>
                        <th class="num"><?= t('Rad') ?></th>
                        <th><?= t('Titel') ?></th>
                        <th><?= t('När') ?></th>
                        <th><?= t('Beskrivning') ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($preview['events'] as $event): ?>
                        <tr>
                            <td class="num muted"><?= (int) $event['row'] ?></td>
                            <td><?= h($event['title']) ?></td>
                            <td class="nowrap">
                                <?= h(CalendarEvents::formatRange($event)) ?>
                                <?php if ($event['all_day']): ?>
                                    <span class="muted small"><?= t('heldag') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="muted small"><?= h(mb_strimwidth($event['description'], 0, 80, '…')) ?></td>
                            <td>
                                <?php if ($event['duplicate']): ?>
                                    <span class="badge"><?= t('Finns redan') ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if ($preview['errors']): ?>
            <h3 class="card-subhead"><?= t('Rader med fel') ?></h3>
            <ul class="import-errors">
                <?php foreach ($preview['errors'] as $row => $error): ?>
                    <li><?= t('Rad {row}', ['row' => (int) $row]) ?>: <?= h($error) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($preview['events']): ?>
            <?php if ($duplicates > 0): ?>
                <label class="checkbox">
                    <input type="checkbox" name="skip_duplicates" value="1" checked>
                    <?= t('Hoppa över {count} händelser som redan finns (samma titel och start)', ['count' => $duplicates]) ?>
                </label>
            <?php endif; ?>

            <div class="form-actions">
                <a href="<?= h(url('calendar_events.php')) ?>" class="btn"><?= t('Avbryt') ?></a>
                <button type="submit" class="btn btn-primary"><?= t('Importera till kalendern') ?></button>
            </div>
        <?php endif; ?>
    </form>
<?php endif; ?>

<div class="grid-2">
    <form method="post" enctype="multipart/form-data" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="preview">

        <h3><?= t('Importera från Excel') ?></h3>
        <p class="hint">
            <?= t('Kolumner: Titel, Datum, Starttid, Slutdatum, Sluttid och Beskrivning. Bara titel och datum krävs. Utan starttid blir det en heldagshändelse.') ?>
            <a href="<?= h(url('calendar_events.php', ['template' => 'xlsx'])) ?>"><?= t('Ladda ner mall') ?></a>
        </p>

        <label for="import-file"><?= t('Fil (.xlsx eller .csv)') ?></label>
        <input type="file" id="import-file" name="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Förhandsgranska') ?></button>
        </div>
    </form>

    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">

        <h3><?= t('Lägg till en händelse') ?></h3>

        <label for="event-title"><?= t('Titel') ?></label>
        <input type="text" id="event-title" name="title" maxlength="200" required placeholder="<?= h(t('T.ex. Patchdag servrar')) ?>">

        <div class="row">
            <div>
                <label for="event-date"><?= t('Datum') ?></label>
                <input type="date" id="event-date" name="date" required>
            </div>
            <div>
                <label for="event-end-date"><?= t('Slutdatum') ?></label>
                <input type="date" id="event-end-date" name="end_date">
            </div>
        </div>

        <div class="row">
            <div>
                <label for="event-start"><?= t('Starttid') ?></label>
                <input type="time" id="event-start" name="start_time">
            </div>
            <div>
                <label for="event-end"><?= t('Sluttid') ?></label>
                <input type="time" id="event-end" name="end_time">
            </div>
        </div>
        <p class="hint"><?= t('Utan starttid blir det en heldagshändelse.') ?></p>

        <label for="event-description"><?= t('Beskrivning') ?></label>
        <textarea id="event-description" name="description" rows="3" maxlength="2000"></textarea>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Lägg till') ?></button>
        </div>
    </form>
</div>

<div class="card table-wrap">
    <h3><?= t('Kommande händelser') ?></h3>

    <?php if (!$upcoming): ?>
        <p class="muted"><?= t('Inga kommande händelser.') ?></p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('När') ?></th>
                    <th><?= t('Titel') ?></th>
                    <th><?= t('Beskrivning') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($upcoming as $event): ?>
                    <tr>
                        <td class="nowrap"><?= h(CalendarEvents::formatRange($event)) ?></td>
                        <td><?= h($event['title']) ?></td>
                        <td class="muted small"><?= h(mb_strimwidth((string) $event['description'], 0, 80, '…')) ?></td>
                        <td class="nowrap">
                            <form method="post" class="confirm inline-form" data-confirm="<?= h(t('Ta bort händelsen "{title}"?', ['title' => $event['title']])) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $event['id'] ?>">
                                <button type="submit" class="btn btn-small btn-link"><?= t('Ta bort') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php if ($imports): ?>
    <div class="card table-wrap">
        <h3><?= t('Importer') ?></h3>
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Importerad') ?></th>
                    <th><?= t('Av') ?></th>
                    <th class="num"><?= t('Händelser') ?></th>
                    <th><?= t('Period') ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($imports as $import): ?>
                    <tr>
                        <td><?= h(format_datetime($import['created_at'])) ?></td>
                        <td><?= h((string) $import['created_by_name']) ?></td>
                        <td class="num"><?= (int) $import['events'] ?></td>
                        <td class="nowrap"><?= h(substr($import['first_at'], 0, 10) . ' – ' . substr($import['last_at'], 0, 10)) ?></td>
                        <td>
                            <form method="post" class="confirm inline-form" data-confirm="<?= h(t('Ta bort alla {count} händelser från den här importen?', ['count' => (int) $import['events']])) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete_import">
                                <input type="hidden" name="import_id" value="<?= h($import['import_id']) ?>">
                                <button type="submit" class="btn btn-small btn-link"><?= t('Ta bort importen') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php layout_footer(); ?>
