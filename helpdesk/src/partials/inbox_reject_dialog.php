<?php
/**
 * Dialog för att avvisa ett ärende i inkorgen. Används på inkorgen och ärendesidan.
 */
?>
<dialog id="inbox-reject-dialog" class="dialog">
    <form id="inbox-reject-form" class="form">
        <h3><?= t('Avvisa ärendet') ?></h3>
        <p class="muted small"><?= t('Ärendet stängs och användaren får ditt meddelande på mail.') ?></p>

        <input type="hidden" name="ticket_id" value="">

        <label for="inbox-reject-code"><?= t('Orsak') ?></label>
        <select id="inbox-reject-code" name="resolution_code" required>
            <?php foreach (Inbox::rejectReasons() as $code => $label): ?>
                <option value="<?= h($code) ?>"><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="inbox-reject-text"><?= t('Meddelande till användaren') ?></label>
        <textarea id="inbox-reject-text" name="resolution_text" rows="4" required></textarea>

        <div class="form-actions">
            <button type="button" class="btn inbox-reject-cancel"><?= t('Avbryt') ?></button>
            <button type="submit" class="btn btn-danger"><?= t('Avvisa ärendet') ?></button>
        </div>
    </form>
</dialog>
