<?php
/**
 * Hämtar produktbilden från en produktsida, t.ex. en artikel hos Atea.
 *
 * Sidans delningsbild används (og:image eller twitter:image), annars
 * bilden i produktdata (JSON-LD) eller link rel="image_src".
 * Bara publika http(s)-adresser hämtas, aldrig interna nätverk.
 */
class ProductImage
{
    private const MAX_PAGE_BYTES  = 3 * 1024 * 1024;
    private const MAX_IMAGE_BYTES = 15 * 1024 * 1024;

    private const IMAGE_TYPES = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    // Många butiker svarar inte på anrop som inte ser ut att komma från en webbläsare
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    /**
     * Hämta bilden för en produktsida.
     *
     * @return array{data:string, mime:string, ext:string, source:string}
     */
    public static function fetch(string $pageUrl): array
    {
        $page = self::get($pageUrl, self::MAX_PAGE_BYTES, 'text/html,application/xhtml+xml');

        // Länken kan gå direkt till en bild
        $direct = self::asImage($page['body']);

        if ($direct) {
            return $direct + ['source' => $page['url']];
        }

        $imageUrl = self::findImageUrl($page['body'], $page['url']);

        if ($imageUrl === null) {
            throw new RuntimeException(t('Hittade ingen produktbild på sidan.'));
        }

        $image = self::get($imageUrl, self::MAX_IMAGE_BYTES, 'image/*');
        $found = self::asImage($image['body']);

        if (!$found) {
            throw new RuntimeException(t('Produktbilden kunde inte läsas.'));
        }

        return $found + ['source' => $imageUrl];
    }

    /**
     * Leta upp bildadressen i sidans HTML.
     */
    public static function findImageUrl(string $html, string $baseUrl): ?string
    {
        $candidates = [];

        if (preg_match_all('/<meta\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                $name    = strtolower(self::attribute($tag, 'property') ?? self::attribute($tag, 'name') ?? '');
                $content = self::attribute($tag, 'content');

                if ($content === null || $content === '') {
                    continue;
                }

                if (in_array($name, ['og:image', 'og:image:url', 'og:image:secure_url'], true)) {
                    $candidates[0][] = $content;
                } elseif (in_array($name, ['twitter:image', 'twitter:image:src'], true)) {
                    $candidates[1][] = $content;
                }
            }
        }

        // Produktdata (schema.org) i JSON-LD
        if (preg_match_all('~<script[^>]+application/ld\+json[^>]*>(.*?)</script>~is', $html, $scripts)) {
            foreach ($scripts[1] as $json) {
                $data = json_decode(html_entity_decode(trim($json), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);

                foreach (self::jsonLdImages($data) as $image) {
                    $candidates[2][] = $image;
                }
            }
        }

        if (preg_match_all('/<link\b[^>]*>/i', $html, $links)) {
            foreach ($links[0] as $tag) {
                if (strtolower((string) self::attribute($tag, 'rel')) === 'image_src' && self::attribute($tag, 'href')) {
                    $candidates[3][] = self::attribute($tag, 'href');
                }
            }
        }

        ksort($candidates);

        foreach ($candidates as $group) {
            foreach ($group as $candidate) {
                $url = self::absolute(html_entity_decode(trim($candidate), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $baseUrl);

                if ($url !== null) {
                    return $url;
                }
            }
        }

        return null;
    }

    /**
     * Bildadresser i JSON-LD, helst från en Product.
     */
    private static function jsonLdImages(mixed $data): array
    {
        if (!is_array($data)) {
            return [];
        }

        $images = [];

        if (isset($data['image'])) {
            $image = $data['image'];

            if (is_string($image)) {
                $images[] = $image;
            } elseif (is_array($image)) {
                foreach ($image as $entry) {
                    if (is_string($entry)) {
                        $images[] = $entry;
                    } elseif (is_array($entry) && isset($entry['url']) && is_string($entry['url'])) {
                        $images[] = $entry['url'];
                    }
                }

                if (isset($image['url']) && is_string($image['url'])) {
                    $images[] = $image['url'];
                }
            }
        }

        foreach ($data as $key => $value) {
            if ($key !== 'image' && is_array($value)) {
                $images = array_merge($images, self::jsonLdImages($value));
            }
        }

        return $images;
    }

    private static function attribute(string $tag, string $name): ?string
    {
        if (preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m)) {
            return $m[2] !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''));
        }

