<?php
/**
 * Administration: grupper, chefer och behörigheter till Beställ och Rapporter.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

$editId = (int) ($_GET['edit'] ?? 0);
$group  = $editId ? Groups::find($editId) : null;
$errors = [];

/**
 * Personväljare: chips med dolda fält och sökning bland användarna.
 */
function user_select(string $name, array $people, string $placeholder): void
{
    ?>
    <div class="user-select" data-name="<?= h($name) ?>">
        <div class="user-select-chips">
            <?php foreach ($people as $person): ?>
                <span class="tag user-chip" title="<?= h($person['email']) ?>">
                    <?= h($person['name']) ?>
                    <input type="hidden" name="<?= h($name) ?>" value="<?= (int) $person['id'] ?>">
                    <button type="button" class="chip-remove" aria-label="<?= h(t('Ta bort')) ?>">&times;</button>
                </span>
            <?php endforeach; ?>
        </div>
        <input type="text" class="user-select-input" autocomplete="off" placeholder="<?= h($placeholder) ?>">
        <ul class="autocomplete-list user-select-results" hidden></ul>
    </div>
    <?php
}

if (is_post()) {
    csrf_check();

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'delete' && $group) {
        Groups::delete((int) $group['id']);
        flash('success', t('Gruppen är borttagen.'));
        redirect('admin/groups.php');
    }

    if ($action === 'save_group') {
        try {
            $savedId = Groups::save(
                $group ? (int) $group['id'] : null,
                $_POST,
                (array) ($_POST['member_ids'] ?? []),
                (array) ($_POST['manager_ids'] ?? [])
            );

            flash('success', t('Gruppen är sparad.'));
            redirect('admin/groups.php', ['edit' => $savedId]);
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    }

    if ($action === 'direct') {
        Groups::saveDirectSettings(!empty($_POST['order_approval']), !empty($_POST['managers_see_tickets']));
        flash('success', t('Inställningarna är sparade.'));
        redirect('admin/groups.php');
    }

    if ($action === 'access') {
        foreach (Access::PERMISSIONS as $permission) {
            Access::saveGrants(
                $permission,
                (array) ($_POST['groups'][$permission] ?? []),
                (array) ($_POST['users'][$permission] ?? [])
            );
        }

        flash('success', t('Behörigheterna är sparade.'));
        redirect('admin/groups.php');
    }
}

$groups       = Groups::all();
$groupOptions = Groups::options();
$form         = $group ?? ['id' => 0, 'name' => '', 'description' => '', 'order_approval' => 0, 'managers_see_tickets' => 0];

layout_header(t('Grupper'), 'admin');
admin_nav('groups');
?>

