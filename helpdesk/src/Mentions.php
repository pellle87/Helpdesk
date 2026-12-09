<?php
/**
 * @-taggning i ärenden och kommentarer.
 *
 * Webbläsaren skickar med id:n för personer som valts i förslagslistan
 * (mentions[]). Servern godkänner bara de personer vars "@Namn" faktiskt
 * står kvar i texten, så att en borttagen taggning inte ger något mail.
 */

class Mentions
{
    /**
     * Kontrollera taggningarna, spara dem och lägg till de taggade som deltagare.
     * Returnerar id:n för de som ska få mail.
     *
     * @param int[] $userIds
     * @return int[]
     */
    public static function process(int $ticketId, int $commentId, string $body, array $userIds, bool $internal, int $byUserId): array
    {
        $users = self::validate($body, $userIds, $internal, $byUserId);

        foreach ($users as $mentioned) {
            DB::insert('comment_mentions', [
                'comment_id' => $commentId,
                'user_id'    => (int) $mentioned['id'],
            ]);

            // En taggad användare måste kunna se ärendet. Interna anteckningar
            // taggar bara operatörer, som redan ser allt.
            if (!$internal) {
                Tickets::addParticipant($ticketId, (int) $mentioned['id'], $byUserId);
            }
        }

        return array_map(fn ($mentioned) => (int) $mentioned['id'], $users);
    }

    /**
     * Personer som får taggas i texten.
     */
    public static function validate(string $body, array $userIds, bool $internal, int $byUserId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn ($id) => $id > 0)));
        $ids = array_slice($ids, 0, 20);

        if (!$ids) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $users        = DB::all(
            "SELECT id, name, email, role, language, notify_email, is_active
             FROM users
             WHERE id IN ({$placeholders}) AND is_active = 1",
            $ids
        );

        $author = Users::find($byUserId);

        return array_values(array_filter($users, function ($candidate) use ($body, $internal, $byUserId, $author) {
            if ((int) $candidate['id'] === $byUserId || Users::isServiceAccount($candidate)) {
                return false;
            }

            // Samma urval som i förslagen: vanliga användare taggar operatörer och kollegor
            if (!$author || !Users::canSee($author, (int) $candidate['id'])) {
                return false;
            }

            // Interna anteckningar syns bara för operatörer
            if ($internal && !in_array($candidate['role'], ['operator', 'admin'], true)) {
                return false;
            }

            return mb_stripos($body, '@' . $candidate['name']) !== false;
        }));
    }

    /**
     * Namn som taggats per kommentar: [comment_id => ['Anna Lind', ...]].
     *
     * @param int[] $commentIds
     */
    public static function namesForComments(array $commentIds): array
    {
        $commentIds = array_values(array_filter(array_map('intval', $commentIds)));

        if (!$commentIds) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($commentIds), '?'));
        $rows         = DB::all(
            "SELECT cm.comment_id, u.name
             FROM comment_mentions cm
             JOIN users u ON u.id = cm.user_id
             WHERE cm.comment_id IN ({$placeholders})",
            $commentIds
        );

        $names = [];

        foreach ($rows as $row) {
            $names[(int) $row['comment_id']][] = $row['name'];
        }

        return $names;
    }

    /**
     * Markera taggningar i redan HTML-escapad text.
     */
    public static function highlight(string $html, array $names): string
    {
        if (!$names) {
            return $html;
        }

        // Längsta namnen först så att "Anna Lindberg" vinner över "Anna Lind".
        // Allt görs i ett svep så att ingen markering hamnar inuti en annan.
        usort($names, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        $alternatives = implode('|', array_map(fn ($name) => preg_quote(h($name), '/'), $names));

        return preg_replace(
            '/@(?:' . $alternatives . ')(?![\p{L}\p{N}])/iu',
            '<span class="mention">$0</span>',
            $html
        );
    }
}
