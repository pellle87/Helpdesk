<?php
/**
 * Administration: beställningskatalog.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

$editId = (int) ($_GET['edit'] ?? 0);
$item   = $editId ? Catalog::find($editId) : null;
$errors = [];

if (is_post() && ($_POST['action'] ?? '') === 'companies') {
    csrf_check();

    $rows = [];

    foreach ((array) ($_POST['company_name'] ?? []) as $i => $name) {
        $rows[] = [
            'name'      => $name,
            'old'       => $_POST['company_old'][$i] ?? '',
            'addresses' => $_POST['company_addr'][$i] ?? '',
        ];
    }

    Catalog::saveCompanyRows($rows);
    flash('success', t('Bolagen är sparade.'));

    redirect('admin/catalog.php');
}

if (is_post() && ($_POST['action'] ?? '') === 'groups') {
    csrf_check();

    // Redigera katalog: ta bort en oanvänd kategori
    if (!empty($_POST['delete_group'])) {
        Catalog::deleteGroup((int) $_POST['delete_group'])
            ? flash('success', t('Kategorin är borttagen.'))
            : flash('error', t('Kategorin har artiklar och kan inte tas bort.'));

        redirect('admin/catalog.php');
    }

    // Ordning och namn
    Catalog::saveGroups((array) ($_POST['order'] ?? []), (array) ($_POST['names'] ?? []));

    // Ny kategori
    $newGroup = trim((string) ($_POST['new_group'] ?? ''));

    if ($newGroup !== '') {
        Catalog::ensureGroup($newGroup);
    }

    flash('success', t('Katalogen är sparad.'));
    redirect('admin/catalog.php');
}

if (is_post()) {
    csrf_check();

    $id   = (int) ($_POST['id'] ?? 0);
    $data = [
        'group_name'  => mb_substr(trim((string) ($_POST['group_name'] ?? '')), 0, 100),
        'name'        => mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 150),
        'description' => mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 500) ?: null,
        'fields'      => Catalog::fieldsFromRequest(
            (array) ($_POST['field_label'] ?? []),
            (array) ($_POST['field_required'] ?? [])
        ),
        'needs_note'  => 0,
        'note_label'  => null,
        'max_qty'     => max(1, (int) ($_POST['max_qty'] ?? 1)),
        'sort_order'  => (int) ($_POST['sort_order'] ?? 0),
        'is_active'   => !empty($_POST['is_active']) ? 1 : 0,
    ];

    try {
        $data['product_url'] = Catalog::cleanUrl((string) ($_POST['product_url'] ?? ''));
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }

    if ($data['group_name'] === '' || $data['name'] === '') {
        $errors[] = t('Grupp och namn måste fyllas i.');
    }

    if ($errors) {
        $item = array_merge($item ?? [], $data, ['id' => $id, 'product_url' => (string) ($_POST['product_url'] ?? '')]);
    } else {
        Catalog::ensureGroup($data['group_name']);

        $previous = $id > 0 ? Catalog::find($id) : null;

        if ($id > 0) {
            DB::update('catalog_items', $data, 'id = :id', ['id' => $id]);
            flash('success', t('Artikeln är sparad.'));
        } else {
            $id = (int) DB::insert('catalog_items', $data);
            flash('success', t('Artikeln är skapad.'));
        }

        // Bild: uppladdad fil går före, annars hämtas den från länken när länken är ny eller ändrad
        try {
            if (!empty($_FILES['image']) && ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                Catalog::uploadImage($id, $_FILES['image']);
            } elseif (!empty($_POST['remove_image'])) {
                Catalog::removeImage($id);
            } elseif ($data['product_url'] !== null) {
                $changed = !$previous || $previous['product_url'] !== $data['product_url'];

                if ($changed || empty($previous['image_file']) || !empty($_POST['refetch_image'])) {
                    Catalog::fetchImage($id);
                    flash('success', t('Produktbilden är hämtad från länken.'));
                }
            }
        } catch (Throwable $e) {
            flash('error', t('Artikeln är sparad men bilden kunde inte hämtas: {error}', ['error' => $e->getMessage()]));
        }

        redirect('admin/catalog.php', ['edit' => $id]);
    }
}

$items       = Catalog::all();
$groupsInfo  = Catalog::groups();
$groups = array_column(Catalog::groupNames(), 'group_name');
$item   = $item ?? [
    'id' => 0, 'group_name' => '', 'name' => '', 'description' => '', 'needs_note' => 0,
    'note_label' => '', 'max_qty' => 5, 'sort_order' => 100, 'is_active' => 1,
    'product_url' => '', 'image_file' => null,
];

layout_header(t('Beställningskatalog'), 'admin');
admin_nav('catalog');
?>

<div class="page-head">
    <h1><?= t('Beställningskatalog') ?></h1>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<div class="grid-2-1">
    <div class="card table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Grupp') ?></th>
                    <th><?= t('Artikel') ?></th>
                    <th class="num"><?= t('Sortering') ?></th>
                    <th class="num"><?= t('Max') ?></th>
                    <th><?= t('Kräver text') ?></th>
                    <th><?= t('Aktiv') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $row): ?>
                    <tr class="clickable <?= $row['is_active'] ? '' : 'inactive' ?>" data-href="<?= h(url('admin/catalog.php', ['edit' => $row['id']])) ?>">
                        <td class="muted"><?= h($row['group_name']) ?></td>
                        <td>
                            <?php if (!empty($row['image_file'])): ?>
                                <img src="<?= h(Catalog::imageUrl($row)) ?>" alt="" class="catalog-thumb-small">
                            <?php endif; ?>
                            <a href="<?= h(url('admin/catalog.php', ['edit' => $row['id']])) ?>"><?= h($row['name']) ?></a>
                            <div class="small muted"><?= h($row['description'] ?? '') ?></div>
                        </td>
                        <td class="num"><?= (int) $row['sort_order'] ?></td>
                        <td class="num"><?= (int) $row['max_qty'] ?></td>
                        <td><?= h(implode(', ', array_column(Catalog::fields($row), 'label'))) ?></td>
                        <td><?= $row['is_active'] ? t('Ja') : t('Nej') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="stack">
    <form method="post" class="card form" enctype="multipart/form-data" action="<?= h(url('admin/catalog.php', $item['id'] ? ['edit' => $item['id']] : [])) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">

        <h3><?= $item['id'] ? t('Redigera artikel') : t('Ny artikel') ?></h3>

        <label for="group_name"><?= t('Grupp') ?></label>
        <input type="text" id="group_name" name="group_name" value="<?= h($item['group_name']) ?>" required
               class="combo" autocomplete="off" data-options="<?= h(json_encode(array_values($groups), JSON_UNESCAPED_UNICODE)) ?>"
               placeholder="<?= t('Välj eller skriv en ny grupp') ?>">

        <label for="name"><?= t('Namn') ?></label>
        <input type="text" id="name" name="name" value="<?= h($item['name']) ?>" required>

        <label for="description"><?= t('Beskrivning') ?></label>
        <input type="text" id="description" name="description" value="<?= h($item['description'] ?? '') ?>">

        <label for="product_url"><?= t('Länk till produktsida') ?></label>
        <input type="text" inputmode="url" id="product_url" name="product_url" value="<?= h($item['product_url'] ?? '') ?>"
               placeholder="https://www.atea.se/eshop/product/...">
        <p class="hint"><?= t('Användarna kan klicka på länken för att läsa om artikeln. Produktbilden hämtas automatiskt från sidan.') ?></p>

        <label><?= t('Bild') ?></label>
        <div class="catalog-image-edit">
            <?php if (!empty($item['image_file'])): ?>
                <img src="<?= h(Catalog::imageUrl($item)) ?>" alt="" class="catalog-thumb">
            <?php endif; ?>
            <div class="stack-small">
                <input type="file" name="image" accept="image/png,image/jpeg,image/gif,image/webp">
                <?php if (!empty($item['product_url'])): ?>
                    <label class="checkbox">
                        <input type="checkbox" name="refetch_image" value="1">
                        <?= t('Hämta bilden från länken igen') ?>
                    </label>
                <?php endif; ?>
                <?php if (!empty($item['image_file'])): ?>
                    <label class="checkbox">
                        <input type="checkbox" name="remove_image" value="1">
                        <?= t('Ta bort bilden') ?>
                    </label>
                <?php endif; ?>
            </div>
        </div>

        <div class="row">
            <div>
                <label for="max_qty"><?= t('Max antal') ?></label>
                <input type="number" id="max_qty" name="max_qty" value="<?= (int) $item['max_qty'] ?>" min="1">
            </div>
            <div>
                <label for="sort_order"><?= t('Sortering') ?></label>
                <input type="number" id="sort_order" name="sort_order" value="<?= (int) $item['sort_order'] ?>">
            </div>
        </div>

        <label><?= t('Textfält att fylla i') ?></label>
        <p class="hint"><?= t('T.ex. Namn och Domän för en e-postadress. Lämna tomt om inget behövs.') ?></p>
        <div class="catalog-fields">
            <?php $fieldRows = Catalog::fields($item) ?: [['label' => '', 'required' => true]]; ?>
            <?php foreach ($fieldRows as $index => $field): ?>
                <div class="catalog-field">
                    <input type="text" name="field_label[]" value="<?= h($field['label']) ?>" maxlength="100" placeholder="<?= t('Rubrik, t.ex. Namn') ?>">
                    <label class="checkbox">
                        <input type="checkbox" name="field_required[<?= $index ?>]" value="1" <?= $field['required'] ? 'checked' : '' ?>>
                        <?= t('Obligatoriskt') ?>
                    </label>
                    <button type="button" class="icon-btn catalog-field-remove" title="<?= t('Ta bort') ?>" aria-label="<?= t('Ta bort') ?>">&times;</button>
                </div>
            <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-small catalog-field-add"><?= t('+ Lägg till textfält') ?></button>

        <label class="checkbox">
            <input type="checkbox" name="is_active" value="1" <?= $item['is_active'] ? 'checked' : '' ?>>
            <?= t('Visas på beställningssidan') ?>
        </label>

        <div class="form-actions">
            <?php if ($item['id']): ?>
                <a href="<?= h(url('admin/catalog.php')) ?>" class="btn"><?= t('Ny artikel') ?></a>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
        </div>
    </form>

    <form method="post" class="card form catalog-groups">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="groups">
        <!-- Enter i ett fält ska spara, inte ta bort -->
        <button type="submit" class="default-submit" tabindex="-1" aria-hidden="true"><?= t('Spara') ?></button>

        <h3><?= t('Redigera katalog') ?></h3>
        <p class="hint"><?= t('Ordningen på kategorierna på beställningssidan. Dra eller använd pilarna, och ändra namn direkt i listan. Kategorier utan artiklar kan tas bort.') ?></p>

        <?php if ($groupsInfo): ?>
            <ul class="sortable-list">
                <?php foreach ($groupsInfo as $group): ?>
                    <li draggable="true">
                        <span class="drag-handle" aria-hidden="true">&#8942;&#8942;</span>
                        <input type="hidden" name="order[]" value="<?= (int) $group['id'] ?>">
                        <input type="text" name="names[<?= (int) $group['id'] ?>]" value="<?= h($group['name']) ?>"
                               maxlength="100" required aria-label="<?= t('Namn') ?>">
                        <span class="muted small nowrap" title="<?= t('Antal artiklar') ?>">
                            <?= (int) $group['item_count'] === 1 ? t('1 artikel') : t('{count} artiklar', ['count' => (int) $group['item_count']]) ?>
                        </span>
                        <span class="column-move">
                            <button type="button" class="icon-btn move-up" title="<?= t('Flytta upp') ?>">&#8593;</button>
                            <button type="button" class="icon-btn move-down" title="<?= t('Flytta ner') ?>">&#8595;</button>
                        </span>
                        <?php if ((int) $group['item_count'] === 0): ?>
                            <button type="submit" name="delete_group" value="<?= (int) $group['id'] ?>" formnovalidate
                                    class="icon-btn danger" title="<?= t('Ta bort oanvänd kategori') ?>"
                                    data-confirm="<?= t('Ta bort kategorin?') ?>">&#128465;</button>
                        <?php else: ?>
                            <span class="icon-btn placeholder" aria-hidden="true"></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <label for="new_group"><?= t('Ny kategori') ?></label>
        <input type="text" id="new_group" name="new_group" maxlength="100" placeholder="<?= t('t.ex. Mobiltelefoni') ?>">

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Spara katalog') ?></button>
        </div>
    </form>

    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="companies">

        <h3><?= t('Bolag och leveransadresser') ?></h3>
        <p class="hint">
            <?= t('Finns det bolag här måste beställaren välja ett. Är listan tom visas inget val. Varje bolag blir också en grupp, och nya grupper blir bolag. Lägg till flera leveransadresser per bolag, en per rad. Beställaren väljer sedan bland bolagets adresser.') ?>
        </p>

        <?php $addressMap = Catalog::addressMap(); ?>
        <div id="company-rows">
            <?php foreach (Catalog::companies() as $company): ?>
                <div class="company-row">
                    <input type="hidden" name="company_old[]" value="<?= h($company) ?>">
                    <label><?= t('Bolag') ?></label>
                    <input type="text" name="company_name[]" value="<?= h($company) ?>" maxlength="150">
                    <label><?= t('Leveransadresser (en per rad)') ?></label>
                    <textarea name="company_addr[]" rows="3" placeholder="<?= h(t('Gata 1, 123 45 Ort')) ?>"><?= h(implode("\n", $addressMap[$company] ?? [])) ?></textarea>
                </div>
            <?php endforeach; ?>
        </div>

        <template id="company-row-template">
            <div class="company-row">
                <input type="hidden" name="company_old[]" value="">
                <label><?= t('Bolag') ?></label>
                <input type="text" name="company_name[]" value="" maxlength="150" placeholder="<?= h(t('t.ex. Företaget AB')) ?>">
                <label><?= t('Leveransadresser (en per rad)') ?></label>
                <textarea name="company_addr[]" rows="3" placeholder="<?= h(t('Gata 1, 123 45 Ort')) ?>"></textarea>
            </div>
        </template>

        <p class="hint"><?= t('Töm namnet för att ta bort ett bolag ur listan (gruppen finns kvar).') ?></p>
        <button type="button" class="btn btn-small" id="company-add"><?= t('+ Lägg till bolag') ?></button>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Spara bolag') ?></button>
        </div>
    </form>
    </div>
</div>

<?php layout_footer(); ?>
