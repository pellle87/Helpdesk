<?php
/**
 * Visa ett ärende: tidslinje, kommentarer, bilagor, deltagare och egenskaper.
 */
require __DIR__ . '/../src/bootstrap.php';

$user       = Auth::requireLogin();
$isOperator = Auth::isOperator($user);
$ticketId   = (int) ($_GET['id'] ?? 0);
$ticket     = Tickets::find($ticketId);

if (!$ticket || !Tickets::canView($ticket, $user)) {
    http_response_code(404);
    layout_header(t('Hittades inte'));
    echo '<div class="card empty"><p>' . h(t('Ärendet finns inte eller så saknar du behörighet.')) . '</p></div>';
    layout_footer();
    exit;
}

$timeline     = Tickets::timeline($ticketId, $isOperator);
$attachments  = Attachments::forTicketGrouped($ticketId);

// Notiser om det här ärendet är lästa nu
Notifications::markTicketRead((int) $user['id'], $ticketId);
$mentionNames = Mentions::namesForComments(array_map(
    fn ($item) => (int) $item['data']['id'],
    array_filter($timeline, fn ($item) => $item['kind'] === 'comment')
));
$participants = Tickets::participants($ticketId);
$orderLines   = $ticket['ticket_type'] === 'order' ? Catalog::orderLines($ticketId) : [];
$isClosed     = in_array($ticket['status'], ['resolved', 'closed'], true);
$checklist    = Checklist::forClient($ticketId);
$doneAt       = $isClosed ? ($ticket['resolved_at'] ?: $ticket['closed_at']) : null;

if ($isOperator) {
    $operators  = Users::operators();
    $categories = DB::all('SELECT * FROM categories WHERE is_active = 1 ORDER BY sort_order, name');
}

/**
 * Skriv ut bilagor för en kommentar.
 */
function render_attachments(array $list): void
{
    if (!$list) {
        return;
    }

    $images = array_filter($list, fn ($a) => Attachments::isImage($a));
    $files  = array_filter($list, fn ($a) => !Attachments::isImage($a));
    ?>
    <?php if ($images): ?>
        <div class="thumbs">
            <?php foreach ($images as $att): ?>
                <a href="<?= h(url('attachment.php', ['id' => $att['id'], 'inline' => 1])) ?>" class="thumb lightbox" title="<?= h($att['original_name']) ?>">
                    <img src="<?= h(url('attachment.php', ['id' => $att['id'], 'inline' => 1])) ?>" alt="<?= h($att['original_name']) ?>" loading="lazy">
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($files): ?>
        <ul class="attachment-list">
            <?php foreach ($files as $att): ?>
                <li>
                    <a href="<?= h(url('attachment.php', ['id' => $att['id']])) ?>">&#128206; <?= h($att['original_name']) ?></a>
                    <span class="muted small"><?= h(format_bytes((int) $att['size_bytes'])) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php
}

layout_header('#' . $ticketId . ' ' . $ticket['subject'], 'tickets');
?>

