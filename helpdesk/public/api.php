<?php
/**
 * AJAX-anrop från ärendesidan. Svarar alltid med JSON.
 */
require __DIR__ . '/../src/bootstrap.php';

$user = Auth::user();

if (!$user) {
    json_response(['ok' => false, 'error' => t('Du är inte inloggad.')], 401);
}

$action = $_GET['action'] ?? '';

// Sökningar är GET (läser bara), allt annat kräver POST + CSRF
if (!in_array($action, ['search_users', 'mention_users', 'notifications', 'notification_count'], true)) {
    if (!is_post()) {
        json_response(['ok' => false, 'error' => t('Fel metod.')], 405);
    }
    csrf_check();
}

// Krav på tvåstegsverifiering som inte är uppfyllt: bara det som behövs på profilsidan fungerar
if (Mfa::mustEnroll($user) && !in_array($action, ['set_theme', 'notifications', 'notification_count', 'notifications_read'], true)) {
    json_response(['ok' => false, 'error' => t('Slå på tvåstegsverifiering under Min profil först.')], 403);
}

$isOperator = Auth::isOperator($user);

/**
 * Hämta ärendet från request och kontrollera behörighet.
 */
function api_ticket(array $user): array
{
    $ticketId = (int) ($_POST['ticket_id'] ?? 0);
    $ticket   = Tickets::find($ticketId);

    if (!$ticket || !Tickets::canView($ticket, $user)) {
        json_response(['ok' => false, 'error' => t('Ärendet hittades inte.')], 404);
    }

    return $ticket;
}

function api_require_operator(bool $isOperator): void
{
    if (!$isOperator) {
        json_response(['ok' => false, 'error' => t('Behörighet saknas.')], 403);
    }
}

