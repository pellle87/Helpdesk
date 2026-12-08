<?php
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
