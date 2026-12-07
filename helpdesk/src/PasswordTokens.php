<?php
/**
 * Engångslänkar för "glömt lösenord" och inbjudningar.
 * Själva token skickas bara i mailet. I databasen lagras en SHA-256-hash.
 */

class PasswordTokens
{
    /**
     * Får kontot sätta lösenord själv? (Inte M365- eller SAML-konton.)
     */
    public static function userCanUsePassword(array $user): bool
    {
        return $user['is_active'] && in_array($user['auth_source'], ['local', 'email'], true);
    }

    /**
     * Skapa en token och returnera den i klartext (för länken).
     */
    public static function create(int $userId, string $purpose): string
    {
        $token = bin2hex(random_bytes(32));

        $expires = $purpose === 'invite'
            ? time() + (int) config('auth.invite_link_days', 7) * 86400
            : time() + (int) config('auth.reset_link_hours', 2) * 3600;

        // Bara en giltig länk åt gången per användare och syfte
        DB::query(
            'UPDATE password_tokens SET used_at = NOW() WHERE user_id = ? AND purpose = ? AND used_at IS NULL',
            [$userId, $purpose]
        );

        DB::insert('password_tokens', [
            'user_id'    => $userId,
            'token_hash' => hash('sha256', $token),
            'purpose'    => $purpose,
            'expires_at' => date('Y-m-d H:i:s', $expires),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    /**
     * Hämta en giltig (oanvänd, ej utgången) token-rad med användaren.
     */
    public static function findValid(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }

        return DB::one(
            'SELECT pt.*, u.email, u.name, u.is_active, u.auth_source
             FROM password_tokens pt
             JOIN users u ON u.id = pt.user_id
             WHERE pt.token_hash = ? AND pt.used_at IS NULL AND pt.expires_at > NOW()',
            [hash('sha256', $token)]
        );
    }

    public static function markUsed(int $tokenId): void
    {
        DB::update('password_tokens', ['used_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $tokenId]);
    }

    /**
     * Skicka mail med länk för återställning av lösenord.
     */
    public static function sendReset(array $user): void
    {
        // Skydd mot att någon fyller en inkorg med återställningsmail
        $recent = DB::value(
            "SELECT 1 FROM password_tokens WHERE user_id = ? AND purpose = 'reset' AND created_at > ?",
            [$user['id'], date('Y-m-d H:i:s', time() - 300)]
        );

        if ($recent) {
            return;
        }

        $token = self::create((int) $user['id'], 'reset');
        $link  = url('reset_password.php', ['token' => $token]);
        $hours = (int) config('auth.reset_link_hours', 2);

        $html = self::mailTemplate(
            $user['name'],
            'Någon (förhoppningsvis du) har bett om att få återställa lösenordet till ditt konto.',
            'Välj nytt lösenord',
            $link,
            "Länken gäller i {$hours} timmar och kan bara användas en gång. Har du inte bett om detta kan du ignorera mailet."
        );

        Mailer::queue($user['email'], $user['name'], 'Återställ ditt lösenord - ' . config('app.name'), $html);
    }

    /**
     * Skicka inbjudan där användaren själv väljer lösenord.
     */
    public static function sendInvite(array $user, ?array $invitedBy = null): void
    {
        $token = self::create((int) $user['id'], 'invite');
        $link  = url('reset_password.php', ['token' => $token]);
        $days  = (int) config('auth.invite_link_days', 7);
        $by    = $invitedBy ? ' av ' . $invitedBy['name'] : '';

        $html = self::mailTemplate(
            $user['name'],
            'Du har bjudits in' . $by . ' till ' . config('app.name') . '. Där kan du se och skapa ärenden och beställningar.',
            'Välj lösenord och logga in',
            $link,
            "Länken gäller i {$days} dagar och kan bara användas en gång."
        );

        Mailer::queue($user['email'], $user['name'], 'Inbjudan till ' . config('app.name'), $html);
    }

    /**
     * Skicka länk till den som registrerat sig själv.
     */
    public static function sendRegistration(array $user): void
    {
        $token = self::create((int) $user['id'], 'invite');
        $link  = url('reset_password.php', ['token' => $token]);
        $days  = (int) config('auth.invite_link_days', 7);

        $html = self::mailTemplate(
            $user['name'],
            'Välkommen till ' . config('app.name') . '! Välj ett lösenord för att aktivera ditt konto. '
                . 'Därefter kan du skapa och följa dina ärenden och beställningar.',
            'Välj lösenord och aktivera kontot',
            $link,
            "Länken gäller i {$days} dagar och kan bara användas en gång. Har du inte registrerat dig kan du ignorera mailet."
        );

        Mailer::queue($user['email'], $user['name'], 'Aktivera ditt konto - ' . config('app.name'), $html);
    }

    private static function mailTemplate(string $name, string $text, string $button, string $link, string $footer): string
    {
        $name    = h($name);
        $text    = h($text);
        $button  = h($button);
        $link    = h($link);
        $footer  = h($footer);
        $appName = h(config('app.name', 'Helpdesk'));

        return <<<HTML
<!DOCTYPE html>
<html lang="sv">
<body style="margin:0;padding:24px 0;background:#f1f5f9;font-family:Segoe UI,Arial,sans-serif;font-size:14px;color:#1f2937;">
    <div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;">
        <div style="font-size:12px;color:#64748b;margin-bottom:12px;">{$appName}</div>
        <p>Hej {$name},</p>
        <p>{$text}</p>
        <p style="margin:24px 0;">
            <a href="{$link}" style="background:#2563eb;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;display:inline-block;">{$button}</a>
        </p>
        <p style="font-size:12px;color:#64748b;">{$footer}</p>
        <p style="font-size:12px;color:#94a3b8;word-break:break-all;">{$link}</p>
    </div>
</body>
</html>
HTML;
    }
}
