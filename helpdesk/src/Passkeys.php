<?php
/**
 * Passkeys (WebAuthn) utan externa bibliotek.
 *
 * Webbläsaren skickar den publika nyckeln i SPKI-format via
 * AuthenticatorAttestationResponse.getPublicKey(), så ingen CBOR-avkodning behövs.
 * Attestering begärs inte ('none'), vilket är standard för vanliga inloggningar.
 *
 * Stödda algoritmer: ES256 (-7) och RS256 (-257).
 */

class Passkeys
{
    private const ALGORITHMS = [-7, -257];

    // Flaggor i authenticatorData
    private const FLAG_USER_PRESENT  = 0x01;
    private const FLAG_ATTESTED_DATA = 0x40;

    public static function rpId(): string
    {
        return (string) parse_url(base_url(), PHP_URL_HOST);
    }

    public static function origin(): string
    {
        $parts = parse_url(base_url());
        $port  = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $parts['scheme'] . '://' . $parts['host'] . $port;
    }

    public static function forUser(int $userId): array
    {
        return DB::all(
            'SELECT id, name, created_at, last_used_at FROM passkeys WHERE user_id = ? ORDER BY created_at',
            [$userId]
        );
    }

    public static function delete(int $userId, int $passkeyId): void
    {
        DB::query('DELETE FROM passkeys WHERE id = ? AND user_id = ?', [$passkeyId, $userId]);
    }

    // ---------------------------------------------------------
    // Registrering
    // ---------------------------------------------------------

    /**
     * Alternativ till navigator.credentials.create() (skickas som JSON till webbläsaren).
     */
    public static function registrationOptions(array $user): array
    {
        $challenge = random_bytes(32);
        $_SESSION['passkey_reg_challenge'] = self::b64urlEncode($challenge);

        $exclude = array_map(
            fn ($row) => ['type' => 'public-key', 'id' => $row['credential_id']],
            DB::all('SELECT credential_id FROM passkeys WHERE user_id = ?', [$user['id']])
        );

        return [
            'challenge' => self::b64urlEncode($challenge),
            'rp'        => [
                'id'   => self::rpId(),
                'name' => config('app.name', 'Helpdesk'),
            ],
            'user' => [
                // Användar-id som användarhandtag (inte personuppgift)
                'id'          => self::b64urlEncode(hash('sha256', 'helpdesk-user-' . $user['id'], true)),
                'name'        => $user['email'],
                'displayName' => $user['name'],
            ],
            'pubKeyCredParams' => array_map(
                fn ($alg) => ['type' => 'public-key', 'alg' => $alg],
                self::ALGORITHMS
            ),
            'authenticatorSelection' => [
                'residentKey'      => 'required',
                'userVerification' => 'preferred',
            ],
            'excludeCredentials' => $exclude,
            'attestation'        => 'none',
            'timeout'            => 60000,
        ];
    }

    /**
     * Verifiera svaret från navigator.credentials.create() och spara nyckeln.
     *
     * $data: id, clientDataJSON, authenticatorData, publicKey, publicKeyAlgorithm (base64url)
     */
    public static function register(array $user, array $data, string $name): void
    {
        $challenge = $_SESSION['passkey_reg_challenge'] ?? '';
        unset($_SESSION['passkey_reg_challenge']);

        $clientData = self::verifyClientData((string) ($data['clientDataJSON'] ?? ''), 'webauthn.create', $challenge);
        $authData   = self::b64urlDecode((string) ($data['authenticatorData'] ?? ''));
        $flags      = self::verifyAuthData($authData);

        if (!($flags & self::FLAG_ATTESTED_DATA)) {
            throw new RuntimeException(t('Nyckeldata saknas i svaret.'));
        }

        // Credential-id i authData måste stämma med det webbläsaren angav
        $credIdLength = unpack('n', substr($authData, 53, 2))[1];
        $credId       = substr($authData, 55, $credIdLength);

        if (!hash_equals($credId, self::b64urlDecode((string) ($data['id'] ?? '')))) {
            throw new RuntimeException(t('Credential-id stämmer inte.'));
        }

        $algorithm = (int) ($data['publicKeyAlgorithm'] ?? 0);

        if (!in_array($algorithm, self::ALGORITHMS, true)) {
            throw new RuntimeException(t('Algoritmen stöds inte.'));
        }

        $pem = self::derToPem(self::b64urlDecode((string) ($data['publicKey'] ?? '')));

        if (openssl_pkey_get_public($pem) === false) {
            throw new RuntimeException(t('Ogiltig publik nyckel.'));
        }

        $signCount = unpack('N', substr($authData, 33, 4))[1];

        DB::insert('passkeys', [
            'user_id'       => $user['id'],
            'credential_id' => self::b64urlEncode($credId),
            'public_key'    => $pem,
            'algorithm'     => $algorithm,
            'sign_count'    => $signCount,
            'name'          => mb_substr(trim($name) !== '' ? trim($name) : t('Passkey'), 0, 100),
        ]);
    }

