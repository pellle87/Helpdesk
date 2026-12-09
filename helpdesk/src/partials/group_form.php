<?php
/**
 * Formulär för en grupp. Används på gruppens sida och i rutan på Grupper.
 * Kräver $group, $groupId, $isCompany, $managers, $members, $action och $modal.
 */
?>
<div class="grid-2-1">
    <form method="post" class="card form" action="<?= h($action) ?>">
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
            <?php if ($modal): ?>
                <button type="button" class="btn group-dialog-close"><?= t('Avbryt') ?></button>
            <?php else: ?>
                <a href="<?= h(url('admin/groups.php')) ?>" class="btn"><?= t('Tillbaka') ?></a>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
        </div>
    </form>

    <div>
        <div class="card group-overview">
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
            <form method="post" class="card form confirm" action="<?= h($action) ?>" data-confirm="<?= t('Ta bort gruppen?') ?>">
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

