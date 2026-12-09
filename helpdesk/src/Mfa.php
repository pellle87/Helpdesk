<?php
/**
 * Krav på tvåstegsverifiering (engångskod från app eller passkey), styrt per roll
 * under Administration → System.
 *
 * Kravet gäller konton som loggar in med lösenord. Konton från Microsoft 365 eller SSO
 * loggar in hos sin identitetsleverantör, där MFA styrs.
 */

class Mfa
{
    public const SETTINGS = [
        'user'     => 'mfa_required_user',
        'operator' => 'mfa_required_operator',
        'manager'  => 'mfa_required_manager',
    ];

    /**
     * Sidor som går att nå innan kravet är uppfyllt.
     */
    private const ALLOWED_SCRIPTS = ['profile.php', 'passkey.php', 'logout.php'];

    public static function setting(string $group): bool
    {
        return isset(self::SETTINGS[$group]) && DB::getSetting(self::SETTINGS[$group]) === '1';
    }

    /**
     * Omfattas användaren av kravet?
     */
    public static function required(array $user): bool
    {
        if (!in_array($user['auth_source'], ['local', 'email'], true)) {
            return false;
        }

        if ($user['role'] === 'user' && self::setting('user')) {
            return true;
        }

        if (in_array($user['role'], ['operator', 'admin'], true) && self::setting('operator')) {
            return true;
        }

        return self::setting('manager') && Kb::isManager($user);
    }

    public static function hasPasskey(array $user): bool
    {
        return config('auth.passkeys_enabled', true) && Passkeys::forUser((int) $user['id']) !== [];
    }

    /**
     * Har användaren en engångskod eller en passkey?
     */
    public static function satisfied(array $user): bool
    {
        return Totp::isEnabled($user) || self::hasPasskey($user);
    }

    /**
     * Måste användaren slå på tvåstegsverifiering innan hen kan använda helpdesken?
     */
    public static function mustEnroll(array $user): bool
    {
        return self::required($user) && !self::satisfied($user);
    }

    /**
     * Skicka användaren till profilen om kravet inte är uppfyllt.
     * Anropas från Auth::requireLogin().
     */
    public static function enforce(array $user): void
    {
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));

        if (in_array($script, self::ALLOWED_SCRIPTS, true) && !str_contains((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/admin/')) {
            return;
        }

        if (!self::mustEnroll($user)) {
            return;
        }

        redirect('profile.php#totp');
    }

    /**
     * Får användaren logga in med bara lösenord?
     * Den som omfattas av kravet och bara har passkey (ingen engångskod) ska logga in med passkeyn,
     * annars skulle lösenordet ensamt räcka.
     */
    public static function passwordOnlyBlocked(array $user): bool
    {
        return self::required($user) && !Totp::isEnabled($user) && self::hasPasskey($user);
    }

    /**
     * Får användaren ta bort sin engångskod eller passkey utan att bryta mot kravet?
     */
    public static function canRemoveTotp(array $user): bool
    {
        return !self::required($user) || self::hasPasskey($user);
    }

    public static function canRemovePasskey(array $user): bool
    {
        if (!self::required($user) || Totp::isEnabled($user)) {
            return true;
        }

        return count(Passkeys::forUser((int) $user['id'])) > 1;
    }
}