try {
    switch ($action) {

        // -------------------------------------------------
        // Ny kommentar med ev. bilagor och statusbyte
        // -------------------------------------------------
        case 'add_comment':
            $ticket   = api_ticket($user);
            $ticketId = (int) $ticket['id'];
            // Formaterad text från redigeraren (rensas på servern) och ren text
            $rich     = RichText::fromRequest('body');
            $body     = $rich['text'];
            $internal = $isOperator && !empty($_POST['internal']);

            // Ett sammanslaget ärende tar inte emot fler svar; de ska till det nya ärendet
            if ($ticket['merged_into'] !== null) {
                json_response(['ok' => false, 'error' => t('Ärendet har slagits ihop med #{id}. Svara där i stället.', ['id' => (int) $ticket['merged_into']])], 409);
            }

            // Stängda ärenden är låsta för användare
            if ($ticket['status'] === 'closed' && !$isOperator) {
                json_response(['ok' => false, 'error' => t('Ärendet är stängt. Skapa ett nytt ärende om du behöver mer hjälp.')], 403);
            }

            // Svar som samtidigt löser eller stänger ärendet: texten är lösningen
            $newStatus = (string) ($_POST['set_status'] ?? '');
            $resolving = $isOperator && in_array($newStatus, ['resolved', 'closed'], true);

            if ($resolving) {
                if (!Checklist::isComplete($ticketId)) {
                    json_response(['ok' => false, 'error' => Checklist::blockedMessage(Checklist::openCount($ticketId))], 422);
                }

                if ($internal) {
                    json_response(['ok' => false, 'error' => t('Lösningen ska synas för användaren. Avmarkera intern anteckning.')], 422);
                }

                if (!array_key_exists((string) ($_POST['resolution_code'] ?? ''), resolution_labels())) {
                    json_response(['ok' => false, 'error' => t('Välj en orsak.')], 422);
                }

                if ($body === '') {
                    json_response(['ok' => false, 'error' => t('Beskriv lösningen i svaret.')], 422);
                }
            }
            $files    = Attachments::normalizeFiles($_FILES['files'] ?? null);
            $hasFiles = (bool) array_filter($files, fn ($f) => $f['error'] !== UPLOAD_ERR_NO_FILE);

            if ($body === '' && !$hasFiles) {
                json_response(['ok' => false, 'error' => t('Skriv något eller bifoga en fil.')], 422);
            }

            $errors = Attachments::validateUploads($files);

            if ($errors) {
                json_response(['ok' => false, 'error' => implode(' ', $errors)], 422);
            }

            if ($body === '') {
                $body = t('(bifogade filer)');
            }

            $commentId = Tickets::addComment($ticketId, (int) $user['id'], $body, $internal, 'web', $rich['html']);
            Attachments::saveUploads($files, $ticketId, $commentId, (int) $user['id']);

            // @-taggade personer blir deltagare och får ett eget mail
            $mentioned = Mentions::process($ticketId, $commentId, $body, (array) ($_POST['mentions'] ?? []), $internal, (int) $user['id']);
            Notifier::mentioned($ticketId, $commentId, $mentioned, (int) $user['id']);

            if ($resolving) {
                Tickets::resolve($ticketId, $newStatus, (string) $_POST['resolution_code'], $body, (int) $user['id'], false);
                Notifier::resolved($ticketId, (int) $user['id']);

                json_response(['ok' => true, 'comment_id' => $commentId]);
            }

            Notifier::commentAdded($ticketId, $commentId, $mentioned);

            // Ett svar från supporten väntar på användaren, om inget annat valts
            if ($isOperator && !$internal && $newStatus === '' && Tickets::pendingOnReply()) {
                $newStatus = 'pending';
            }

            if ($isOperator && array_key_exists($newStatus, status_labels())) {
                $changed = Tickets::setField($ticketId, 'status', $newStatus, (int) $user['id']);

                // Vid intern anteckning har användaren inte fått mail, skicka statusnotis
                if ($changed && $internal) {
                    Notifier::statusChanged($ticketId, $newStatus, (int) $user['id']);
                }
            }

            json_response(['ok' => true, 'comment_id' => $commentId]);

        // -------------------------------------------------
        // Ändra status, prioritet, handläggare eller kategori
        // -------------------------------------------------
        case 'update_field':
            api_require_operator($isOperator);

            $ticket   = api_ticket($user);
            $ticketId = (int) $ticket['id'];
            $field    = (string) ($_POST['field'] ?? '');
            $value    = (string) ($_POST['value'] ?? '');

            $valid = match ($field) {
                'status'      => array_key_exists($value, status_labels()),
                'priority'    => array_key_exists($value, priority_labels()),
                'assigned_to' => $value === '' || (bool) DB::value(
                    "SELECT 1 FROM users WHERE id = ? AND role IN ('operator', 'admin') AND is_active = 1",
                    [(int) $value]
                ),
                'category_id' => $value === '' || (bool) DB::value('SELECT 1 FROM categories WHERE id = ?', [(int) $value]),
                default       => false,
            };

            if (!$valid) {
                json_response(['ok' => false, 'error' => t('Ogiltigt värde.')], 422);
            }

            if ($field === 'status' && in_array($value, ['resolved', 'closed'], true) && !Checklist::isComplete($ticketId)) {
                json_response(['ok' => false, 'error' => Checklist::blockedMessage(Checklist::openCount($ticketId))], 422);
            }

            if ($field === 'status' && in_array($value, ['resolved', 'closed'], true)) {
                json_response(['ok' => false, 'error' => t('Ange orsak och lösning.'), 'needs_resolution' => true], 422);
            }

            $changed = Tickets::setField($ticketId, $field, $value === '' ? null : $value, (int) $user['id']);

            if ($changed && $field === 'status') {
                Notifier::statusChanged($ticketId, $value, (int) $user['id']);
            }

            if ($changed && $field === 'assigned_to' && $value !== '') {
                Notifier::assigned($ticketId, (int) $value, (int) $user['id']);
            }

            json_response(['ok' => true, 'changed' => $changed]);

        // -------------------------------------------------
        // Planerade tider på ett ärende (operatörer)
        // -------------------------------------------------
        case 'save_schedule':
            api_require_operator($isOperator);

            $ticket = api_ticket($user);

            try {
                $scheduleId = Schedules::save(
                    (int) $ticket['id'],
                    (int) ($_POST['schedule_id'] ?? 0) ?: null,
                    [
                        'starts_at' => $_POST['starts_at'] ?? '',
                        'ends_at'   => $_POST['ends_at'] ?? '',
                        'title'     => $_POST['title'] ?? '',
                        'note'      => $_POST['note'] ?? '',
                        'user_ids'  => (array) ($_POST['user_ids'] ?? []),
                        'reminders' => (array) ($_POST['reminders'] ?? []),
                    ],
                    (int) $user['id']
                );
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            json_response(['ok' => true, 'id' => $scheduleId]);

        case 'delete_schedule':
            api_require_operator($isOperator);

            $ticket = api_ticket($user);
            Schedules::delete((int) $ticket['id'], (int) ($_POST['schedule_id'] ?? 0), (int) $user['id']);

            json_response(['ok' => true]);

        // -------------------------------------------------
        // Bocka av en beställd artikel
        // -------------------------------------------------
        case 'set_ordered':
            api_require_operator($isOperator);

            $ticket = api_ticket($user);
            $line   = Catalog::setOrdered(
                (int) $ticket['id'],
                (int) ($_POST['line_id'] ?? 0),
                !empty($_POST['ordered']),
                (int) $user['id']
            );

            if (!$line) {
                json_response(['ok' => false, 'error' => t('Artikeln hittades inte.')], 404);
            }

            json_response([
                'ok'      => true,
                'ordered' => $line['ordered_at'] !== null,
                'when'    => $line['ordered_at'] ? format_datetime($line['ordered_at']) : '',
            ]);

        // -------------------------------------------------
        // Redigera en egen kommentar
        // -------------------------------------------------
        case 'edit_comment':
            $ticket  = api_ticket($user);
            $comment = DB::one('SELECT * FROM comments WHERE id = ?', [(int) ($_POST['comment_id'] ?? 0)]);

            if (!$comment || !Tickets::canEditComment($ticket, $comment, $user)) {
                json_response(['ok' => false, 'error' => t('Du kan inte redigera den här kommentaren.')], 403);
            }

            $rich = RichText::fromRequest('body');

            if ($rich['text'] === '' && !RichText::imageIds((string) $rich['html'])) {
                json_response(['ok' => false, 'error' => t('Kommentaren kan inte vara tom.')], 422);
            }

            $mentioned = Tickets::editComment($comment, (int) $user['id'], $rich['text'], $rich['html'], (array) ($_POST['mentions'] ?? []));
            Notifier::mentioned((int) $ticket['id'], (int) $comment['id'], $mentioned, (int) $user['id']);

            json_response(['ok' => true]);

        // -------------------------------------------------
        // Chefens godkännande av en beställning
        // -------------------------------------------------
        case 'approval_approve':
        case 'approval_reject':
            $ticket = api_ticket($user);

            try {
                $done = $action === 'approval_approve'
                    ? Approvals::approve((int) $ticket['id'], $user)
                    : Approvals::reject((int) $ticket['id'], $user, (string) ($_POST['message'] ?? ''));
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            if (!$done) {
                json_response(['ok' => false, 'error' => t('Beställningen väntar inte längre på ditt godkännande.')], 409);
            }

            json_response(['ok' => true]);

        // -------------------------------------------------
        // Inkorgen: ta emot eller avvisa ett nytt ärende (operatörer)
        // -------------------------------------------------
        case 'inbox_accept':
            api_require_operator($isOperator);

            $ticket = api_ticket($user);

            // Kategorier och prioritet från dialogen (null = lämna som de är)
            $acceptCategories = null;
            $acceptPriority   = null;

            if (!empty($_POST['set_fields'])) {
                $acceptCategories = array_map('intval', (array) ($_POST['category_ids'] ?? []));
                $acceptPriority   = (string) ($_POST['priority'] ?? '');

                if (!array_key_exists($acceptPriority, priority_labels())) {
                    json_response(['ok' => false, 'error' => t('Välj en prioritet.')], 422);
                }
            }

            $accepted = Inbox::accept(
                (int) $ticket['id'],
                (int) $user['id'],
                !empty($_POST['assign']),
                $acceptCategories,
                $acceptPriority,
                !empty($_POST['assignee_id']) ? (int) $_POST['assignee_id'] : null
            );

            if (!$accepted) {
                json_response(['ok' => false, 'error' => t('Ärendet ligger inte i inkorgen längre.')], 409);
            }

            json_response(['ok' => true, 'inbox' => Inbox::count()]);

        case 'inbox_reject':
            api_require_operator($isOperator);

            $ticket = api_ticket($user);

            try {
                $done = Inbox::reject(
                    (int) $ticket['id'],
                    (int) $user['id'],
                    (string) ($_POST['resolution_code'] ?? ''),
                    (string) ($_POST['resolution_text'] ?? '')
                );
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            if (!$done) {
                json_response(['ok' => false, 'error' => t('Ärendet ligger inte i inkorgen längre.')], 409);
            }

            json_response(['ok' => true, 'inbox' => Inbox::count()]);

        // -------------------------------------------------
        // Checklista (operatörer)
        // -------------------------------------------------
        case 'checklist_add':
        case 'checklist_toggle':
        case 'checklist_delete':
            api_require_operator($isOperator);

            $ticket   = api_ticket($user);
            $ticketId = (int) $ticket['id'];
            $itemId   = (int) ($_POST['item_id'] ?? 0);

            if ($action === 'checklist_add') {
                if (Checklist::add($ticketId, (string) ($_POST['title'] ?? ''), (int) $user['id']) === null) {
                    json_response(['ok' => false, 'error' => t('Skriv vad som ska göras.')], 422);
                }
            } elseif ($action === 'checklist_toggle') {
                Checklist::setDone($ticketId, $itemId, !empty($_POST['done']), (int) $user['id']);
            } else {
                Checklist::delete($ticketId, $itemId, (int) $user['id']);
            }

            json_response(['ok' => true, 'items' => Checklist::forClient($ticketId)]);

        // -------------------------------------------------
        // Kategorier på ett ärende (flera)
        // -------------------------------------------------
        case 'set_categories':
            api_require_operator($isOperator);

            $ticket   = api_ticket($user);
            $ticketId = (int) $ticket['id'];
            $ids      = array_map('intval', (array) ($_POST['ids'] ?? []));

            $changed = Tickets::setCategories($ticketId, $ids, (int) $user['id']);

            json_response(['ok' => true, 'changed' => $changed, 'categories' => Tickets::categories($ticketId)]);

        // -------------------------------------------------
        // Användaren markerar sitt eget ärende som löst
        // -------------------------------------------------
        case 'resolve':
            api_require_operator($isOperator);

            $ticket = api_ticket($user);

            try {
                Tickets::resolve(
                    (int) $ticket['id'],
                    (string) ($_POST['status'] ?? ''),
                    (string) ($_POST['resolution_code'] ?? ''),
                    (string) ($_POST['resolution_text'] ?? ''),
                    (int) $user['id']
                );
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            Notifier::resolved((int) $ticket['id'], (int) $user['id']);
            json_response(['ok' => true]);

        case 'resolve_own':
            $ticket   = api_ticket($user);
            $ticketId = (int) $ticket['id'];

            if (in_array($ticket['status'], ['resolved', 'closed'], true)) {
                json_response(['ok' => true]);
            }

            try {
                Tickets::resolve($ticketId, 'resolved', 'user_solved', (string) ($_POST['resolution_text'] ?? ''), (int) $user['id']);
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            Notifier::resolved($ticketId, (int) $user['id']);
            json_response(['ok' => true]);

        // -------------------------------------------------
        // Deltagare
        // -------------------------------------------------
        // -------------------------------------------------
        // Tidrapportering (operatörer)
        // -------------------------------------------------
        case 'add_time':
            api_require_operator($isOperator);

            if (!TimeEntries::enabled()) {
                json_response(['ok' => false, 'error' => t('Tidrapportering är avstängd.')], 403);
            }

            $ticket = api_ticket($user);
            $rows   = json_decode((string) ($_POST['rows'] ?? ''), true);

            // Äldre klient: en enda rad i vanliga fält
            if (!is_array($rows)) {
                $rows = [[
                    'time' => $_POST['time'] ?? '',
                    'date' => $_POST['date'] ?? '',
                    'note' => $_POST['note'] ?? '',
                ]];
            }

            if (!$rows || count($rows) > 50) {
                json_response(['ok' => false, 'error' => t('Ange mellan 1 och 50 rader.')], 422);
            }

            try {
                // Alla rader sparas, eller ingen
                DB::transaction(function () use ($rows, $ticket, $user) {
                    foreach (array_values($rows) as $i => $row) {
                        if (!is_array($row)) {
                            throw new InvalidArgumentException(t('Ogiltig rad.'));
                        }

                        try {
                            TimeEntries::add(
                                (int) $ticket['id'],
                                (int) $user['id'],
                                (string) ($row['time'] ?? ''),
                                (string) ($row['note'] ?? ''),
                                (string) ($row['date'] ?? '')
                            );
                        } catch (InvalidArgumentException $e) {
                            $message = count($rows) > 1
                                ? t('Rad {n}: {error}', ['n' => $i + 1, 'error' => $e->getMessage()])
                                : $e->getMessage();

                            throw new InvalidArgumentException($message);
                        }
                    }
                });
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            json_response(['ok' => true, 'added' => count($rows)]);

        case 'delete_time':
            api_require_operator($isOperator);

            $ticket  = api_ticket($user);
            $entryId = (int) ($_POST['entry_id'] ?? 0);

            // Posten måste höra till ärendet som behörigheten kontrollerades för
            if (!DB::value('SELECT 1 FROM time_entries WHERE id = ? AND ticket_id = ?', [$entryId, (int) $ticket['id']])) {
                json_response(['ok' => false, 'error' => t('Posten finns inte.')], 404);
            }

            try {
                TimeEntries::delete($entryId, $user);
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 403);
            }

            json_response(['ok' => true]);

        // Slå ihop: visa vilket ärende numret leder till innan operatören bekräftar
        case 'merge_preview':
            api_require_operator($isOperator);

            $source   = api_ticket($user);
            $targetId = (int) ltrim((string) ($_POST['target'] ?? ''), '#');
            $target   = $targetId > 0 ? Tickets::find($targetId) : null;

            if (!$target || (int) $target['id'] === (int) $source['id']) {
                json_response(['ok' => false, 'error' => t('Ärendet finns inte.')], 404);
            }

            json_response([
                'ok'     => true,
                'ticket' => [
                    'id'        => (int) $target['id'],
                    'subject'   => $target['subject'],
                    'requester' => $target['requester_name'],
                    'status'    => status_labels()[$target['status']] ?? $target['status'],
                    'merged'    => $target['merged_into'] !== null ? (int) $target['merged_into'] : null,
                ],
            ]);

        case 'merge':
            api_require_operator($isOperator);

            $source   = api_ticket($user);
            $targetId = (int) ($_POST['target'] ?? 0);

            try {
                Tickets::merge((int) $source['id'], $targetId, (int) $user['id']);
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            json_response(['ok' => true, 'url' => url('ticket.php', ['id' => $targetId])]);

        case 'add_participant':
            api_require_operator($isOperator);

            $ticket = api_ticket($user);
            $email  = trim((string) ($_POST['email'] ?? ''));

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                json_response(['ok' => false, 'error' => t('Ogiltig e-postadress.')], 422);
            }

            if (Users::isServiceAccount($email)) {
                json_response(['ok' => false, 'error' => t('API-konton kan inte läggas till som deltagare.')], 422);
            }

            $participant = Users::findOrCreate($email, '', 'email');

            if (Tickets::addParticipant((int) $ticket['id'], (int) $participant['id'], (int) $user['id'])) {
                Notifier::participantAdded((int) $ticket['id'], (int) $participant['id'], (int) $user['id']);
            }

            json_response(['ok' => true]);

        case 'remove_participant':
            api_require_operator($isOperator);

            $ticket = api_ticket($user);
            $ok     = Tickets::removeParticipant((int) $ticket['id'], (int) ($_POST['user_id'] ?? 0), (int) $user['id']);

            json_response(['ok' => $ok, 'error' => $ok ? null : t('Kunde inte ta bort deltagaren.')]);

        // -------------------------------------------------
        // Att göra (operatörer)
        // -------------------------------------------------
        case 'todo_add':
            api_require_operator($isOperator);

            $list = Todos::findForUser((int) ($_POST['list_id'] ?? 0), (int) $user['id']);

            if (!$list) {
                json_response(['ok' => false, 'error' => t('Listan hittades inte.')], 404);
            }

            try {
                $itemId = Todos::addItem(
                    $list,
                    (int) $user['id'],
                    (string) ($_POST['title'] ?? ''),
                    ($_POST['due_date'] ?? '') !== '' ? (string) $_POST['due_date'] : null,
                    ($_POST['assigned_to'] ?? '') !== '' ? (int) $_POST['assigned_to'] : null
                );
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            json_response(['ok' => true, 'id' => $itemId]);

        case 'todo_toggle':
        case 'todo_delete':
            api_require_operator($isOperator);

            $item = Todos::findItemForUser((int) ($_POST['id'] ?? 0), (int) $user['id']);

            if (!$item) {
                json_response(['ok' => false, 'error' => t('Punkten hittades inte.')], 404);
            }

            if ($action === 'todo_toggle') {
                json_response(['ok' => true, 'done' => Todos::toggleItem($item, (int) $user['id'])]);
            }

            Todos::deleteItem($item);
            json_response(['ok' => true]);

        // -------------------------------------------------
        // Instruktioner: bilduppladdning och förhandsgranskning (operatörer)
        // -------------------------------------------------
        case 'kb_upload':
            api_require_operator($isOperator);

            try {
                $imageId = Kb::storeImage($_FILES['image'] ?? [], (int) $user['id']);
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            json_response(['ok' => true, 'id' => $imageId, 'tag' => '[bild:' . $imageId . ']']);

        case 'kb_images':
            api_require_operator($isOperator);

            json_response(['ok' => true, 'images' => Kb::library()]);

        case 'kb_image_delete':
            api_require_operator($isOperator);

            try {
                foreach ((array) ($_POST['ids'] ?? [$_POST['id'] ?? 0]) as $imageId) {
                    Kb::deleteImage((int) $imageId);
                }
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            json_response(['ok' => true]);

        case 'kb_preview':
            api_require_operator($isOperator);

            json_response(['ok' => true, 'html' => Kb::render((string) ($_POST['body'] ?? ''))]);

        // -------------------------------------------------
        // Sök grupper i Entra ID (administratörer)
        // -------------------------------------------------
        case 'm365_groups':
            if (!Auth::isAdmin($user)) {
                json_response(['ok' => false, 'error' => t('Behörighet saknas.')], 403);
            }

            try {
                $groups = M365Roles::searchGroups((string) ($_POST['q'] ?? ''));
            } catch (Throwable $e) {
                json_response(['ok' => false, 'error' => t('Kunde inte söka i Entra ID. Saknas behörigheten GroupMember.Read.All?')], 502);
            }

            json_response(['ok' => true, 'groups' => $groups]);

        // -------------------------------------------------
        // Tema (auto / ljust / mörkt)
        // -------------------------------------------------
        case 'set_theme':
            $theme = (string) ($_POST['theme'] ?? 'auto');

            if (!in_array($theme, ['auto', 'light', 'dark'], true)) {
                $theme = 'auto';
            }

            DB::update('users', ['theme' => $theme], 'id = :id', ['id' => $user['id']]);
            json_response(['ok' => true, 'theme' => $theme]);

        // -------------------------------------------------
        // Bild som klistras in i texten (nytt ärende eller kommentar)
        // -------------------------------------------------
        case 'upload_inline':
            $file = $_FILES['image'] ?? null;

            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                json_response(['ok' => false, 'error' => t('Bilden kunde inte laddas upp.')], 422);
            }

            try {
                $imageId = Attachments::storeInline($file, (int) $user['id']);
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            json_response(['ok' => true, 'id' => $imageId, 'url' => url('attachment.php', ['id' => $imageId, 'inline' => 1])]);

        // -------------------------------------------------
        // Kolumner i ärendelistan (ordning och synlighet per användare)
        // -------------------------------------------------
        case 'save_columns':
            TicketColumns::save(
                (int) $user['id'],
                (array) ($_POST['order'] ?? []),
                (array) ($_POST['hidden'] ?? [])
            );

            json_response(['ok' => true]);

        // -------------------------------------------------
        // Notiser i webben
        // -------------------------------------------------
        case 'notifications':
            json_response([
                'ok'            => true,
                'unread'        => Notifications::unreadCount((int) $user['id']),
                'notifications' => Notifications::latest((int) $user['id']),
            ]);

        case 'notification_count':
            json_response([
                'ok'     => true,
                'unread' => Notifications::unreadCount((int) $user['id']),
                'inbox'  => $isOperator ? Inbox::count() : 0,
            ]);

        case 'notifications_read':
            $ids = isset($_POST['ids']) ? (array) $_POST['ids'] : null;
            Notifications::markRead((int) $user['id'], $ids);

            json_response(['ok' => true, 'unread' => Notifications::unreadCount((int) $user['id'])]);

        // -------------------------------------------------
        // Förslag när man @-taggar (alla inloggade)
        // -------------------------------------------------
        case 'mention_users':
            $term  = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
            $users = array_values(array_filter(
                Users::search($term, 8, $user),
                fn ($candidate) => (int) $candidate['id'] !== (int) $user['id']
            ));

            // I interna anteckningar går det bara att tagga operatörer
            if (!empty($_GET['internal'])) {
                $users = array_values(array_filter($users, fn ($candidate) => in_array($candidate['role'], ['operator', 'admin'], true)));
            }

            json_response(['ok' => true, 'users' => array_map(fn ($candidate) => [
                'id'       => (int) $candidate['id'],
                'name'     => $candidate['name'],
                'email'    => $candidate['email'],
                'operator' => in_array($candidate['role'], ['operator', 'admin'], true),
            ], $users)]);

        // -------------------------------------------------
        // Autocomplete för användare (bara operatörer)
        // -------------------------------------------------
        case 'search_users':
            api_require_operator($isOperator);

            $term = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

            json_response(['ok' => true, 'users' => Users::search($term)]);

        default:
            json_response(['ok' => false, 'error' => t('Okänd åtgärd.')], 400);
    }
} catch (Throwable $e) {
    error_log('Helpdesk API: ' . $e->getMessage());

    $message = config('app.debug', false) ? $e->getMessage() : t('Ett fel uppstod.');
    json_response(['ok' => false, 'error' => $message], 500);
}
