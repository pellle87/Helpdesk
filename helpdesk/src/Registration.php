<?php
/**
 * Självregistrering för lokala konton.
 *
 * Bara adresser på de tillåtna domänerna kan registrera sig. Kontot skapas
 * utan lösenord och en länk skickas till adressen, så bara den som läser
 * mailen kan välja lösenord och logga in.
 */

class Registration
{
    public static function enabled(): bool
    {
        return config('auth.local_enabled', true)
            && DB::getSetting('registration_enabled') === '1'
            && self::domains() !== [];
    }

    /**
     * Tillåtna domäner, t.ex. ['example.se', '*.example.se'].
     */
    public static function domains(): array
    {
        return self::parseDomains((string) DB::getSetting('registration_domains'));
    }

    /**
     * Gör om text (en domän per rad eller kommaseparerat) till en ren lista.
     * Ogiltiga rader returneras i $invalid.
     */
    public static function parseDomains(string $text, array &$invalid = []): array
    {
        $domains = [];
        $invalid = [];

        foreach (preg_split('/[\s,;]+/', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $domain) {
            $domain   = ltrim($domain, '@');
            $wildcard = str_starts_with($domain, '*.');
            $host     = $wildcard ? substr($domain, 2) : $domain;

            if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
                $invalid[] = $domain;
                continue;
            }

            $domains[] = ($wildcard ? '*.' : '') . $host;
        }

        return array_values(array_unique($domains));
    }

    /**
     * Får adressen registrera sig? "*.example.se" tillåter även underdomäner.
     */
    public static function domainAllowed(string $email): bool
    {
        $domain = mb_strtolower((string) substr(strrchr($email, '@') ?: '', 1));

        if ($domain === '') {
            return false;
        }

        foreach (self::domains() as $allowed) {
            if (str_starts_with($allowed, '*.')) {
                $base = substr($allowed, 2);

                if ($domain === $base || str_ends_with($domain, '.' . $base)) {
                    return true;
                }
            } elseif ($domain === $allowed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Registrera en adress. Skickar en länk för att välja lösenord.
     * Ger samma resultat oavsett om kontot redan fanns, så att ingen kan
     * ta reda på vilka konton som finns.
     */
    public static function register(string $email, string $name): void
    {
        $email = mb_strtolower(trim($email));
        $user  = Users::findByEmail($email);

        if ($user) {
            // Befintligt konto utan lösenord (t.ex. skapat från ett mail) kan aktiveras
            if (PasswordTokens::userCanUsePassword($user)) {
                PasswordTokens::sendReset($user);
            }

            return;
        }

        $name = trim($name);

        if ($name === '' || Users::isPlaceholderName($name, $email)) {
            $name = Users::nameFromEmail($email);
        }

        $id = DB::insert('users', [
            'email'       => $email,
            'name'        => mb_substr($name, 0, 255),
            'role'        => 'user',
            'auth_source' => 'local',
        ]);

        PasswordTokens::sendRegistration(Users::find($id));
    }
}
