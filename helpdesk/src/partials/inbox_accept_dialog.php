<?php
/**
 * Dialog för att ta emot ett ärende från inkorgen. Operatören sätter
 * kategorier och prioritet innan ärendet skapas. Används på inkorgen och ärendesidan.
 */
$acceptCategories = DB::all('SELECT id, name FROM categories WHERE is_active = 1 ORDER BY sort_order, name');
?>
<dialog id="inbox-accept-dialog" class="dialog">
    <form id="inbox-accept-form" class="form">
        <h3><?= t('Skapa ärende') ?></h3>
        <p class="muted small"><?= t('Välj kategori och prioritet. Användaren får sin bekräftelse när ärendet skapas.') ?></p>

        <input type="hidden" name="ticket_id" value="">
        <input type="hidden" name="assign" value="0">
        <input type="hidden" name="set_fields" value="1">

        <?php if ($acceptCategories): ?>
            <label><?= t('Kategorier') ?></label>
            <div class="inbox-accept-categories">
                <?php foreach ($acceptCategories as $category): ?>
                    <label class="checkbox">
                        <input type="checkbox" name="category_ids[]" value="<?= (int) $category['id'] ?>">
                        <?= h($category['name']) ?>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <label for="inbox-accept-priority"><?= t('Prioritet') ?></label>
        <select id="inbox-accept-priority" name="priority">
            <?php foreach (priority_labels() as $key => $label): ?>
                <option value="<?= h($key) ?>"><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>

        <div class="form-actions">
            <button type="button" class="btn inbox-accept-cancel"><?= t('Avbryt') ?></button>
            <button type="submit" class="btn btn-primary inbox-accept-submit"><?= t('Skapa ärende') ?></button>
        </div>
    </form>
</dialog>