<h1><?= t('Grupper och behörigheter') ?></h1>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<div class="grid-2-1">
    <div>
        <div class="card table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th><?= t('Grupp eller bolag') ?></th>
                        <th class="num"><?= t('Antal chefer') ?></th>
                        <th class="num"><?= t('Antal medlemmar') ?></th>
                        <th><?= t('Cheferna får') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$groups): ?>
                        <tr>
                            <td colspan="4" class="muted"><?= t('Inga grupper ännu. Skapa t.ex. en grupp per bolag med bolagets chefer och anställda.') ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($groups as $row): ?>
                        <tr class="<?= (int) $row['id'] === $editId ? 'selected' : '' ?>">
                            <td>
                                <a href="<?= h(url('admin/groups.php', ['edit' => $row['id']])) ?>"><?= h($row['name']) ?></a>
                                <?php if ($row['description']): ?>
                                    <div class="muted small"><?= h($row['description']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="num"><?= (int) $row['manager_count'] ?></td>
                            <td class="num"><?= (int) $row['member_count'] ?></td>
                            <td class="small">
                                <?php
                                $rights = [];

                                if ($row['managers_see_tickets']) {
                                    $rights[] = t('se medlemmarnas ärenden');
                                }
                                if ($row['order_approval']) {
                                    $rights[] = t('godkänna beställningar');
                                }

                                if (!$rights) {
                                    $rights[] = '–';
                                }
                                ?>
                                <?= h(implode(', ', $rights)) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Behörigheter -->
        <form method="post" class="card form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="access">

            <h3><?= t('Behörigheter') ?></h3>

            <?php foreach (Access::labels() as $permission => $label): ?>
                <?php $grants = Access::grants($permission); ?>
                <fieldset class="access-block">
                    <legend><?= h($label) ?></legend>
                    <p class="hint">
                        <?php if ($permission === 'order'): ?>
                            <?= t('Utan val ser alla Beställ. Väljer du grupper eller personer ser bara de sidan. Operatörer ser den alltid.') ?>
                        <?php else: ?>
                            <?= t('Administratörer ser alltid rapporterna. Chefer och användare som får tillgång ser bara sina medarbetares ärenden.') ?>
                        <?php endif; ?>
                    </p>

                    <?php if ($groupOptions): ?>
                        <div class="group-checks">
                            <?php foreach ($groupOptions as $groupId => $groupName): ?>
                                <label class="checkbox">
                                    <input type="checkbox" name="groups[<?= $permission ?>][]" value="<?= $groupId ?>"
                                        <?= in_array($groupId, $grants['groups'], true) ? 'checked' : '' ?>>
                                    <?= h($groupName) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <label><?= t('Enskilda personer') ?></label>
                    <?php user_select('users[' . $permission . '][]', $grants['users'], t('Sök namn eller e-post')); ?>
                </fieldset>
            <?php endforeach; ?>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= t('Spara behörigheter') ?></button>
            </div>
        </form>
    </div>

    <div>
        <!-- Ny eller vald grupp -->
        <form method="post" class="card form" action="<?= h(url('admin/groups.php', $form['id'] ? ['edit' => $form['id']] : [])) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_group">

            <h3><?= $form['id'] ? t('Redigera grupp') : t('Ny grupp') ?></h3>

            <label for="name"><?= t('Namn') ?></label>
            <p class="hint"><?= t('T.ex. ett bolag, en avdelning eller ett team.') ?></p>
            <input type="text" id="name" name="name" value="<?= h($_POST['name'] ?? $form['name']) ?>" maxlength="100" required>

            <label for="description"><?= t('Beskrivning') ?></label>
            <input type="text" id="description" name="description" value="<?= h($_POST['description'] ?? (string) $form['description']) ?>" maxlength="255">

            <label><?= t('Chefer') ?></label>
            <p class="hint"><?= t('En eller flera. Inställningarna nedan gäller alla gruppens chefer.') ?></p>
            <?php user_select('manager_ids[]', $form['id'] ? Groups::people((int) $form['id'], true) : [], t('Sök namn eller e-post')); ?>

            <label><?= t('Medlemmar') ?></label>
            <p class="hint"><?= t('De anställda som cheferna ansvarar för.') ?></p>
            <?php user_select('member_ids[]', $form['id'] ? Groups::people((int) $form['id'], false) : [], t('Sök namn eller e-post')); ?>

            <label class="checkbox">
                <input type="checkbox" name="managers_see_tickets" value="1" <?= $form['managers_see_tickets'] ? 'checked' : '' ?>>
                <?= t('Cheferna ser medlemmarnas ärenden') ?>
            </label>

            <label class="checkbox">
                <input type="checkbox" name="order_approval" value="1" <?= $form['order_approval'] ? 'checked' : '' ?>>
                <?= t('Medlemmarnas beställningar måste godkännas av en chef') ?>
            </label>

            <div class="form-actions">
                <?php if ($form['id']): ?>
                    <a href="<?= h(url('admin/groups.php')) ?>" class="btn"><?= t('Ny grupp') ?></a>
                <?php endif; ?>
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            </div>
        </form>

        <?php if ($form['id']): ?>
            <form method="post" class="card form" onsubmit="return confirm(<?= h(json_encode(t('Ta bort gruppen?'))) ?>);">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <p class="muted small"><?= t('Behörigheter och instruktioner kopplade till gruppen tas också bort.') ?></p>
                <button type="submit" class="btn btn-danger"><?= t('Ta bort gruppen') ?></button>
            </form>
        <?php endif; ?>

        <!-- Närmaste chef -->
        <form method="post" class="card form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="direct">

            <h3><?= t('Närmaste chef') ?></h3>
            <p class="hint"><?= t('Gäller användare som har en chef vald på sin användarsida (Administration > Användare).') ?></p>

            <label class="checkbox">
                <input type="checkbox" name="managers_see_tickets" value="1" <?= Groups::directSetting('managers_see_tickets') ? 'checked' : '' ?>>
                <?= t('Chefen ser sina medarbetares ärenden') ?>
            </label>

            <label class="checkbox">
                <input type="checkbox" name="order_approval" value="1" <?= Groups::directSetting('order_approval') ? 'checked' : '' ?>>
                <?= t('Beställningar måste godkännas av chefen') ?>
            </label>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            </div>
        </form>
    </div>
</div>

<?php layout_footer(); ?>
