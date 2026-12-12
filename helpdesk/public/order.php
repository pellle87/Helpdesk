<?php
/**
 * Beställningssida. Skapar ett ärende av typen "Beställning" till operatörerna.
 */
require __DIR__ . '/../src/bootstrap.php';

$user = Auth::requireLogin();

if (!Modules::enabled('catalog')) {
    http_response_code(404);
    layout_header(t('Beställ'), 'order');
    echo '<div class="card empty"><p>' . h(t('Beställningar används inte.')) . '</p></div>';
    layout_footer();
    exit;
}

if (!Access::can($user, 'order')) {
    http_response_code(403);
    layout_header(t('Beställ'), 'order');
    echo '<div class="card empty"><p>' . h(t('Du har inte behörighet att beställa. Kontakta supporten om du behöver något.')) . '</p></div>';
    layout_footer();
    exit;
}

$groups = Catalog::grouped();

$errors = [];
$qty    = [];
$notes  = [];
$companies = Catalog::companies();
$forWhomId = 0;
$info      = [
    'company'  => (string) ($user['order_company'] ?? ''),
    'for_whom' => '',
    'delivery' => (string) ($user['delivery_address'] ?? ''),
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

    // Beställs till: vald person, e-postadress eller tomt (beställaren själv)
    $forWhomId = (int) ($_POST['for_whom_id'] ?? 0);
    $recipient = Catalog::resolveRecipient($user, $info['for_whom'], $forWhomId);

    if ($recipient['error'] !== null) {
        $errors[] = $recipient['error'];
    } elseif ($recipient['email'] !== null && LoginThrottle::mailBlocked($recipient['email'])) {
        $errors[] = t('För många försök. Vänta en stund och försök igen.');
    }

    // Finns bolag konfigurerade måste ett av dem väljas
    if ($companies && !in_array($info['company'], $companies, true)) {
        $errors[] = t('Välj bolag.');
    }

    if (!$companies) {
        $info['company'] = '';
    } elseif ($info['delivery'] !== '' && !in_array($info['delivery'], Catalog::addresses($info['company']), true)) {
        $errors[] = t('Välj en av bolagets leveransadresser.');
    }

    if (!$errors) {
        // Ny adress: kontot skapas och får ett välkomstmail
        $invited = false;

        if ($recipient['email'] !== null) {
            $recipient['user'] = Users::findOrCreate($recipient['email'], '', 'email');
            $invited           = true;
        }

        $info['for_whom'] = $recipient['user']
            ? $recipient['user']['name'] . ' <' . $recipient['user']['email'] . '>'
            : '';

        $result = Catalog::createOrder($user, $validated['lines'], $info);

        // Mottagaren blir deltagare i ärendet och kan följa beställningen
        if ($recipient['user']) {
            $recipientId = (int) $recipient['user']['id'];
            Tickets::addParticipant((int) $result['ticket_id'], $recipientId, (int) $user['id']);

            if ($invited) {
                LoginThrottle::mailSent($recipient['email']);
                PasswordTokens::sendInvite($recipient['user'], $user);
            } else {
                Notifier::participantAdded((int) $result['ticket_id'], $recipientId, (int) $user['id']);
            }
        }

        // Adress och bolag fylls i automatiskt nästa gång
        $remember = [];

        if ($info['delivery'] !== (string) ($user['delivery_address'] ?? '') && ($info['delivery'] !== '' || $companies)) {
            $remember['delivery_address'] = mb_substr($info['delivery'], 0, 500);
        }

        if ($info['company'] !== '' && $info['company'] !== (string) ($user['order_company'] ?? '')) {
            $remember['order_company'] = $info['company'];
        }

        if ($remember) {
            DB::update('users', $remember, 'id = :id', ['id' => (int) $user['id']]);
        }

        // Kräver beställningen chefens godkännande väntar den, annars går den till supporten
        if (!Approvals::requestIfNeeded((int) $result['ticket_id'], $user)) {
            Inbox::afterCreate((int) $result['ticket_id'], (int) $result['comment_id'], $user);
        }

        flash('success', t('Tack! Din beställning är registrerad som ärende #') . $result['ticket_id'] . '.');
        redirect('ticket.php', ['id' => $result['ticket_id']]);
    }
}

layout_header(t('Beställ'), 'order');
?>

