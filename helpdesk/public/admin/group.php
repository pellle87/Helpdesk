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
            redirect('admin/group.php', ['id' => $groupId]);
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

$managers = Groups::people($groupId, true);
$members  = Groups::people($groupId, false);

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

<div class="grid-2-1">
    <form method="post" class="card form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">

        <label for="name"><?= t('Namn') ?></label>
        <input type="text" id="name" name="name" value="<?= h($_POST['name'] ?? $group['name']) ?>" maxlength="100" required>
        <?php if ($isCompany): ?>
            <p class="hint"><?= t('Byter du namn byter bolaget också namn.') ?></p>
        <?php endif; ?>

        <label for="description"><?= t('Beskrivning') ?></label>
        <input type="text" id="description" name="description" value="<?= h($_POST['description'] ?? (string) $group['description']) ?>" maxlength="255">

        <?php if ($isCompany): ?>
            <label><?= t('Chefer') ?></label>
            <p class="hint"><?= t('En eller flera. Inställningarna nedan gäller alla bolagets chefer.') ?></p>
            <?php user_select('manager_ids[]', $managers, t('Sök namn eller e-post')); ?>
        <?php endif; ?>

        <label><?= $isCompany ? t('Anställda') : t('Användare') ?></label>
        <?php user_select('member_ids[]', $members, t('Sök namn eller e-post')); ?>

        <?php if ($isCompany): ?>
            <label class="checkbox">
                <input type="checkbox" name="managers_see_tickets" value="1" <?= $group['managers_see_tickets'] ? 'checked' : '' ?>>
                <?= t('Cheferna ser de anställdas ärenden') ?>
            </label>

            <label class="checkbox">
                <input type="checkbox" name="order_approval" value="1" <?= $group['order_approval'] ? 'checked' : '' ?>>
                <?= t('De anställdas beställningar måste godkännas av en chef') ?>
            </label>
        <?php else: ?>
            <p class="hint"><?= t('Chefer kan bara sättas på bolag. Gruppen används för behörigheter, t.ex. till Beställ, Rapporter och instruktioner.') ?></p>
        <?php endif; ?>

        <div class="form-actions">
            <a href="<?= h(url('admin/groups.php')) ?>" class="btn"><?= t('Tillbaka') ?></a>
            <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
        </div>
    </form>

    <div>
        <div class="card">
            <h3><?= t('Översikt') ?></h3>
            <?php if ($isCompany): ?>
                <p>
                    <strong><?= t('Chefer') ?>:</strong>
                    <?= $managers ? h(implode(', ', array_column($managers, 'name'))) : '–' ?>
                </p>
            <?php endif; ?>
            <p>
                <strong><?= $isCompany ? t('Anställda') : t('Användare') ?>:</strong>
                <?= count($members) ?>
            </p>
        </div>

        <?php if (!$isCompany): ?>
            <form method="post" class="card form confirm" data-confirm="<?= t('Ta bort gruppen?') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <p class="muted small"><?= t('Behörigheter och instruktioner kopplade till gruppen tas också bort.') ?></p>
                <button type="submit" class="btn btn-danger"><?= t('Ta bort gruppen') ?></button>
            </form>
        <?php else: ?>
            <div class="card">
                <p class="muted small"><?= t('Bolagets grupp tas bort genom att ta bort bolaget under Beställningskatalog.') ?></p>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php layout_footer(); ?>