    // ---------------------------------------------------------
    // Inloggning
    // ---------------------------------------------------------

    public static function loginOptions(): array
    {
        $challenge = random_bytes(32);
        $_SESSION['passkey_login_challenge'] = self::b64urlEncode($challenge);

        return [
            'challenge'        => self::b64urlEncode($challenge),
            'rpId'             => self::rpId(),
            'allowCredentials' => [],
            'userVerification' => 'preferred',
            'timeout'          => 60000,
        ];
    }

    /**
     * Verifiera svaret från navigator.credentials.get(). Returnerar användaren.
     *
     * $data: id, clientDataJSON, authenticatorData, signature (base64url)
     */
    public static function login(array $data): array
    {
        $challenge = $_SESSION['passkey_login_challenge'] ?? '';
        unset($_SESSION['passkey_login_challenge']);

        $passkey = DB::one('SELECT * FROM passkeys WHERE credential_id = ?', [(string) ($data['id'] ?? '')]);

        if (!$passkey) {
            throw new RuntimeException(t('Okänd passkey. Har den tagits bort?'));
        }

        $clientJson = self::b64urlDecode((string) ($data['clientDataJSON'] ?? ''));
        self::verifyClientData((string) ($data['clientDataJSON'] ?? ''), 'webauthn.get', $challenge);

        $authData = self::b64urlDecode((string) ($data['authenticatorData'] ?? ''));
        self::verifyAuthData($authData);

        $signature = self::b64urlDecode((string) ($data['signature'] ?? ''));
        $signed    = $authData . hash('sha256', $clientJson, true);

        if (openssl_verify($signed, $signature, $passkey['public_key'], OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException(t('Signaturen kunde inte verifieras.'));
        }

        // Signaturräknaren ska öka (0 betyder att nyckeln inte använder räknare)
        $signCount = unpack('N', substr($authData, 33, 4))[1];

        if ($signCount !== 0 && $signCount <= (int) $passkey['sign_count']) {
            throw new RuntimeException(t('Passkeyn verkar vara kopierad (signaturräknare).'));
        }

        DB::update('passkeys', [
            'sign_count'   => $signCount,
            'last_used_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', ['id' => $passkey['id']]);

        $user = Users::find((int) $passkey['user_id']);

        if (!$user || !$user['is_active']) {
            throw new RuntimeException(t('Kontot är inaktiverat.'));
        }

        // Ett konto som är avstängt i Microsoft 365 ska inte kunna logga in med passkey heller
        if (M365Login::disabledInEntra($user)) {
            Auth::endSessions((int) $user['id']);
            throw new RuntimeException(t('Kontot är avstängt i Microsoft 365.'));
        }

        return $user;
    }

    // ---------------------------------------------------------
    // Gemensamma kontroller
    // ---------------------------------------------------------

    private static function verifyClientData(string $clientDataB64, string $type, string $expectedChallenge): array
    {
        $clientData = json_decode(self::b64urlDecode($clientDataB64), true);

        if (!is_array($clientData)) {
            throw new RuntimeException(t('Ogiltig clientData.'));
        }

        if (($clientData['type'] ?? '') !== $type) {
            throw new RuntimeException(t('Fel typ av WebAuthn-svar.'));
        }

        if ($expectedChallenge === '' || !hash_equals($expectedChallenge, (string) ($clientData['challenge'] ?? ''))) {
            throw new RuntimeException(t('Utmaningen stämmer inte. Försök igen.'));
        }

        if (($clientData['origin'] ?? '') !== self::origin()) {
            throw new RuntimeException(t('Fel ursprung (origin).'));
        }

        return $clientData;
    }

    /**
     * Kontrollera rpIdHash och att användaren var närvarande. Returnerar flaggorna.
     */
    private static function verifyAuthData(string $authData): int
    {
        if (strlen($authData) < 37) {
            throw new RuntimeException(t('Ogiltig authenticatorData.'));
        }

        if (!hash_equals(hash('sha256', self::rpId(), true), substr($authData, 0, 32))) {
            throw new RuntimeException(t('Passkeyn hör inte till denna webbplats.'));
        }

        $flags = ord($authData[32]);

        if (!($flags & self::FLAG_USER_PRESENT)) {
            throw new RuntimeException(t('Användaren bekräftade inte.'));
        }

        return $flags;
    }

    private static function derToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    public static function b64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $data): string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }
}