<div class="page-head">
    <div>
        <h1><?= t('Beställ') ?></h1>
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
                                <?php if (!empty($item['image_file'])): ?>
                                    <div class="catalog-item-image">
                                        <img src="<?= h(Catalog::imageUrl($item)) ?>" alt="<?= h($item['name']) ?>" loading="lazy">
                                    </div>
                                <?php endif; ?>

                                <div class="catalog-item-head">
                                    <strong><?= h($item['name']) ?></strong>
                                    <?php if ($item['description']): ?>
                                        <p class="muted small"><?= h($item['description']) ?></p>
                                    <?php endif; ?>
                                    <?php if (!empty($item['product_url'])): ?>
                                        <a href="<?= h($item['product_url']) ?>" target="_blank" rel="noopener noreferrer" class="small catalog-link">
                                            <?= t('Läs mer') ?> &#8599;
                                        </a>
                                    <?php endif; ?>
                                </div>

                                <div class="qty-control">
                                    <button type="button" class="qty-btn" data-step="-1" aria-label="<?= t('Minska') ?>">&minus;</button>
                                    <input type="number" name="qty[<?= $id ?>]" value="<?= $current ?>"
                                           min="0" max="<?= (int) $item['max_qty'] ?>" class="qty-input">
                                    <button type="button" class="qty-btn" data-step="1" aria-label="<?= t('Öka') ?>">+</button>
                                </div>

                                <?php $fields = Catalog::fields($item); ?>
                                <?php if ($fields): ?>
                                    <div class="item-note" <?= $selected ? '' : 'hidden' ?>>
                                        <?php foreach ($fields as $index => $field): ?>
                                            <label for="note-<?= $id ?>-<?= $index ?>">
                                                <?= h($field['label']) ?><?= $field['required'] ? ' *' : '' ?>
                                            </label>
                                            <input type="text" id="note-<?= $id ?>-<?= $index ?>" name="note[<?= $id ?>][<?= $index ?>]"
                                                   value="<?= h(is_array($notes[$id] ?? null) ? ($notes[$id][$index] ?? '') : '') ?>" maxlength="255">
                                        <?php endforeach; ?>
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
                    <?php
                    // Vald person (visas som en bricka, även efter ett fel i formuläret)
                    $chosen = $forWhomId > 0 && Users::canSee($user, $forWhomId) ? Users::find($forWhomId) : null;
                    ?>
                    <div class="recipient-select <?= $chosen ? 'has-choice' : '' ?>">
                        <input type="text" id="for_whom" name="for_whom" autocomplete="off" maxlength="255"
                               value="<?= h($chosen ? $chosen['name'] : $info['for_whom']) ?>" placeholder="<?= h(t('Lämna tomt om det är till dig själv')) ?>">
                        <input type="hidden" id="for_whom_id" name="for_whom_id" value="<?= $chosen ? (int) $chosen['id'] : '' ?>">
                        <ul class="autocomplete-list recipient-results" hidden></ul>

                        <div class="recipient-chosen">
                            <span class="avatar small"><?= h($chosen ? mb_strtoupper(mb_substr($chosen['name'], 0, 1)) : '') ?></span>
                            <span class="recipient-chosen-text">
                                <strong class="recipient-chosen-name"><?= h($chosen['name'] ?? '') ?></strong>
                                <span class="recipient-chosen-email"><?= h($chosen['email'] ?? '') ?></span>
                            </span>
                            <button type="button" class="recipient-clear" aria-label="<?= h(t('Ta bort')) ?>" title="<?= h(t('Ta bort')) ?>">&times;</button>
                        </div>
                    </div>

                    <?php if ($companies): ?>
                        <label for="company"><?= t('Bolag') ?> *</label>
                        <select id="company" name="company" required>
                            <option value=""><?= t('Välj bolag') ?></option>
                            <?php foreach ($companies as $company): ?>
                                <option value="<?= h($company) ?>" <?= $info['company'] === $company ? 'selected' : '' ?>><?= h($company) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>

                    <?php if ($companies): ?>
                        <div id="delivery-block" data-addresses="<?= h(json_encode(Catalog::addressMap(), JSON_UNESCAPED_UNICODE)) ?>"
                             data-selected="<?= h($info['delivery']) ?>"
                             data-none="<?= h(t('Vanlig arbetsplats (ingen särskild adress)')) ?>">
                            <label for="delivery"><?= t('Leveransadress') ?></label>
                            <select id="delivery" name="delivery"></select>
                        </div>
                    <?php else: ?>
                        <label for="delivery"><?= t('Leveransadress') ?></label>
                        <textarea id="delivery" name="delivery" rows="3" maxlength="500"
                                  placeholder="<?= t('Gata, postnummer och ort. Lämna tomt för vanlig arbetsplats.') ?>"><?= h($info['delivery']) ?></textarea>
                    <?php endif; ?>

                    <label for="message"><?= t('Övrig info') ?></label>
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
