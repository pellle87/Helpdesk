<?php
/**
 * Inkommande API för system som skapar ärenden, t.ex. larm från VM Monitor.
 *
 * Anrop: POST med JSON och rubriken "Authorization: Bearer <token>".
 * Token skapas under Administration → API och behöver behörigheten "alerts".
 * För allt annat (läsa ärenden, inkorg, statistik ...) finns rest.php.
 *
 * Fält:
 *   ref      Larmets id. Samma id ger samma ärende (krävs)
 *   state    "problem" (standard) eller "ok" när larmet är åtgärdat
 *   event    valfritt: "alarm", "repeat" eller "ok" (repeat blir bara en intern anteckning)
 *   subject  ärendets rubrik
 *   body     text
 *   priority valfritt: low, normal, high, urgent (annars tokenens standard)
 *
 * GET (med token) svarar {"ok":true,"version":"..."} och kan användas för att testa anslutningen.
 */
require __DIR__ . '/../src/bootstrap.php';

// Inget i detta API använder sessionen
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

/**
 * Bromsa gissning av tokens: samma adress får högst 20 felaktiga försök per 10 minuter.
 */
function integration_throttle(bool $failed): bool
{
    $file = sys_get_temp_dir() . '/helpdesk-api-' . md5((string) ($_SERVER['REMOTE_ADDR'] ?? '')) . '.json';
    $data = @json_decode((string) @file_get_contents($file), true);
    $now  = time();
    $list = array_values(array_filter(
        is_array($data) ? $data : [],
        fn ($t) => is_int($t) && $t > $now - 600
    ));

    if ($failed) {
        $list[] = $now;
        @file_put_contents($file, json_encode($list), LOCK_EX);
    }

    return count($list) >= 20;
}

if (integration_throttle(false)) {
    json_response(['ok' => false, 'error' => t('För många felaktiga försök. Vänta en stund.')], 429);
}

$token = ApiTokens::authenticate(ApiTokens::fromRequest());

if (!$token) {
    integration_throttle(true);
    usleep(300000);
    json_response(['ok' => false, 'error' => t('Ogiltig token.')], 401);
}

if (!ApiTokens::can($token, 'alerts')) {
    json_response(['ok' => false, 'error' => t('Token saknar behörigheten {scope}.', ['scope' => 'alerts'])], 403);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    json_response(['ok' => true, 'version' => APP_VERSION, 'token' => $token['name']]);
}

if (!is_post()) {
    json_response(['ok' => false, 'error' => t('Fel metod.')], 405);
}

$raw = file_get_contents('php://input', false, null, 0, 65537);

if ($raw === false || strlen($raw) > 65536) {
    json_response(['ok' => false, 'error' => t('För stor begäran.')], 413);
}

$in = json_decode($raw, true);

if (!is_array($in)) {
    json_response(['ok' => false, 'error' => t('Skicka JSON.')], 400);
}

$ref = mb_substr(trim((string) ($in['ref'] ?? '')), 0, 190);

if ($ref === '') {
    json_response(['ok' => false, 'error' => t('Fältet ref saknas.')], 422);
}

$userId = (int) $token['user_id'];
$event  = (string) ($in['event'] ?? '');
$state  = (string) ($in['state'] ?? ($event === 'ok' ? 'ok' : 'problem'));
$state  = $state === 'ok' ? 'ok' : 'problem';
$body   = trim((string) ($in['body'] ?? ''));
$body   = mb_substr($body, 0, 20000);

$subject = trim(preg_replace('/\s+/', ' ', (string) ($in['subject'] ?? '')));
$subject = mb_substr($subject !== '' ? $subject : $ref, 0, 255);

$priority = (string) ($in['priority'] ?? '');

if (!array_key_exists($priority, priority_labels())) {
    $priority = (string) $token['priority'];
}

try {
    // Pågående ärende för samma larm (löst och stängt räknas inte)
    $open = DB::one(
        "SELECT id, priority FROM tickets
         WHERE external_ref = ? AND requester_id = ? AND status NOT IN ('resolved', 'closed')
         ORDER BY id DESC LIMIT 1",
        [$ref, $userId]
    );

    $result = function (string $action, ?int $ticketId) {
        json_response([
            'ok'        => true,
            'action'    => $action,
            'ticket_id' => $ticketId,
            'url'       => $ticketId ? url('ticket.php', ['id' => $ticketId]) : null,
        ]);
    };

    // -------------------------------------------------
    // Larmet är åtgärdat
    // -------------------------------------------------
    if ($state === 'ok') {
        if (!$open) {
            $result('ignored', null);
        }

        $ticketId = (int) $open['id'];
        $text     = $body !== '' ? $body : t('Larmet är åtgärdat.');

        if ($token['auto_resolve'] && Checklist::isComplete($ticketId)) {
            Tickets::resolve($ticketId, 'resolved', 'solved', $text, $userId, true);
            Notifier::resolved($ticketId, $userId);
            $result('resolved', $ticketId);
        }

        $commentId = Tickets::addComment($ticketId, $userId, $text, false, 'web');
        Notifier::commentAdded($ticketId, $commentId);
        $result('commented', $ticketId);
    }

    // -------------------------------------------------
    // Larm som pågår
    // -------------------------------------------------
    if ($open) {
        $ticketId = (int) $open['id'];
        $order    = array_keys(priority_labels());

        // Högre prioritet höjer ärendet, men sänker det aldrig
        if (array_search($priority, $order, true) > array_search((string) $open['priority'], $order, true)) {
            Tickets::setField($ticketId, 'priority', $priority, $userId);
        }

        $text      = $body !== '' ? $body : t('Larmet fortsätter.');
        $internal  = $event === 'repeat';
        $commentId = Tickets::addComment($ticketId, $userId, $text, $internal, 'web');
        Notifier::commentAdded($ticketId, $commentId);

        $result('commented', $ticketId);
    }

    $created = Tickets::create([
        'subject'      => $subject,
        'body'         => $body !== '' ? $body : $subject,
        'requester_id' => $userId,
        'created_by'   => $userId,
        'category_id'  => $token['category_id'] ? (int) $token['category_id'] : null,
        'priority'     => $priority,
        'source'       => 'api',
        'ticket_type'  => 'incident',
    ]);

    DB::update('tickets', ['external_ref' => $ref], 'id = :id', ['id' => (int) $created['ticket_id']]);
    Notifier::ticketCreated((int) $created['ticket_id'], (int) $created['comment_id']);

    $result('created', (int) $created['ticket_id']);
} catch (Throwable $e) {
    error_log('Helpdesk API: ' . $e->getMessage() . ' i ' . $e->getFile() . ':' . $e->getLine());
    json_response(['ok' => false, 'error' => t('Serverfel.')], 500);
}
