<?php
/**
 * Administration: en grupp. Namn, beskrivning och användare.
 * Är gruppen ett bolag kan den även ha chefer och chefsinställningar.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

$group = Groups::find((int) ($_GET['id'] ?? 0));

if (!$group) {
    flash('error', t('Gruppen finns inte.'));
    redirect('admin/groups.php');
}

$groupId   = (int) $group['id'];
$isCompany = Groups::isCompany($group['name']);
$errors    = [];

// Öppnad i rutan på Grupper: tillbaka till listan efter Spara och Ta bort
$fromList = ($_GET['return'] ?? '') === 'list';
$modal    = !empty($_GET['modal']);

if (is_post()) {
    csrf_check();

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'delete') {
        Groups::delete($groupId);
        flash('success', t('Gruppen är borttagen.'));
        redirect('admin/groups.php');
    }

    if ($action === 'save') {
        try {
            Groups::save(
                $groupId,
                $_POST,
                (array) ($_POST['member_ids'] ?? []),
                $isCompany ? (array) ($_POST['manager_ids'] ?? []) : []
            );

            flash('success', t('Gruppen är sparad.'));

            if ($fromList) {
                redirect('admin/groups.php');
            }

            redirect('admin/group.php', ['id' => $groupId]);
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

$managers = Groups::people($groupId, true);
$members  = Groups::people($groupId, false);
$action   = url('admin/group.php', array_filter(['id' => $groupId, 'return' => ($fromList || $modal) ? 'list' : null]));

// Bara formuläret, till rutan på Grupper
if ($modal) {
    ?>
    <div class="group-dialog-head">
        <h3>
            <?= h($group['name']) ?>
            <?php if ($isCompany): ?>
                <span class="badge"><?= t('Bolag') ?></span>
            <?php endif; ?>
        </h3>
        <button type="button" class="group-dialog-close" aria-label="<?= h(t('Stäng')) ?>">&times;</button>
    </div>
    <?php
    require APP_ROOT . '/src/partials/group_form.php';
    exit;
}

layout_header($group['name'], 'admin');
admin_nav('groups');
?>

<div class="page-head">
    <div>
        <a href="<?= h(url('admin/groups.php')) ?>" class="back-link"><?= t('&larr; Grupper') ?></a>
        <h1>
            <?= h($group['name']) ?>
            <?php if ($isCompany): ?>
                <span class="badge"><?= t('Bolag') ?></span>
            <?php endif; ?>
        </h1>
    </div>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<?php require APP_ROOT . '/src/partials/group_form.php'; ?>

<?php layout_footer(); ?>
