<?php
/**
 * Administration: grupper, chefer och behörigheter till Beställ och Rapporter.
 */
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/admin_nav.php';

Auth::requireAdmin();

// Gamla länkar (?edit=) går till gruppens egen sida
if (!empty($_GET['edit'])) {
    redirect('admin/group.php', ['id' => (int) $_GET['edit']]);
}

$errors = [];

if (is_post()) {
    csrf_check();

    $action = (string) ($_POST['action'] ?? '');

    // Regler: fält på kontot i Entra ID ger medlemskap i en grupp
    if ($action === 'entra_rules') {
        $rows = [];

        foreach ((array) ($_POST['rule_attribute'] ?? []) as $i => $attribute) {
            $rows[] = [
                'attribute' => (string) $attribute,
                'value'     => (string) ($_POST['rule_value'][$i] ?? ''),
                'group_id'  => (int) ($_POST['rule_group'][$i] ?? 0),
            ];
        }

        EntraGroupRules::save($rows);
        flash('success', t('Reglerna är sparade. De gäller från nästa inloggning.'));
        redirect('admin/groups.php');
    }

    // Bolag och deras leveransadresser (bolagen blir grupper)
    if ($action === 'companies') {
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
        redirect('admin/groups.php');
    }

    // Ny grupp: namn och beskrivning, sedan vidare till gruppens sida
    if ($action === 'create_group') {
        try {
            $savedId = Groups::save(null, $_POST, [], []);

            flash('success', t('Gruppen är skapad. Lägg till användare nedan.'));
            redirect('admin/group.php', ['id' => $savedId]);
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

layout_header(t('Grupper/bolag'), 'admin');
admin_nav('groups');
?>

<div class="page-head">
    <h1><?= t('Grupper/bolag') ?></h1>
</div>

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
                            <td colspan="4" class="muted"><?= t('Inga grupper ännu.') ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($groups as $row): ?>
                        <?php $rowIsCompany = Groups::isCompany($row['name']); ?>
                        <tr class="group-row" data-group-url="<?= h(url('admin/group.php', ['id' => $row['id'], 'modal' => 1])) ?>">
                            <td>
                                <a href="<?= h(url('admin/group.php', ['id' => $row['id']])) ?>"><?= h($row['name']) ?></a>
                                <?php if ($rowIsCompany): ?>
                                    <span class="badge"><?= t('Bolag') ?></span>
                                <?php endif; ?>
                                <?php if ($row['description']): ?>
                                    <div class="muted small"><?= h($row['description']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="num"><?= $rowIsCompany ? (int) $row['manager_count'] : '–' ?></td>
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

                                // Bara bolag har chefer
                                if (!$rights || !$rowIsCompany) {
                                    $rights = ['–'];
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
        <!-- Ny grupp -->
        <form method="post" class="card form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_group">

            <h3><?= t('Ny grupp') ?></h3>
            <p class="hint"><?= t('T.ex. en avdelning eller ett team. Bolag läggs till under Bolag och leveransadresser.') ?></p>

            <label for="name"><?= t('Namn') ?></label>
            <input type="text" id="name" name="name" value="<?= h($_POST['name'] ?? '') ?>" maxlength="100" required>

            <label for="description"><?= t('Beskrivning') ?></label>
            <input type="text" id="description" name="description" value="<?= h($_POST['description'] ?? '') ?>" maxlength="255">

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= t('Skapa grupp') ?></button>
            </div>
        </form>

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

        <!-- Bolag och leveransadresser -->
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

<?php if (Modules::enabled('m365')): ?>
<!-- Regler: fält i Entra ID ger grupper -->
<?php
$entraRules      = EntraGroupRules::all();
$entraAttributes = EntraGroupRules::attributes();
$ruleGroups      = Groups::all();
?>
<form method="post" class="card form entra-rules">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="entra_rules">

    <h3><?= t('Grupper från Entra ID') ?></h3>
    <p class="hint"><?= t('Vid inloggning med Microsoft 365 hamnar användaren i gruppen om fältet på kontot har värdet (skiftläget spelar ingen roll). Byts värdet flyttas användaren. Grupper som lagts till för hand rörs inte.') ?></p>

    <?php if (!M365Login::enabled()): ?>
        <p class="alert alert-warning"><?= t('Inloggning med Microsoft 365 är avstängd, så reglerna används inte än.') ?></p>
    <?php endif; ?>

    <div id="rule-rows">
        <?php foreach ($entraRules as $rule): ?>
            <div class="rule-row">
                <select name="rule_attribute[]" aria-label="<?= h(t('Fält')) ?>">
                    <?php foreach ($entraAttributes as $key => $label): ?>
                        <option value="<?= h($key) ?>" <?= $key === $rule['attribute'] ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="text" name="rule_value[]" value="<?= h($rule['value']) ?>" maxlength="255" aria-label="<?= h(t('Värde')) ?>" placeholder="<?= h(t('Värde, t.ex. Ekonomi')) ?>">
                <select name="rule_group[]" aria-label="<?= h(t('Grupp')) ?>">
                    <?php foreach ($ruleGroups as $group): ?>
                        <option value="<?= (int) $group['id'] ?>" <?= (int) $group['id'] === (int) $rule['group_id'] ? 'selected' : '' ?>><?= h($group['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="rule-remove" aria-label="<?= h(t('Ta bort')) ?>" title="<?= h(t('Ta bort')) ?>">&times;</button>
            </div>
        <?php endforeach; ?>
    </div>

    <template id="rule-row-template">
        <div class="rule-row">
            <select name="rule_attribute[]" aria-label="<?= h(t('Fält')) ?>">
                <?php foreach ($entraAttributes as $key => $label): ?>
                    <option value="<?= h($key) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="rule_value[]" value="" maxlength="255" aria-label="<?= h(t('Värde')) ?>" placeholder="<?= h(t('Värde, t.ex. Ekonomi')) ?>">
            <select name="rule_group[]" aria-label="<?= h(t('Grupp')) ?>">
                <?php foreach ($ruleGroups as $group): ?>
                    <option value="<?= (int) $group['id'] ?>"><?= h($group['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button" class="rule-remove" aria-label="<?= h(t('Ta bort')) ?>" title="<?= h(t('Ta bort')) ?>">&times;</button>
        </div>
    </template>

    <?php if ($ruleGroups): ?>
        <button type="button" class="btn btn-small" id="rule-add"><?= t('+ Lägg till regel') ?></button>
    <?php else: ?>
        <p class="muted"><?= t('Skapa en grupp först.') ?></p>
    <?php endif; ?>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><?= t('Spara regler') ?></button>
    </div>
</form>
<?php endif; ?>

<!-- En grupp öppnas här i stället för på en egen sida -->
<dialog id="group-dialog" class="dialog group-dialog" aria-label="<?= h(t('Grupp')) ?>">
    <div class="group-dialog-body"></div>
</dialog>

<?php layout_footer(); ?>
