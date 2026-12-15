<?php
/**
 * Inloggning med Microsoft 365 / Entra ID (OpenID Connect, authorization code flow).
 */

class M365Login
{
    /**
     * Är kontot avstängt eller borttaget i Entra ID?
     *
     * Används när ett M365-konto loggar in med passkey, som annars inte går via Microsoft.
     * Kräver programbehörigheten User.Read.All. Om Graph inte svarar (t.ex. saknad behörighet)
     * räknas kontot som aktivt, så att inloggningen inte slutar fungera.
     */
    public static function disabledInEntra(array $user): bool
    {
        $oid = (string) ($user['m365_oid'] ?? '');

        if ($user['auth_source'] !== 'm365' || $oid === '' || config('m365.client_secret', '') === '') {
            return false;
        }

        try {
            $result = Graph::call('GET', '/users/' . rawurlencode($oid) . '?$select=accountEnabled');
        } catch (Throwable $e) {
            // Användaren finns inte längre i katalogen
            if (str_contains($e->getMessage(), ' gav 404:')) {
                return true;
            }

            error_log('Helpdesk: kunde inte kontrollera kontot i Entra ID: ' . $e->getMessage());
            return false;
        }

        return ($result['accountEnabled'] ?? true) === false;
    }

    public static function enabled(): bool
    {
        return Modules::enabled('m365') && (bool) config('m365.login_enabled', false);
    }

    public static function redirectUri(): string
    {
        return url('oauth_m365.php');
    }

    private static function endpoint(string $type): string
    {
        return sprintf(
            'https://login.microsoftonline.com/%s/oauth2/v2.0/%s',
            rawurlencode(config('m365.tenant_id')),
            $type
        );
    }

