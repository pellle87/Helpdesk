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
    layout_header('Hittades inte');
    echo '<div class="card empty"><p>Ärendet finns inte eller så saknar du behörighet.</p></div>';
    layout_footer();
    exit;
}

$timeline     = Tickets::timeline($ticketId, $isOperator);
$attachments  = Attachments::forTicketGrouped($ticketId);
$participants = Tickets::participants($ticketId);
$orderLines   = $ticket['ticket_type'] === 'order' ? Catalog::orderLines($ticketId) : [];
$isClosed     = in_array($ticket['status'], ['resolved', 'closed'], true);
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
            <a href="<?= h(url('index.php')) ?>" class="back-link">&larr; Tillbaka</a>
            <h1>
                <span class="muted">#<?= $ticketId ?></span>
                <?= h($ticket['subject']) ?>
            </h1>
            <div class="ticket-meta">
                <?= status_badge($ticket['status']) ?>
                <?= priority_badge($ticket['priority']) ?>
                <?php if ($ticket['ticket_type'] === 'order'): ?>
                    <span class="badge badge-order">Beställning</span>
                <?php endif; ?>
                <span class="muted small">
                    Inskickat <?= h(format_datetime($ticket['created_at'])) ?>
                    av <?= h($ticket['requester_name']) ?>
                    <?php if ($ticket['source'] === 'email'): ?>(via mail)<?php endif; ?>
                    <?php if ($ticket['source'] === 'api'): ?>(via API)<?php endif; ?>
                    <?php if ($doneAt): ?>
                        &middot; Klarmarkerat <?= h(format_datetime($doneAt)) ?>
                    <?php endif; ?>
                </span>
            </div>
        </div>
    </div>

    <div class="ticket-layout">

        <!-- Vänster: tidslinje och svar -->
        <section class="ticket-main">

            <?php if ($orderLines): ?>
                <div class="card order-summary">
                    <h3>Beställda artiklar</h3>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Artikel</th>
                                <th>Grupp</th>
                                <th class="num">Antal</th>
                                <th>Kommentar</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($orderLines as $line): ?>
                                <tr>
                                    <td><?= h($line['item_name']) ?></td>
                                    <td class="muted"><?= h($line['group_name']) ?></td>
                                    <td class="num"><?= (int) $line['quantity'] ?></td>
                                    <td><?= h($line['note'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($isClosed && $ticket['resolution_code']): ?>
                <div class="card resolution-box status-box-<?= h($ticket['status']) ?>">
                    <div class="resolution-head">
                        <strong><?= $ticket['status'] === 'closed' ? 'Stängt' : 'Löst' ?>: <?= h(resolution_label($ticket['resolution_code'])) ?></strong>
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
                            <?= h(Tickets::describeEvent($item['data'])) ?>
                            <span class="muted small" title="<?= h(format_datetime($item['at'])) ?>">&middot; <?= h(time_ago($item['at'])) ?></span>
                        </div>
                    <?php else: ?>
                        <?php
                            $comment   = $item['data'];
                            $isStaff   = in_array($comment['author_role'], ['operator', 'admin'], true);
                            $isOwn     = (int) $comment['user_id'] === (int) $user['id'];

                            // Egna kommentarer har alltid samma färg. Övriga får en fast färg per person.
                            $classes   = ['comment', 'person-' . ((int) $comment['user_id'] % 8)];
                            $classes[] = $comment['is_internal'] ? 'comment-internal' : ($isOwn ? 'comment-own' : 'comment-other');
                        ?>
                        <article class="<?= h(implode(' ', $classes)) ?>" id="comment-<?= (int) $comment['id'] ?>">
                            <header class="comment-head">
                                <span class="avatar"><?= h(mb_strtoupper(mb_substr($comment['author_name'] ?? '?', 0, 1))) ?></span>
                                <strong><?= h($comment['author_name'] ?? 'Okänd') ?></strong>
                                <?php if ($isOwn): ?>
                                    <span class="muted small">(du)</span>
                                <?php endif; ?>
                                <?php if ($isStaff): ?>
                                    <span class="role-tag">Support</span>
                                <?php endif; ?>
                                <?php if ($comment['is_internal']): ?>
                                    <span class="badge badge-internal">Intern anteckning</span>
                                <?php endif; ?>
                                <?php if ($comment['source'] === 'email'): ?>
                                    <span class="muted small">via mail</span>
                                <?php endif; ?>
                                <span class="muted small right" title="<?= h(format_datetime($comment['created_at'])) ?>">
                                    <?= h(time_ago($comment['created_at'])) ?>
                                </span>
                            </header>
                            <div class="comment-body"><?= format_body($comment['body']) ?></div>
                            <?php render_attachments($attachments[(int) $comment['id']] ?? []); ?>
                        </article>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>

            <!-- Svarsformulär -->
            <?php if ($ticket['status'] === 'closed' && !$isOperator): ?>
                <div class="card closed-box">
                    <span>Ärendet är stängt och kan inte längre kommenteras.</span>
                    <a class="btn btn-primary" href="<?= h(url('ticket_new.php', ['followup' => $ticketId])) ?>">Skapa nytt ärende</a>
                </div>
            <?php else: ?>
            <form id="comment-form" class="card form reply-form" enctype="multipart/form-data">
                <input type="hidden" name="ticket_id" value="<?= $ticketId ?>">

                <?php if ($ticket['status'] === 'resolved' && !$isOperator): ?>
                    <p class="hint">Ärendet är löst. Skriver du en kommentar öppnas det igen.</p>
                <?php endif; ?>
                <?php if ($ticket['status'] === 'closed' && $isOperator): ?>
                    <p class="hint">Ärendet är stängt. Användaren kan inte svara. Byt status för att öppna det igen.</p>
                <?php endif; ?>

                <textarea name="body" rows="5" class="paste-target" placeholder="Skriv ett svar... (klistra in bilder direkt)"></textarea>

                <div class="dropzone small-dropzone" data-input="comment-files">
                    <input type="file" name="files[]" id="comment-files" multiple>
                    <p>Bifoga filer: dra hit, klicka eller klistra in en bild.</p>
                    <ul class="file-list"></ul>
                </div>

                <div class="form-actions">
                    <?php if ($isOperator): ?>
                        <label class="checkbox">
                            <input type="checkbox" name="internal" value="1"> Intern anteckning (syns inte för användaren)
                        </label>

                        <select name="set_status" title="Ändra status samtidigt" id="reply-status">
                            <option value="">Behåll status</option>
                            <?php foreach (status_labels() as $key => $label): ?>
                                <option value="<?= h($key) ?>">Sätt till: <?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>

                    <button type="submit" class="btn btn-primary">Skicka</button>
                </div>

                <?php if ($isOperator): ?>
                    <div class="reply-resolution" hidden>
                        <label for="reply-resolution-code">Orsak</label>
                        <select name="resolution_code" id="reply-resolution-code">
                            <option value="">Välj orsak</option>
                            <?php foreach (resolution_labels() as $key => $label): ?>
                                <option value="<?= h($key) ?>"><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="hint">Svaret ovan sparas som lösning och mailas till användaren.</p>
                    </div>
                <?php endif; ?>
            </form>
            <?php endif; ?>
        </section>

        <!-- Höger: egenskaper och deltagare -->
        <aside class="ticket-side">

            <div class="card">
                <h3>Detaljer</h3>

                <?php if ($isOperator): ?>
                    <div class="form side-form">
                        <label>Status</label>
                        <select class="ticket-field" data-field="status">
                            <?php foreach (status_labels() as $key => $label): ?>
                                <option value="<?= h($key) ?>" <?= $ticket['status'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>

                        <label>Prioritet</label>
                        <select class="ticket-field" data-field="priority">
                            <?php foreach (priority_labels() as $key => $label): ?>
                                <option value="<?= h($key) ?>" <?= $ticket['priority'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>

                        <label>Handläggare</label>
                        <select class="ticket-field" data-field="assigned_to">
                            <option value="">Ingen</option>
                            <?php foreach ($operators as $operator): ?>
                                <option value="<?= (int) $operator['id'] ?>" <?= (int) $ticket['assigned_to'] === (int) $operator['id'] ? 'selected' : '' ?>>
                                    <?= h($operator['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ((int) $ticket['assigned_to'] !== (int) $user['id']): ?>
                            <button type="button" class="btn btn-small btn-link take-ticket" data-user="<?= (int) $user['id'] ?>">Ta ärendet</button>
                        <?php endif; ?>

                        <label>Kategori</label>
                        <select class="ticket-field" data-field="category_id">
                            <option value="">Ingen</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= (int) $category['id'] ?>" <?= (int) $ticket['category_id'] === (int) $category['id'] ? 'selected' : '' ?>>
                                    <?= h($category['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php else: ?>
                    <dl class="details">
                        <dt>Status</dt>
                        <dd><?= status_badge($ticket['status']) ?></dd>
                        <dt>Prioritet</dt>
                        <dd><?= priority_badge($ticket['priority']) ?></dd>
                        <dt>Kategori</dt>
                        <dd><?= h($ticket['category_name'] ?? '-') ?></dd>
                        <dt>Handläggare</dt>
                        <dd><?= h($ticket['assignee_name'] ?? 'Ej tilldelad ännu') ?></dd>
                    </dl>

                    <?php if (!$isClosed): ?>
                        <button type="button" class="btn btn-block close-own">Markera som löst</button>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <div class="card">
                <h3>Tider</h3>
                <dl class="details">
                    <dt>Inskickat</dt>
                    <dd><?= h(format_datetime($ticket['created_at'])) ?></dd>
                    <dt>Senaste aktivitet</dt>
                    <dd><?= h(format_datetime($ticket['last_activity_at'])) ?></dd>
                    <dt>Klarmarkerat</dt>
                    <dd><?= $doneAt ? h(format_datetime($doneAt)) : '<span class="muted">Inte ännu</span>' ?></dd>
                </dl>
            </div>

            <div class="card">
                <h3>Deltagare</h3>
                <ul class="participants">
                    <?php foreach ($participants as $participant): ?>
                        <li>
                            <span class="avatar small"><?= h(mb_strtoupper(mb_substr($participant['name'], 0, 1))) ?></span>
                            <span>
                                <?= h($participant['name']) ?>
                                <?php if ((int) $participant['id'] === (int) $ticket['requester_id']): ?>
                                    <span class="muted small">(<?= $ticket['ticket_type'] === 'order' ? 'beställare' : 'rapportör' ?>)</span>
                                <?php endif; ?>
                                <br><span class="muted small"><?= h($participant['email']) ?></span>
                            </span>
                            <?php if ($isOperator && (int) $participant['id'] !== (int) $ticket['requester_id']): ?>
                                <button type="button" class="icon-btn remove-participant" data-user="<?= (int) $participant['id'] ?>" title="Ta bort">&times;</button>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?php if ($isOperator): ?>
                    <form id="participant-form" class="inline-form">
                        <input type="email" name="email" class="user-autocomplete" placeholder="Lägg till via e-post" autocomplete="off" required>
                        <button type="submit" class="btn btn-small">Lägg till</button>
                    </form>
                    <p class="hint">Deltagare ser ärendet och får mail när något skrivs.</p>
                <?php endif; ?>
            </div>
        </aside>
    </div>
</div>

<dialog id="resolve-dialog" class="dialog">
    <form method="dialog" class="form" id="resolve-form">
        <h3 id="resolve-title">Lös ärendet</h3>

        <input type="hidden" name="status" value="resolved">

        <?php if ($isOperator): ?>
            <label for="resolve-code">Orsak</label>
            <select id="resolve-code" name="resolution_code" required>
                <option value="">Välj orsak</option>
                <?php foreach (resolution_labels() as $key => $label): ?>
                    <option value="<?= h($key) ?>"><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>

        <label for="resolve-text"><?= $isOperator ? 'Lösning' : 'Vad löste problemet?' ?></label>
        <textarea id="resolve-text" name="resolution_text" rows="5" required
                  placeholder="<?= $isOperator ? 'Beskriv vad som gjordes. Texten mailas till användaren.' : 't.ex. Det fungerade efter omstart.' ?>"><?= h((string) ($ticket['resolution_text'] ?? '')) ?></textarea>

        <div class="form-actions">
            <button type="button" class="btn" id="resolve-cancel">Avbryt</button>
            <button type="submit" class="btn btn-primary" id="resolve-submit">Spara</button>
        </div>
    </form>
</dialog>

<?php layout_footer(); ?>