<div class="ticket-page" data-ticket-id="<?= $ticketId ?>">

    <div class="page-head">
        <div>
            <a href="<?= h(url('index.php')) ?>" class="back-link"><?= t('&larr; Tillbaka') ?></a>
            <h1>
                <span class="muted">#<?= $ticketId ?></span>
                <?= h($ticket['subject']) ?>
            </h1>
            <div class="ticket-meta">
                <?= status_badge($ticket['status']) ?>
                <?= priority_badge($ticket['priority']) ?>
                <?php if ($ticket['ticket_type'] === 'order'): ?>
                    <span class="badge badge-order"><?= t('Beställning') ?></span>
                <?php endif; ?>
                <span class="muted small">
                    <?= t('Inskickat') ?> <?= h(format_datetime($ticket['created_at'])) ?>
                    <?= t('av') ?> <?= h($ticket['requester_name']) ?>
                    <?php if ($ticket['source'] === 'email'): ?><?= t('(via mail)') ?><?php endif; ?>
                    <?php if ($ticket['source'] === 'api'): ?><?= t('(via API)') ?><?php endif; ?>
                    <?php if ($doneAt): ?>
                        <?= t('&middot; Klarmarkerat') ?> <?= h(format_datetime($doneAt)) ?>
                    <?php endif; ?>
                </span>
            </div>
        </div>
        <?php if (Tickets::canEdit($ticket, $user)): ?>
            <div class="actions">
                <a href="<?= h(url('ticket_edit.php', ['id' => $ticketId])) ?>" class="btn"><?= t('Redigera') ?></a>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($ticket['merged_into'] !== null): ?>
        <?php
        $mergedTarget = Tickets::find((int) $ticket['merged_into']);
        $mergedLink   = $mergedTarget && Tickets::canView($mergedTarget, $user);
        ?>
        <div class="alert alert-info merged-banner">
            <?php if ($mergedLink): ?>
                <?= t('Ärendet har slagits ihop med') ?>
                <a href="<?= h(url('ticket.php', ['id' => (int) $mergedTarget['id']])) ?>">#<?= (int) $mergedTarget['id'] ?> <?= h($mergedTarget['subject']) ?></a>.
                <?= t('Fortsätt där.') ?>
            <?php else: ?>
                <?= t('Ärendet har slagits ihop med ett annat ärende.') ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (Approvals::isPending($ticket)): ?>
        <?php if (Approvals::canDecide($ticket, $user)): ?>
            <div class="alert alert-info inbox-banner approval-banner">
                <span><?= t('Beställningen behöver ditt godkännande innan den skickas till supporten.') ?></span>
                <span class="inbox-actions">
                    <button type="button" class="btn btn-primary btn-small approval-approve" data-ticket="<?= $ticketId ?>"><?= t('Godkänn') ?></button>
                    <button type="button" class="btn btn-small approval-reject" data-ticket="<?= $ticketId ?>"><?= t('Godkänn inte') ?></button>
                </span>
            </div>
            <dialog id="approval-reject-dialog" class="dialog">
                <form id="approval-reject-form" class="form">
                    <h3><?= t('Godkänn inte beställningen') ?></h3>
                    <p class="muted small"><?= t('Ärendet stängs och beställaren får ditt meddelande på mail.') ?></p>
                    <label for="approval-message"><?= t('Meddelande till beställaren') ?></label>
                    <textarea id="approval-message" name="message" rows="4" required></textarea>
                    <div class="form-actions">
                        <button type="button" class="btn approval-cancel"><?= t('Avbryt') ?></button>
                        <button type="submit" class="btn btn-danger"><?= t('Godkänn inte') ?></button>
                    </div>
                </form>
            </dialog>
        <?php else: ?>
            <div class="alert alert-info"><?= t('Beställningen väntar på godkännande av chef. Den skickas till supporten när den är godkänd.') ?></div>
        <?php endif; ?>
    <?php elseif (Inbox::isInInbox($ticket)): ?>
        <?php if ($isOperator): ?>
            <div class="alert alert-info inbox-banner">
                <span><?= t('Ärendet ligger i inkorgen. Användaren får sin bekräftelse när ärendet tas emot.') ?></span>
                <?php $inboxCategoryIds = implode(',', array_column(Tickets::categories($ticketId), 'id')); ?>
                <span class="inbox-actions" data-categories="<?= h($inboxCategoryIds) ?>" data-priority="<?= h($ticket['priority']) ?>">
                    <button type="button" class="btn btn-primary btn-small inbox-accept" data-ticket="<?= $ticketId ?>"><?= t('Skapa ärende') ?></button>
                    <button type="button" class="btn btn-small inbox-accept" data-ticket="<?= $ticketId ?>" data-assign="1"><?= t('Skapa och ta ärendet') ?></button>
                    <button type="button" class="btn btn-link btn-small inbox-reject" data-ticket="<?= $ticketId ?>"><?= t('Avvisa') ?></button>
                </span>
            </div>
        <?php else: ?>
            <div class="alert alert-info"><?= t('Ditt ärende är inskickat och väntar på att tas emot av supporten. Du får ett mail när det är mottaget.') ?></div>
        <?php endif; ?>
    <?php endif; ?>

    <div class="ticket-layout">

        <!-- Vänster: tidslinje och svar -->
        <section class="ticket-main">

            <?php if ($orderLines): ?>
                <div class="card order-summary">
                    <?php $orderedCount = count(array_filter($orderLines, fn ($line) => $line['ordered_at'] !== null)); ?>
                    <div class="order-head">
                        <h3><?= t('Beställda artiklar') ?></h3>
                        <span class="order-progress muted small" data-total="<?= count($orderLines) ?>">
                            <?= t('{done} av {total} beställda', ['done' => '<span class="order-done">' . $orderedCount . '</span>', 'total' => count($orderLines)]) ?>
                        </span>
                    </div>
                    <table class="table order-lines no-sort" data-ticket="<?= (int) $ticket['id'] ?>">
                        <thead>
                            <tr>
                                <th class="col-ordered"><?= t('Beställd') ?></th>
                                <th><?= t('Artikel') ?></th>
                                <th><?= t('Grupp') ?></th>
                                <th class="num"><?= t('Antal') ?></th>
                                <th><?= t('Kommentar') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($orderLines as $line): ?>
                                <?php
                                $isOrdered = $line['ordered_at'] !== null;
                                $orderedTitle = $isOrdered
                                    ? t('Beställd {date} av {name}', ['date' => format_datetime($line['ordered_at']), 'name' => $line['ordered_by_name'] ?? '-'])
                                    : t('Inte beställd ännu');
                                ?>
                                <tr class="<?= $isOrdered ? 'is-ordered' : '' ?>">
                                    <td class="col-ordered" title="<?= h($orderedTitle) ?>">
                                        <?php if ($isOperator): ?>
                                            <input type="checkbox" class="order-check" value="<?= (int) $line['id'] ?>"
                                                   aria-label="<?= h(t('Beställd')) ?>" <?= $isOrdered ? 'checked' : '' ?>>
                                        <?php elseif ($isOrdered): ?>
                                            <span class="order-mark done" aria-label="<?= h(t('Beställd')) ?>">&#10003;</span>
                                        <?php else: ?>
                                            <span class="order-mark" aria-label="<?= h(t('Inte beställd ännu')) ?>">&ndash;</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($line['product_url'])): ?>
                                            <a href="<?= h($line['product_url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($line['item_name']) ?> &#8599;</a>
                                        <?php else: ?>
                                            <?= h($line['item_name']) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="muted"><?= h($line['group_name']) ?></td>
                                    <td class="num"><?= (int) $line['quantity'] ?></td>
                                    <td><?= nl2br(h($line['note'] ?? '')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($checklist || $isOperator): ?>
                <?php $checklistDone = count(array_filter($checklist, fn ($item) => $item['done'])); ?>
                <div class="card checklist-card <?= $checklist ? '' : 'is-empty' ?>"
                     data-ticket="<?= $ticketId ?>" data-editable="<?= $isOperator ? '1' : '0' ?>">
                    <div class="checklist-head">
                        <h3><?= t('Checklista') ?></h3>
                        <span class="checklist-progress muted small">
                            <?= t('{done} av {total} klara', ['done' => '<span class="checklist-done">' . $checklistDone . '</span>', 'total' => '<span class="checklist-total">' . count($checklist) . '</span>']) ?>
                        </span>
                        <?php if ($isOperator): ?>
                            <button type="button" class="btn btn-small btn-link checklist-start"><?= t('+ Lägg till checklista') ?></button>
                        <?php endif; ?>
                    </div>

                    <ul class="checklist">
                        <?php foreach ($checklist as $item): ?>
                            <li class="<?= $item['done'] ? 'is-done' : '' ?>" data-id="<?= $item['id'] ?>">
                                <label title="<?= h($item['info']) ?>">
                                    <input type="checkbox" class="checklist-check" <?= $item['done'] ? 'checked' : '' ?> <?= $isOperator ? '' : 'disabled' ?>>
                                    <span class="checklist-title"><?= h($item['title']) ?></span>
                                </label>
                                <?php if ($isOperator): ?>
                                    <button type="button" class="checklist-delete" title="<?= h(t('Ta bort')) ?>" aria-label="<?= h(t('Ta bort')) ?>">&times;</button>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>

                    <?php if ($isOperator): ?>
                        <form class="checklist-add">
                            <input type="text" name="title" maxlength="255" autocomplete="off" placeholder="<?= t('Ny punkt, tryck Enter för att lägga till') ?>">
                            <button type="submit" class="btn btn-small"><?= t('Lägg till') ?></button>
                        </form>
                    <?php endif; ?>

                    <p class="hint checklist-note"><?= t('Alla punkter måste vara klara innan ärendet kan få status Löst.') ?></p>
                </div>
            <?php endif; ?>

            <?php if ($isClosed && $ticket['resolution_code']): ?>
                <div class="card resolution-box status-box-<?= h($ticket['status']) ?>">
                    <div class="resolution-head">
                        <strong><?= $ticket['status'] === 'closed' ? t('Stängt') : t('Löst') ?>: <?= h(resolution_label($ticket['resolution_code'])) ?></strong>
                        <span class="muted small"><?= h(format_datetime($doneAt)) ?></span>
                    </div>
                    <div class="resolution-text"><?= format_body((string) $ticket['resolution_text']) ?></div>
                </div>
            <?php endif; ?>

            <div id="timeline" class="timeline">
                <?php foreach ($timeline as $item): ?>
                    <?php if ($item['kind'] === 'event'): ?>
                        <div class="event">
                            <span class="event-dot"></span>
                            <span class="event-text">
                                <?= h(Tickets::describeEvent($item['data'])) ?>
                                <span class="muted small" title="<?= h(format_datetime($item['at'])) ?>">&middot; <?= h(time_ago($item['at'])) ?></span>
                            </span>
                        </div>
                    <?php else: ?>
                        <?php
                            $comment   = $item['data'];
                            $isStaff   = in_array($comment['author_role'], ['operator', 'admin'], true);
                            $isOwn     = (int) $comment['user_id'] === (int) $user['id'];
                            $canEdit   = Tickets::canEditComment($ticket, $comment, $user);

                            // Egna kommentarer har alltid samma färg. Övriga får en fast färg per person.
                            $classes   = ['comment', 'person-' . ((int) $comment['user_id'] % 8)];
                            $classes[] = $comment['is_internal'] ? 'comment-internal' : ($isOwn ? 'comment-own' : 'comment-other');
                        ?>
                        <article class="<?= h(implode(' ', $classes)) ?>" id="comment-<?= (int) $comment['id'] ?>"
                            <?php if ($canEdit): ?>
                                data-comment="<?= (int) $comment['id'] ?>"
                                data-edit-html="<?= h(RichText::forEditor($comment['body_html'])) ?>"
                                data-edit-text="<?= h($comment['body']) ?>"
                            <?php endif; ?>>
                            <header class="comment-head">
                                <span class="avatar"><?= h(mb_strtoupper(mb_substr($comment['author_name'] ?? '?', 0, 1))) ?></span>
                                <strong><?= h($comment['author_name'] ?? t('Okänd')) ?></strong>
                                <?php if ($isOwn): ?>
                                    <span class="muted small"><?= t('(du)') ?></span>
                                <?php endif; ?>
                                <?php if ($isStaff): ?>
                                    <span class="role-tag"><?= t('Support') ?></span>
                                <?php endif; ?>
                                <?php if ($comment['is_internal']): ?>
                                    <span class="badge badge-internal"><?= t('Intern anteckning') ?></span>
                                <?php endif; ?>
                                <?php if ($comment['source'] === 'email'): ?>
                                    <span class="muted small"><?= t('via mail') ?></span>
                                <?php endif; ?>
                                <?php if (!empty($comment['merged_from'])): ?>
                                    <span class="tag merged-tag" title="<?= h(t('Flyttad hit när ärendena slogs ihop')) ?>"><?= t('från #{id}', ['id' => (int) $comment['merged_from']]) ?></span>
                                <?php endif; ?>
                                <span class="comment-meta right">
                                    <?php if (!empty($comment['edited_at'])): ?>
                                        <span class="muted small comment-edited" title="<?= h(t('Redigerad {date}', ['date' => format_datetime($comment['edited_at'])])) ?>">
                                            <?= h(t('redigerad {date}', ['date' => format_datetime($comment['edited_at'])])) ?> &middot;
                                        </span>
                                    <?php endif; ?>
                                    <span class="muted small" title="<?= h(format_datetime($comment['created_at'])) ?>">
                                        <?= h(time_ago($comment['created_at'])) ?>
                                    </span>
                                    <?php if ($canEdit): ?>
                                        <button type="button" class="btn-link comment-edit small"><?= t('Redigera') ?></button>
                                    <?php endif; ?>
                                </span>
                            </header>
                            <div class="comment-body">
                            <?php if (!empty($comment['body_html'])): ?>
                                <?= RichText::render($comment['body_html'], (int) $ticket['id'], $mentionNames[(int) $comment['id']] ?? []) ?>
                            <?php else: ?>
                                <?= format_body($comment['body'], $mentionNames[(int) $comment['id']] ?? []) ?>
                            <?php endif; ?>
                        </div>
                            <?php render_attachments($attachments[(int) $comment['id']] ?? []); ?>
                        </article>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>

            <!-- Svarsformulär -->
            <?php if ($ticket['merged_into'] !== null): ?>
                <?php // Svar hör hemma i ärendet det slogs ihop med (banderollen överst länkar dit) ?>
            <?php elseif ($ticket['status'] === 'closed' && !$isOperator): ?>
                <div class="card closed-box">
                    <span><?= t('Ärendet är stängt och kan inte längre kommenteras.') ?></span>
                    <a class="btn btn-primary" href="<?= h(url('ticket_new.php', ['followup' => $ticketId])) ?>"><?= t('Skapa nytt ärende') ?></a>
                </div>
            <?php else: ?>
            <form id="comment-form" class="card form reply-form" enctype="multipart/form-data">
                <input type="hidden" name="ticket_id" value="<?= $ticketId ?>">

                <?php if ($ticket['status'] === 'resolved' && !$isOperator): ?>
                    <p class="hint"><?= t('Ärendet är löst. Skriver du en kommentar öppnas det igen.') ?></p>
                <?php endif; ?>
                <?php if ($ticket['status'] === 'closed' && $isOperator): ?>
                    <p class="hint"><?= t('Ärendet är stängt. Användaren kan inte svara. Byt status för att öppna det igen.') ?></p>
                <?php endif; ?>

                <textarea name="body" rows="5" class="rich-input mention-input" placeholder="<?= t('Skriv ett svar... (klistra in bilder direkt)') ?>"></textarea>

                <div class="dropzone small-dropzone" data-input="comment-files">
                    <input type="file" name="files[]" id="comment-files" multiple>
                    <p><?= t('Bifoga filer: dra hit, klicka eller klistra in en bild.') ?></p>
                    <ul class="file-list"></ul>
                </div>

                <div class="form-actions">
                    <?php if ($isOperator): ?>
                        <label class="checkbox">
                            <input type="checkbox" name="internal" value="1"> <?= t('Intern anteckning (syns inte för användaren)') ?>
                        </label>

                        <?php // Fylls i av "Skicka och lös" ?>
                        <input type="hidden" name="set_status" value="">
                        <input type="hidden" name="resolution_code" value="">
                    <?php endif; ?>

                    <?php if ($isOperator): ?>
                        <button type="button" class="btn reply-resolve"><?= t('Skicka och lös') ?></button>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary"><?= t('Skicka') ?></button>
                </div>
            </form>
            <?php endif; ?>
        </section>

        <!-- Höger: egenskaper och deltagare -->
        <aside class="ticket-side">

            <div class="card">
                <h3><?= t('Detaljer') ?></h3>

                <?php if ($isOperator): ?>
                    <div class="form side-form">
                        <label><?= t('Status') ?></label>
                        <select class="ticket-field" data-field="status">
                            <?php foreach (status_labels() as $key => $label): ?>
                                <option value="<?= h($key) ?>" <?= $ticket['status'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>

                        <label><?= t('Prioritet') ?></label>
                        <select class="ticket-field" data-field="priority">
                            <?php foreach (priority_labels() as $key => $label): ?>
                                <option value="<?= h($key) ?>" <?= $ticket['priority'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>

                        <label><?= t('Handläggare') ?></label>
                        <select class="ticket-field" data-field="assigned_to">
                            <option value=""><?= t('Ingen') ?></option>
                            <?php foreach ($operators as $operator): ?>
                                <option value="<?= (int) $operator['id'] ?>" <?= (int) $ticket['assigned_to'] === (int) $operator['id'] ? 'selected' : '' ?>>
                                    <?= h($operator['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ((int) $ticket['assigned_to'] !== (int) $user['id']): ?>
                            <button type="button" class="btn btn-small btn-link take-ticket" data-user="<?= (int) $user['id'] ?>"><?= t('Ta ärendet') ?></button>
                        <?php endif; ?>

                        <?php $ticketCategoryIds = array_map('intval', array_column(Tickets::categories((int) $ticket['id']), 'id')); ?>
                        <label><?= t('Kategorier') ?></label>
                        <div class="category-picker" data-ticket="<?= (int) $ticket['id'] ?>" data-empty="<?= h(t('Ingen kategori')) ?>">
                            <div class="category-chips">
                                <?php foreach ($categories as $category): ?>
                                    <?php if (in_array((int) $category['id'], $ticketCategoryIds, true)): ?>
                                        <span class="tag"><?= h($category['name']) ?></span>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <?php if (!$ticketCategoryIds): ?>
                                    <span class="muted small"><?= t('Ingen kategori') ?></span>
                                <?php endif; ?>
                            </div>
                            <details class="category-menu">
                                <summary class="btn btn-small btn-link"><?= t('Ändra kategorier') ?></summary>
                                <div class="category-options">
                                    <?php foreach ($categories as $category): ?>
                                        <label class="checkbox">
                                            <input type="checkbox" value="<?= (int) $category['id'] ?>" <?= in_array((int) $category['id'], $ticketCategoryIds, true) ? 'checked' : '' ?>>
                                            <?= h($category['name']) ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </details>
                        </div>

                        <?php if ($ticket['merged_into'] === null && $ticket['ticket_type'] !== 'order'): ?>
                            <button type="button" class="btn btn-small btn-link merge-open"><?= t('Slå ihop med ett annat ärende') ?></button>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <dl class="details">
                        <dt><?= t('Status') ?></dt>
                        <dd><?= status_badge($ticket['status']) ?></dd>
                        <dt><?= t('Prioritet') ?></dt>
                        <dd><?= priority_badge($ticket['priority']) ?></dd>
                        <dt><?= t('Kategorier') ?></dt>
                        <dd><?= h($ticket['category_names'] ?: '-') ?></dd>
                        <dt><?= t('Handläggare') ?></dt>
                        <dd><?= h($ticket['assignee_name'] ?? t('Ej tilldelad ännu')) ?></dd>
                    </dl>

                    <?php if (!$isClosed): ?>
                        <button type="button" class="btn btn-block close-own"><?= t('Markera som löst') ?></button>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <?php $schedules = Schedules::forTicket($ticketId); ?>
            <?php if ($schedules || $isOperator): ?>
                <div class="card schedule-card">
                    <div class="card-head">
                        <h3><?= t('Planerat') ?></h3>
                        <?php if ($isOperator): ?>
                            <button type="button" class="btn btn-small schedule-new"><?= t('+ Planera') ?></button>
                        <?php endif; ?>
                    </div>

                    <?php if (!$schedules): ?>
                        <p class="muted small"><?= t('Inget planerat. Planera en tid för att få påminnelser och se den i kalendern.') ?></p>
                    <?php endif; ?>

                    <ul class="schedule-list">
                        <?php foreach ($schedules as $schedule): ?>
                            <?php $isPast = strtotime($schedule['ends_at'] ?? $schedule['starts_at']) < time(); ?>
                            <li class="schedule-item<?= $isPast ? ' is-past' : '' ?>">
                                <div class="schedule-when">&#128197; <?= h(Schedules::formatRange($schedule['starts_at'], $schedule['ends_at'])) ?></div>
                                <?php if ($schedule['title']): ?>
                                    <div class="schedule-title"><?= h($schedule['title']) ?></div>
                                <?php endif; ?>
                                <?php if ($schedule['note']): ?>
                                    <div class="small muted schedule-note"><?= nl2br(h($schedule['note'])) ?></div>
                                <?php endif; ?>
                                <div class="schedule-users">
                                    <?php foreach ($schedule['users'] as $scheduledUser): ?>
                                        <span class="tag"><?= (int) $scheduledUser['id'] === (int) $user['id'] ? t('Jag') : h($scheduledUser['name']) ?></span>
                                    <?php endforeach; ?>
                                </div>
                                <?php if ($schedule['reminders']): ?>
                                    <div class="small muted">&#128276; <?= h(implode(', ', array_map(fn ($m) => Schedules::reminderLabels()[$m] ?? '', $schedule['reminders']))) ?></div>
                                <?php endif; ?>
                                <?php if ($isOperator): ?>
                                    <div class="schedule-actions">
                                        <button type="button" class="btn btn-small btn-link schedule-edit"
                                                data-schedule="<?= h(json_encode([
                                                    'id'        => (int) $schedule['id'],
                                                    'title'     => $schedule['title'] ?? '',
                                                    'starts_at' => date('Y-m-d\TH:i', strtotime($schedule['starts_at'])),
                                                    'ends_at'   => $schedule['ends_at'] ? date('Y-m-d\TH:i', strtotime($schedule['ends_at'])) : '',
                                                    'note'      => $schedule['note'] ?? '',
                                                    'users'     => array_map(fn ($u) => ['id' => (int) $u['id'], 'name' => $u['name']], $schedule['users']),
                                                    'reminders' => $schedule['reminders'],
                                                ], JSON_UNESCAPED_UNICODE)) ?>"><?= t('Ändra') ?></button>
                                        <button type="button" class="btn btn-small btn-link schedule-delete" data-id="<?= (int) $schedule['id'] ?>"><?= t('Ta bort') ?></button>
                                    </div>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($isOperator && TimeEntries::enabled()): ?>
                <?php
                $timeEntries = TimeEntries::forTicket($ticketId);
                $timeTotal   = array_sum(array_column($timeEntries, 'minutes'));
                ?>
                <div class="card time-card">
                    <div class="card-head">
                        <h3><?= t('Tid') ?></h3>
                        <?php if ($timeTotal > 0): ?>
                            <span class="time-total"><?= h(TimeEntries::format((int) $timeTotal)) ?></span>
                        <?php endif; ?>
                    </div>

                    <?php if ($timeEntries): ?>
                        <ul class="time-list">
                            <?php foreach ($timeEntries as $entry): ?>
                                <li>
                                    <div class="time-line">
                                        <strong><?= h(TimeEntries::format((int) $entry['minutes'])) ?></strong>
                                        <span class="muted small"><?= h($entry['work_date']) ?> &middot; <?= h($entry['user_name'] ?? t('Borttagen användare')) ?></span>
                                        <?php if ($entry['fortnox_invoice'] !== null): ?>
                                            <span class="time-invoiced" title="<?= h(t('Fakturerad')) ?>">
                                                <?= $entry['fortnox_invoice'] === 'pending' ? h(t('Faktureras')) : h(t('Faktura {number}', ['number' => $entry['fortnox_invoice']])) ?>
                                            </span>
                                        <?php elseif ((int) $entry['user_id'] === (int) $user['id'] || $user['role'] === 'admin'): ?>
                                            <button type="button" class="time-delete" data-id="<?= (int) $entry['id'] ?>"
                                                    title="<?= h(t('Ta bort')) ?>" aria-label="<?= h(t('Ta bort')) ?>">&times;</button>
                                        <?php endif; ?>
                                    </div>
                                    <div class="small time-note"><?= h($entry['note']) ?></div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <form class="form time-form">
                        <div class="time-rows">
                            <div class="time-row">
                                <div class="time-inputs">
                                    <input type="text" name="time" inputmode="decimal" placeholder="<?= h(t('Tid, t.ex. 0,5')) ?>"
                                           aria-label="<?= h(t('Tid i timmar')) ?>">
                                    <input type="date" name="date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" aria-label="<?= h(t('Datum')) ?>">
                                </div>
                                <div class="time-note-line">
                                    <input type="text" name="note" maxlength="500" placeholder="<?= h(t('Anteckning')) ?>" aria-label="<?= h(t('Anteckning')) ?>">
                                    <button type="button" class="time-row-remove" title="<?= h(t('Ta bort raden')) ?>"
                                            aria-label="<?= h(t('Ta bort raden')) ?>" hidden>&times;</button>
                                </div>
                            </div>
                        </div>
                        <div class="time-actions">
                            <button type="button" class="btn btn-small time-row-add">+ <?= t('Ny rad') ?></button>
                            <button type="submit" class="btn btn-small btn-primary"><?= t('Spara tid') ?></button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <div class="card">
                <h3><?= t('Tider') ?></h3>
                <dl class="details">
                    <dt><?= t('Inskickat') ?></dt>
                    <dd><?= h(format_datetime($ticket['created_at'])) ?></dd>
                    <dt><?= t('Senaste aktivitet') ?></dt>
                    <dd><?= h(format_datetime($ticket['last_activity_at'])) ?></dd>
                    <dt><?= t('Klarmarkerat') ?></dt>
                    <dd><?= $doneAt ? h(format_datetime($doneAt)) : '<span class="muted">' . h(t('Inte ännu')) . '</span>' ?></dd>

                    <?php if ($isOperator && Sla::enabled() && Sla::applies($ticket)): ?>
                        <?php
                        $slaStatus = Sla::status($ticket);
                        $slaLabels = ['first' => t('Första svar'), 'resolve' => t('Lösning')];
                        ?>
                        <?php foreach ($slaLabels as $slaKind => $slaLabel): ?>
                            <?php $part = $slaStatus[$slaKind]; ?>
                            <?php if ($part['state'] === 'none') {
                                continue;
                            } ?>
                            <dt><?= h($slaLabel) ?></dt>
                            <dd class="sla-detail">
                                <span class="sla-badge sla-<?= h($part['state']) ?>">
                                    <?php if ($part['state'] === 'met'): ?>
                                        &#10003; <?= t('Inom tid') ?>
                                    <?php elseif ($part['state'] === 'breached'): ?>
                                        <?= t('Försenat {time}', ['time' => Sla::duration($part['left'])]) ?>
                                    <?php elseif ($part['state'] === 'paused'): ?>
                                        &#10074;&#10074; <?= t('Pausad, väntar på svar') ?>
                                    <?php else: ?>
                                        <?= t('{time} kvar', ['time' => Sla::duration($part['left'])]) ?>
                                    <?php endif; ?>
                                </span>
                                <span class="muted small">
                                    <?php if ($part['state'] === 'paused'): ?>
                                        <?= t('Klockan står still tills användaren svarar') ?>
                                    <?php else: ?>
                                        <?= t('Mål') ?> <?= h(date('Y-m-d H:i', $part['due'])) ?>
                                    <?php endif; ?>
                                </span>
                            </dd>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </dl>
            </div>

            <div class="card">
                <h3><?= t('Deltagare') ?></h3>
                <ul class="participants">
                    <?php foreach ($participants as $participant): ?>
                        <li>
                            <span class="avatar small"><?= h(mb_strtoupper(mb_substr($participant['name'], 0, 1))) ?></span>
                            <span>
                                <?= h($participant['name']) ?>
                                <?php if ((int) $participant['id'] === (int) $ticket['requester_id']): ?>
                                    <span class="muted small">(<?= $ticket['ticket_type'] === 'order' ? t('beställare') : t('rapportör') ?>)</span>
                                <?php endif; ?>
                                <br><span class="muted small"><?= h($participant['email']) ?></span>
                            </span>
                            <?php if ($isOperator && (int) $participant['id'] !== (int) $ticket['requester_id']): ?>
                                <button type="button" class="icon-btn remove-participant" data-user="<?= (int) $participant['id'] ?>" title="<?= t('Ta bort') ?>">&times;</button>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?php if ($isOperator): ?>
                    <form id="participant-form" class="inline-form">
                        <input type="email" name="email" class="user-autocomplete" placeholder="<?= t('Lägg till via e-post') ?>" autocomplete="off" required>
                        <button type="submit" class="btn btn-small"><?= t('Lägg till') ?></button>
                    </form>
                    <p class="hint"><?= t('Deltagare ser ärendet och får mail när något skrivs.') ?></p>
                <?php endif; ?>
            </div>
        </aside>
    </div>
</div>

<dialog id="resolve-dialog" class="dialog">
    <form method="dialog" class="form" id="resolve-form">
        <h3 id="resolve-title"><?= t('Lös ärendet') ?></h3>

        <input type="hidden" name="status" value="resolved">

        <?php if ($isOperator): ?>
            <label for="resolve-code"><?= t('Orsak') ?></label>
            <select id="resolve-code" name="resolution_code" required>
                <option value=""><?= t('Välj orsak') ?></option>
                <?php foreach (resolution_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>

        <p class="hint resolve-reply-hint" hidden><?= t('Ditt svar sparas som lösning och mailas till användaren.') ?></p>

        <label for="resolve-text" class="resolve-text-label"><?= $isOperator ? t('Lösning') : t('Vad löste problemet?') ?></label>
        <textarea id="resolve-text" name="resolution_text" rows="5" required
                  placeholder="<?= $isOperator ? t('Beskriv vad som gjordes. Texten mailas till användaren.') : t('t.ex. Det fungerade efter omstart.') ?>"><?= h((string) ($ticket['resolution_text'] ?? '')) ?></textarea>

        <div class="form-actions">
            <button type="button" class="btn" id="resolve-cancel"><?= t('Avbryt') ?></button>
            <button type="submit" class="btn btn-primary" id="resolve-submit"><?= t('Spara') ?></button>
        </div>
    </form>
</dialog>

<?php if ($isOperator): ?>
    <?php
    // Förvalda deltagare när man planerar: handläggaren (utöver en själv)
    $defaultScheduleUsers = [];

    if ($ticket['assigned_to'] && (int) $ticket['assigned_to'] !== (int) $user['id']) {
        $defaultScheduleUsers[] = ['id' => (int) $ticket['assigned_to'], 'name' => $ticket['assignee_name']];
    }
    ?>
    <dialog id="schedule-dialog" class="dialog" aria-labelledby="schedule-dialog-title"
            data-default-users="<?= h(json_encode($defaultScheduleUsers, JSON_UNESCAPED_UNICODE)) ?>"
            data-default-reminders="<?= h(json_encode(Schedules::DEFAULT_REMINDERS)) ?>">
        <form id="schedule-form" class="form">
            <input type="hidden" name="schedule_id" value="">
            <h3 id="schedule-dialog-title"><?= t('Planera') ?></h3>

            <label for="schedule-title"><?= t('Titel') ?> <span class="muted small">(<?= t('valfri') ?>)</span></label>
            <input type="text" id="schedule-title" name="title" maxlength="200" placeholder="<?= h($ticket['subject']) ?>">

            <div class="row">
                <div>
                    <label for="schedule-start"><?= t('Börjar') ?></label>
                    <input type="datetime-local" id="schedule-start" name="starts_at" required>
                </div>
                <div>
                    <label for="schedule-end"><?= t('Slutar') ?> <span class="muted small">(<?= t('valfri') ?>)</span></label>
                    <input type="datetime-local" id="schedule-end" name="ends_at">
                </div>
            </div>

            <label for="schedule-user-search"><?= t('Deltagare') ?></label>
            <div class="user-picker">
                <div class="user-picker-chips"></div>
                <input type="text" id="schedule-user-search" class="user-picker-input" autocomplete="off"
                       placeholder="<?= t('Sök och lägg till personer') ?>">
                <ul class="user-picker-results" hidden></ul>
            </div>
            <p class="hint"><?= t('Du är alltid med. Deltagarna får påminnelser och ser tiden i sin kalender.') ?></p>

            <label><?= t('Påminnelse') ?></label>
            <div class="reminder-options">
                <?php foreach (Schedules::REMINDERS as $minutes => $label): ?>
                    <label class="checkbox">
                        <input type="checkbox" name="reminders[]" value="<?= (int) $minutes ?>">
                        <?= h(Schedules::reminderLabels()[$minutes]) ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <p class="hint"><?= t('Påminnelsen kommer som notis här och som mail.') ?></p>

            <label for="schedule-note"><?= t('Anteckning') ?> <span class="muted small">(<?= t('valfri') ?>)</span></label>
            <textarea id="schedule-note" name="note" rows="3" maxlength="1000"></textarea>

            <div class="form-actions">
                <button type="button" class="btn schedule-cancel"><?= t('Avbryt') ?></button>
                <button type="submit" class="btn btn-primary"><?= t('Spara') ?></button>
            </div>
        </form>
    </dialog>
<?php endif; ?>

<?php if ($isOperator && $ticket['merged_into'] === null): ?>
    <dialog id="merge-dialog" class="dialog">
        <form id="merge-form" class="form">
            <h3><?= t('Slå ihop med ett annat ärende') ?></h3>
            <p class="muted small"><?= t('Kommentarer, bilagor, checklista och deltagare flyttas till ärendet du väljer. Det här ärendet stängs som dubblett och pekar dit, och användaren får ett mail om det.') ?></p>

            <input type="hidden" name="ticket_id" value="<?= $ticketId ?>">

            <label for="merge-target"><?= t('Ärendenummer att slå ihop med') ?></label>
            <input type="text" id="merge-target" name="target" inputmode="numeric" autocomplete="off" placeholder="<?= h(t('t.ex. 123')) ?>" required>

            <div class="merge-preview muted small" hidden></div>

            <div class="form-actions">
                <button type="button" class="btn merge-cancel"><?= t('Avbryt') ?></button>
                <button type="submit" class="btn btn-primary" disabled><?= t('Slå ihop') ?></button>
            </div>
        </form>
    </dialog>
<?php endif; ?>

<?php if ($isOperator && Inbox::isInInbox($ticket)): ?>
    <?php require APP_ROOT . '/src/partials/inbox_accept_dialog.php'; ?>
    <?php require APP_ROOT . '/src/partials/inbox_reject_dialog.php'; ?>
<?php endif; ?>

<?php layout_footer(); ?>
