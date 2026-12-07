<?php
/**
 * Administration: kategorier.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

if (is_post()) {
    csrf_check();

    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $name = trim((string) ($_POST['name'] ?? ''));

        if ($name !== '') {
            DB::insert('categories', [
                'name'       => mb_substr($name, 0, 100),
                'sort_order' => (int) ($_POST['sort_order'] ?? 0),
            ]);
            flash('success', t('Kategorin är skapad.'));
        }
    }

    if ($action === 'save') {
        foreach ((array) ($_POST['cat'] ?? []) as $id => $row) {
            $name = trim((string) ($row['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            DB::update('categories', [
                'name'       => mb_substr($name, 0, 100),
                'sort_order' => (int) ($row['sort_order'] ?? 0),
                'is_active'  => !empty($row['is_active']) ? 1 : 0,
            ], 'id = :id', ['id' => (int) $id]);
        }

        flash('success', t('Kategorierna är sparade.'));
    }

    redirect('admin/categories.php');
}

$categories = DB::all(
    'SELECT c.*, (SELECT COUNT(*) FROM tickets t WHERE t.category_id = c.id) AS ticket_count
     FROM categories c
     ORDER BY c.sort_order, c.name'
);

layout_header(t('Kategorier'), 'admin');
admin_nav('categories');
?>

<div class="page-head">
    <h1><?= t('Kategorier') ?></h1>
</div>

<div class="grid-2-1">
    <form method="post" class="card">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">

        <table class="table">
            <thead>
                <tr>
                    <th><?= t('Namn') ?></th>
                    <th><?= t('Sortering') ?></th>
                    <th><?= t('Aktiv') ?></th>
                    <th class="num"><?= t('Ärenden') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($categories as $category): ?>
                    <?php $id = (int) $category['id']; ?>
                    <tr>
                        <td><input type="text" name="cat[<?= $id ?>][name]" value="<?= h($category['name']) ?>"></td>
                        <td><input type="number" name="cat[<?= $id ?>][sort_order]" value="<?= (int) $category['sort_order'] ?>" class="input-small"></td>
                        <td><input type="checkbox" name="cat[<?= $id ?>][is_active]" value="1" <?= $category['is_active'] ? 'checked' : '' ?>></td>
                        <td class="num"><?= (int) $category['ticket_count'] ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Spara ändringar') ?></button>
        </div>
    </form>

    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">

        <h3><?= t('Ny kategori') ?></h3>

        <label for="name"><?= t('Namn') ?></label>
        <input type="text" id="name" name="name" required>

        <label for="sort_order"><?= t('Sortering') ?></label>
        <input type="number" id="sort_order" name="sort_order" value="100">

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= t('Skapa') ?></button>
        </div>
    </form>
</div>

<?php layout_footer(); ?>