    /**
     * URL till Microsofts inloggningssida.
     */
    public static function authorizeUrl(): string
    {
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));

        // PKCE (RFC 7636): en slumpad kod per inloggning. Microsoft får bara dess
        // SHA-256-hash nu, och koden själv när token hämtas. En inloggningskod som
        // fångas upp eller smugglas in i någon annans inloggning går då inte att använda.
        $verifier = self::base64Url(random_bytes(32));

        $_SESSION['m365_state']    = $state;
        $_SESSION['m365_nonce']    = $nonce;
        $_SESSION['m365_verifier'] = $verifier;

        return self::endpoint('authorize') . '?' . http_build_query([
            'client_id'     => config('m365.client_id'),
            'response_type' => 'code',
            'redirect_uri'  => self::redirectUri(),
            'response_mode' => 'query',
            'scope'         => 'openid profile email',
            'state'                 => $state,
            'nonce'                 => $nonce,
            'code_challenge'        => self::base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'prompt'                => 'select_account',
        ]);
    }

    /**
     * Base64url utan utfyllnad (RFC 7636, avsnitt 4).
     */
    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Hantera svaret från Microsoft. Returnerar användaren eller kastar ett fel.
     */
    public static function handleCallback(array $query): array
    {
        if (!empty($query['error'])) {
            throw new RuntimeException(t('Microsoft returnerade ett fel: ') . ($query['error_description'] ?? $query['error']));
        }

        $state    = $_SESSION['m365_state'] ?? '';
        $nonce    = $_SESSION['m365_nonce'] ?? '';
        $verifier = $_SESSION['m365_verifier'] ?? '';
        unset($_SESSION['m365_state'], $_SESSION['m365_nonce'], $_SESSION['m365_verifier']);

        if ($state === '' || !hash_equals($state, (string) ($query['state'] ?? ''))) {
            throw new RuntimeException(t('Ogiltigt state. Försök logga in igen.'));
        }

        if ($verifier === '') {
            throw new RuntimeException(t('Inloggningen har gått ut. Försök logga in igen.'));
        }

        if (empty($query['code'])) {
            throw new RuntimeException(t('Ingen kod mottogs från Microsoft.'));
        }

        $response = Http::request('POST', self::endpoint('token'), ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'client_id'     => config('m365.client_id'),
            'client_secret' => config('m365.client_secret'),
            'grant_type'    => 'authorization_code',
            'code'          => $query['code'],
            'redirect_uri'  => self::redirectUri(),
            'scope'         => 'openid profile email',
            'code_verifier' => $verifier,
        ]);

        if ($response['status'] !== 200 || empty($response['json']['id_token'])) {
            throw new RuntimeException(t('Kunde inte hämta token från Microsoft.'));
        }

        // id_token hämtades direkt från Microsoft över TLS, så signaturen behöver inte
        // verifieras här (OIDC Core 3.1.3.7). Övriga claims kontrolleras.
        $claims = self::decodeJwtPayload($response['json']['id_token']);

        if (($claims['aud'] ?? '') !== config('m365.client_id')) {
            throw new RuntimeException(t('Token är inte utfärdad för denna applikation.'));
        }

        if (($claims['exp'] ?? 0) < time()) {
            throw new RuntimeException(t('Token har gått ut.'));
        }

        if (!hash_equals($nonce, (string) ($claims['nonce'] ?? ''))) {
            throw new RuntimeException(t('Ogiltig nonce.'));
        }

        if (($claims['tid'] ?? '') !== config('m365.tenant_id')) {
            throw new RuntimeException(t('Kontot tillhör inte rätt organisation.'));
        }

        return self::resolveUser($claims);
    }

    /**
     * Hitta eller skapa användaren utifrån claims i id_token.
     */
    private static function resolveUser(array $claims): array
    {
        $oid   = (string) ($claims['oid'] ?? '');
        // UPN (preferred_username) styrs av organisationen och är unik i katalogen.
        // E-postanspråket används bara om UPN inte är en e-postadress.
        $upn   = (string) ($claims['preferred_username'] ?? '');
        $email = mb_strtolower(filter_var($upn, FILTER_VALIDATE_EMAIL) ? $upn : (string) ($claims['email'] ?? ''));
        $name  = trim(($claims['given_name'] ?? '') . ' ' . ($claims['family_name'] ?? ''));

        if ($name === '') {
            $name = (string) ($claims['name'] ?? '');
        }

        if ($name === '' || Users::isPlaceholderName($name, $email)) {
            $name = Users::directoryName($email) ?? Users::nameFromEmail($email);
        }

        if ($oid === '' || $email === '') {
            throw new RuntimeException(t('Microsoft-kontot saknar e-postadress.'));
        }

        $user = DB::one('SELECT * FROM users WHERE m365_oid = ?', [$oid])
            ?? Users::findByEmail($email);

        if ($user) {
            if (!$user['is_active']) {
                throw new RuntimeException(t('Ditt konto är inaktiverat.'));
            }

            // Koppla kontot till M365 och uppdatera namn/e-post.
            // Lösenord och engångskoder tas bort: inloggningen sker nu via Microsoft.
            DB::update('users', [
                'm365_oid'        => $oid,
                'name'            => $name,
                'email'           => $email,
                'auth_source'     => 'm365',
                'password_hash'   => null,
                'totp_secret'     => null,
                'totp_recovery'   => null,
                'totp_enabled_at' => null,
            ], 'id = :id', ['id' => $user['id']]);

            // Rollen styrs av gruppkopplingarna i Administration -> Microsoft 365,
            // grupperna av reglerna under Administration -> Grupper/bolag
            $user = M365Roles::applyOnLogin(Users::find((int) $user['id']), $claims);
            EntraGroupRules::applyOnLogin($user);

            return $user;
        }

        if (!M365Roles::autoProvision()) {
            throw new RuntimeException(t('Det finns inget konto för ') . $email . t('. Kontakta supporten.'));
        }

        $id = DB::insert('users', [
            'email'       => $email,
            'name'        => $name,
            'role'        => M365Roles::defaultRole(),
            'auth_source' => 'm365',
            'm365_oid'    => $oid,
        ]);

        $user = M365Roles::applyOnLogin(Users::find($id), $claims);
        EntraGroupRules::applyOnLogin($user);

        return $user;
    }

    private static function decodeJwtPayload(string $jwt): array
    {
        $parts = explode('.', $jwt);

        if (count($parts) !== 3) {
            throw new RuntimeException(t('Ogiltig token.'));
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims  = $payload !== false ? json_decode($payload, true) : null;

        if (!is_array($claims)) {
            throw new RuntimeException(t('Ogiltig token.'));
        }

        return $claims;
    }
}