        return null;
    }

    /**
     * Gör en relativ adress absolut.
     */
    private static function absolute(string $url, string $base): ?string
    {
        if ($url === '' || str_starts_with($url, 'data:')) {
            return null;
        }

        if (str_starts_with($url, '//')) {
            return (parse_url($base, PHP_URL_SCHEME) ?: 'https') . ':' . $url;
        }

        if (preg_match('~^https?://~i', $url)) {
            return $url;
        }

        $parts  = parse_url($base);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if (str_starts_with($url, '/')) {
            return $origin . $url;
        }

        $path = $parts['path'] ?? '/';
        $dir  = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $origin . $dir . $url;
    }

    /**
     * Innehållet som bild, eller null om det inte är en bild.
     */
    private static function asImage(string $data): ?array
    {
        $info = @getimagesizefromstring($data);

        if ($info === false || !isset(self::IMAGE_TYPES[$info['mime']])) {
            return null;
        }

        return ['data' => $data, 'mime' => $info['mime'], 'ext' => self::IMAGE_TYPES[$info['mime']]];
    }

    /**
     * Hämta en adress. Omdirigeringar följs för hand så att varje steg kontrolleras.
     *
     * @return array{body:string, url:string}
     */
    private static function get(string $url, int $maxBytes, string $accept): array
    {
        for ($hop = 0; $hop < 5; $hop++) {
            $ip = self::assertPublic($url);

            $parts = parse_url($url);
            $port  = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
            $body  = '';

            $ch = curl_init($url);

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER   => false,
                CURLOPT_FOLLOWLOCATION   => false,
                CURLOPT_TIMEOUT          => 15,
                CURLOPT_CONNECTTIMEOUT   => 8,
                CURLOPT_PROTOCOLS        => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_ENCODING         => '',
                CURLOPT_USERAGENT        => self::USER_AGENT,
                CURLOPT_HTTPHEADER       => [
                    'Accept: ' . $accept,
                    'Accept-Language: sv-SE,sv;q=0.9,en;q=0.8',
                ],
                // Anslut till adressen som kontrollerades, inte en ny DNS-uppslagning
                CURLOPT_RESOLVE          => [$parts['host'] . ':' . $port . ':' . $ip],
                CURLOPT_WRITEFUNCTION    => function ($ch, $chunk) use (&$body, $maxBytes) {
                    $body .= $chunk;

                    // Avbryt om svaret är för stort
                    return strlen($body) > $maxBytes ? 0 : strlen($chunk);
                },
            ]);

            $ok       = curl_exec($ch);
            $status   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $error    = curl_error($ch);
            curl_close($ch);

            if ($ok === false) {
                throw new RuntimeException(strlen($body) > $maxBytes
                    ? t('Sidan är för stor.')
                    : t('Kunde inte hämta {url}: {error}', ['url' => $url, 'error' => $error]));
            }

            if ($status >= 300 && $status < 400 && $location !== '') {
                $url = $location;
                continue;
            }

            if ($status !== 200) {
                throw new RuntimeException(t('Sidan svarade med felkod {status}. Butiken kan blockera automatisk hämtning, ladda då upp bilden själv.', ['status' => $status]));
            }

            return ['body' => $body, 'url' => $url];
        }

        throw new RuntimeException(t('För många omdirigeringar.'));
    }

    /**
     * Kontrollera att adressen är http(s) och pekar på en publik IP-adress.
     * Returnerar IP-adressen som ska användas.
     */
    public static function assertPublic(string $url): string
    {
        $parts = parse_url($url);

        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException(t('Länken måste börja med http:// eller https://.'));
        }

        $host = trim($parts['host'], '[]');
        $ips  = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);

        if (!$ips) {
            throw new RuntimeException(t('Hittade inte servern {host}.', ['host' => $host]));
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new InvalidArgumentException(t('Länken pekar på ett internt nätverk och kan inte hämtas.'));
            }
        }

        return $ips[0];
    }
}
