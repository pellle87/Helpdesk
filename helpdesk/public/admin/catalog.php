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

if (is_post()) {
    csrf_check();

    $id   = (int) ($_POST['id'] ?? 0);
    $data = [
        'group_name'  => mb_substr(trim((string) ($_POST['group_name'] ?? '')), 0, 100),
        'name'        => mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 150),
        'description' => mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 500) ?: null,
        'needs_note'  => !empty($_POST['needs_note']) ? 1 : 0,
        'note_label'  => mb_substr(trim((string) ($_POST['note_label'] ?? '')), 0, 150) ?: null,
        'max_qty'     => max(1, (int) ($_POST['max_qty'] ?? 1)),
        'sort_order'  => (int) ($_POST['sort_order'] ?? 0),
        'is_active'   => !empty($_POST['is_active']) ? 1 : 0,
    ];

    if ($data['group_name'] === '' || $data['name'] === '') {
        $errors[] = t('Grupp och namn måste fyllas i.');
        $item     = array_merge($item ?? [], $data, ['id' => $id]);
    } else {
        if ($id > 0) {
            DB::update('catalog_items', $data, 'id = :id', ['id' => $id]);
            flash('success', t('Artikeln är sparad.'));
        } else {
            DB::insert('catalog_items', $data);
            flash('success', t('Artikeln är skapad.'));
        }

        redirect('admin/catalog.php');
    }
}

$items  = Catalog::all();
$groups = array_column(Catalog::groupNames(), 'group_name');
$item   = $item ?? [
    'id' => 0, 'group_name' => '', 'name' => '', 'description' => '', 'needs_note' => 0,
    'note_label' => '', 'max_qty' => 5, 'sort_order' => 100, 'is_active' => 1,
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
                            <a href="<?= h(url('admin/catalog.php', ['edit' => $row['id']])) ?>"><?= h($row['name']) ?></a>
                            <div class="small muted"><?= h($row['description'] ?? '') ?></div>
                        </td>
                        <td class="num"><?= (int) $row['max_qty'] ?></td>
                        <td><?= $row['needs_note'] ? h($row['note_label'] ?: t('Ja')) : '' ?></td>
                        <td><?= $row['is_active'] ? t('Ja') : t('Nej') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <form method="post" class="card form" action="<?= h(url('admin/catalog.php', $item['id'] ? ['edit' => $item['id']] : [])) ?>">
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

        <label class="checkbox">
            <input type="checkbox" name="needs_note" value="1" <?= $item['needs_note'] ? 'checked' : '' ?>>
            <?= t('Beställaren måste fylla i en text') ?>
        </label>

        <label for="note_label"><?= t('Rubrik för texten') ?></label>
        <input type="text" id="note_label" name="note_label" value="<?= h($item['note_label'] ?? '') ?>" placeholder="<?= t('t.ex. System och roll') ?>">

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
</div>

<?php layout_footer(); ?>
