<?php
/**
 * Microsoft Graph med app-behörighet (client credentials).
 * Används för att läsa brevlådan och skicka mail.
 */

class Graph
{
    private const BASE = 'https://graph.microsoft.com/v1.0';

    /**
     * Hämta en åtkomsttoken. Cachas i settings-tabellen tills den går ut.
     */
    public static function token(): string
    {
        if (!Modules::enabled('m365')) {
            throw new RuntimeException(t('Microsoft 365 är avaktiverat under Administration → Moduler.'));
        }

        $cached = Secrets::getSetting('graph_token');

        if ($cached) {
            $data = json_decode($cached, true);

            if (is_array($data) && ($data['expires'] ?? 0) > time() + 60) {
                return $data['token'];
            }
        }

        $url = sprintf(
            'https://login.microsoftonline.com/%s/oauth2/v2.0/token',
            rawurlencode(config('m365.tenant_id'))
        );

        $response = Http::request('POST', $url, ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'client_id'     => config('m365.client_id'),
            'client_secret' => config('m365.client_secret'),
            'scope'         => 'https://graph.microsoft.com/.default',
            'grant_type'    => 'client_credentials',
        ]);

        if ($response['status'] !== 200 || empty($response['json']['access_token'])) {
            throw new RuntimeException(t('Kunde inte hämta Graph-token: ') . $response['body']);
        }

        $token   = $response['json']['access_token'];
        $expires = time() + (int) ($response['json']['expires_in'] ?? 3600);

        Secrets::setSetting('graph_token', json_encode(['token' => $token, 'expires' => $expires]));

        return $token;
    }

    /**
     * Glöm cachad token (när tenant, client id eller hemlighet ändras).
     */
    public static function forgetToken(): void
    {
        DB::setSetting('graph_token', null);
    }

    /**
     * Testa att app-registreringen fungerar genom att hämta en token.
     */
    public static function testConnection(): void
    {
        self::forgetToken();
        self::token();
    }

    /**
     * Anropa Graph. $path börjar med "/", t.ex. "/users/x/messages".
     */
    public static function call(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        $url = str_starts_with($path, 'https://') ? $path : self::BASE . $path;

        $headers = array_merge([
            'Authorization' => 'Bearer ' . self::token(),
            'Content-Type'  => 'application/json',
        ], $extraHeaders);

        $response = Http::request(
            $method,
            $url,
            $headers,
            $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE)
        );

        if ($response['status'] >= 400) {
            throw new RuntimeException(sprintf(
                'Graph %s %s gav %d: %s',
                $method,
                $path,
                $response['status'],
                $response['body']
            ));
        }

        return is_array($response['json']) ? $response['json'] : [];
    }
}
