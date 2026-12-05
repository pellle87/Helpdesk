<?php
/**
 * Enkel HTTP-klient baserad på cURL.
 */

class Http
{
    /**
     * Gör ett HTTP-anrop.
     *
     * @return array{status:int, body:string, json:mixed}
     */
    public static function request(string $method, string $url, array $headers = [], string|array|null $body = null, int $timeout = 30): array
    {
        $ch = curl_init($url);

        $curlHeaders = [];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . $value;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => $curlHeaders,
        ]);

        if ($body !== null) {
            $payload = is_array($body) ? http_build_query($body) : $body;
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $response = curl_exec($ch);

        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('HTTP-fel: ' . $error);
        }

        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'body'   => $response,
            'json'   => json_decode($response, true),
        ];
    }
}
