<?php
/**
 * Beställningssida. Skapar ett ärende av typen "Beställning" till operatörerna.
 */
require __DIR__ . '/../src/bootstrap.php';

$user   = Auth::requireLogin();
$groups = Catalog::grouped();

$errors = [];
$qty    = [];
$notes  = [];
$info   = [
    'for_whom' => '',
    'message'  => '',
];

if (is_post()) {
    csrf_check();

    $qty   = is_array($_POST['qty'] ?? null) ? $_POST['qty'] : [];
    $notes = is_array($_POST['note'] ?? null) ? $_POST['note'] : [];

    foreach ($info as $key => $default) {
        $info[$key] = trim((string) ($_POST[$key] ?? ''));
    }

    $validated = Catalog::validateLines($qty, $notes);
    $errors    = array_merge($errors, $validated['errors']);

    if (!$errors) {
        $result = Catalog::createOrder($user, $validated['lines'], $info);

        Inbox::afterCreate((int) $result['ticket_id'], (int) $result['comment_id'], $user);

        flash('success', t('Tack! Din beställning är registrerad som ärende #') . $result['ticket_id'] . '.');
        redirect('ticket.php', ['id' => $result['ticket_id']]);
    }
}

layout_header(t('Beställ'), 'order');
?>

<div class="page-head">
    <div>
        <h1><?= t('Beställ') ?></h1>
        <p class="muted"><?= t('Välj det du behöver. Beställningen skickas till supporten som ett ärende.') ?></p>
    </div>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-error"><?= h($error) ?></div>
<?php endforeach; ?>

<?php if (!$groups): ?>
    <div class="card empty"><p><?= t('Det finns inga artiklar att beställa just nu.') ?></p></div>
<?php else: ?>
    <form method="post" class="order-form" id="order-form">
        <?= csrf_field() ?>

        <div class="order-layout">
            <div class="catalog">
                <?php foreach ($groups as $groupName => $items): ?>
                    <h2 class="catalog-group"><?= h($groupName) ?></h2>

                    <div class="catalog-grid">
                        <?php foreach ($items as $item): ?>
                            <?php
                                $id       = (int) $item['id'];
                                $current  = (int) ($qty[$id] ?? 0);
                                $selected = $current > 0;
                            ?>
                            <div class="catalog-item card <?= $selected ? 'selected' : '' ?>" data-item="<?= $id ?>" data-name="<?= h($item['name']) ?>">
                                <div class="catalog-item-head">
                                    <strong><?= h($item['name']) ?></strong>
                                    <?php if ($item['description']): ?>
                                        <p class="muted small"><?= h($item['description']) ?></p>
                                    <?php endif; ?>
                                </div>

                                <div class="qty-control">
                                    <button type="button" class="qty-btn" data-step="-1" aria-label="<?= t('Minska') ?>">&minus;</button>
                                    <input type="number" name="qty[<?= $id ?>]" value="<?= $current ?>"
                                           min="0" max="<?= (int) $item['max_qty'] ?>" class="qty-input">
                                    <button type="button" class="qty-btn" data-step="1" aria-label="<?= t('Öka') ?>">+</button>
                                </div>

                                <?php if ($item['needs_note']): ?>
                                    <div class="item-note" <?= $selected ? '' : 'hidden' ?>>
                                        <label><?= h($item['note_label'] ?: t('Kommentar')) ?> *</label>
                                        <input type="text" name="note[<?= $id ?>]" value="<?= h($notes[$id] ?? '') ?>" maxlength="500">
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <aside class="order-side">
                <div class="card sticky form" id="order-summary">
                    <h3><?= t('Din beställning') ?></h3>
                    <ul class="cart-list" id="cart-list">
                        <li class="muted"><?= t('Inget valt ännu.') ?></li>
                    </ul>

                    <label for="for_whom"><?= t('Beställs till') ?></label>
                    <input type="text" id="for_whom" name="for_whom" value="<?= h($info['for_whom']) ?>"
                           placeholder="<?= h($user['name']) ?> (lämna tomt om det gäller dig)">

                    <label for="message"><?= t('Övrigt') ?></label>
                    <textarea id="message" name="message" rows="3"><?= h($info['message']) ?></textarea>

                    <button type="submit" class="btn btn-primary btn-block"><?= t('Skicka beställning') ?></button>
                </div>
            </aside>
        </div>

        <!-- Mobil: fast rad längst ner som leder till beställningen -->
        <div class="order-mobile-bar" hidden>
            <span id="order-mobile-count"></span>
            <a href="#order-summary" class="btn btn-primary"><?= t('Till beställningen') ?></a>
        </div>
    </form>
<?php endif; ?>

<?php layout_footer(); ?>
