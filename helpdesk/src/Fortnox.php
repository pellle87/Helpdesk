<?php
/**
 * Koppling till Fortnox: skapar fakturautkast från tidrapporteringen.
 *
 * Inloggning med OAuth2 (authorization code). Access-token gäller en timme,
 * refresh-token 45 dagar och byts vid varje förnyelse. Båda sparas krypterade.
 * Anrop görs bara till Fortnox egna adresser (inga adresser från indata).
 *
 * Varje bolag i helpdesken kopplas till ett kundnummer i Fortnox. Tidposter
 * som fakturerats markeras med fakturanumret så att de inte debiteras två gånger.
 */

class FortnoxException extends RuntimeException
{
}

class Fortnox
{
    private const AUTH_URL  = 'https://apps.fortnox.se/oauth-v1/auth';
    private const TOKEN_URL = 'https://apps.fortnox.se/oauth-v1/token';
    private const API_URL   = 'https://api.fortnox.se/3/';

    public const SCOPES = 'invoice customer article companyinformation';

    /** Fortnox tillåter 255 tecken i radtexten */
    private const ROW_TEXT = 255;

    // ---------------------------------------------------------
    // Inställningar och status
    // ---------------------------------------------------------

    public static function clientId(): string
    {
        return (string) DB::getSetting('fortnox_client_id');
    }

    public static function hasSecret(): bool
    {
        return DB::getSetting('fortnox_client_secret') !== null;
    }

    public static function configured(): bool
    {
        return self::clientId() !== '' && self::hasSecret();
    }

    public static function connected(): bool
    {
        return self::configured() && DB::getSetting('fortnox_refresh_token') !== null;
    }

    public static function article(): string
    {
        return (string) DB::getSetting('fortnox_article');
    }

    /**
     * Kopplad och med vald artikel, så att fakturautkast kan skapas.
     */
    public static function ready(): bool
    {
        return Modules::enabled('fortnox') && self::connected() && self::article() !== '';
    }

    public static function companyName(): string
    {
        return (string) DB::getSetting('fortnox_company');
    }

    public static function redirectUri(): string
    {
        return url('admin/fortnox_callback.php');
    }

    public static function saveApp(string $clientId, string $secret): void
    {
        $clientId = trim($clientId);

        if ($clientId !== '' && !preg_match('/^[A-Za-z0-9_-]{4,100}$/', $clientId)) {
            throw new InvalidArgumentException(t('Client-ID ser inte ut som ett giltigt id från Fortnox.'));
        }

        $changed = $clientId !== self::clientId() || $secret !== '';

        DB::setSetting('fortnox_client_id', $clientId === '' ? null : $clientId);

        if ($secret !== '') {
            Secrets::setSetting('fortnox_client_secret', trim($secret));
        }

        // Ny app betyder att den gamla kopplingen inte längre gäller
        if ($changed) {
            self::disconnect();
        }
    }

    public static function disconnect(): void
    {
        foreach (['fortnox_access_token', 'fortnox_access_expires', 'fortnox_refresh_token', 'fortnox_company'] as $key) {
            DB::setSetting($key, null);
        }
    }

    // ---------------------------------------------------------
    // OAuth2
    // ---------------------------------------------------------

    public static function authorizeUrl(string $state): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id'     => self::clientId(),
            'redirect_uri'  => self::redirectUri(),
            'scope'         => self::SCOPES,
            'state'         => $state,
            'access_type'   => 'offline',
            'response_type' => 'code',
        ]);
    }

    /**
     * Byt koden från Fortnox mot tokens och hämta företagsnamnet.
     */
    public static function activate(string $code): void
    {
        self::tokenRequest([
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => self::redirectUri(),
        ]);

        try {
            $info = self::request('GET', 'companyinformation');
            DB::setSetting('fortnox_company', mb_substr((string) ($info['CompanyInformation']['CompanyName'] ?? ''), 0, 190));
        } catch (Throwable $e) {
            // Namnet är bara för visning
        }
    }

    private static function tokenRequest(array $form): void
    {
        $secret = Secrets::getSetting('fortnox_client_secret');

        if (self::clientId() === '' || !$secret) {
            throw new FortnoxException(t('Fortnox är inte konfigurerat.'));
        }

        $response = Http::request('POST', self::TOKEN_URL, [
            'Authorization' => 'Basic ' . base64_encode(self::clientId() . ':' . $secret),
            'Content-Type'  => 'application/x-www-form-urlencoded',
            'Accept'        => 'application/json',
        ], $form, 20);

        $json = is_array($response['json']) ? $response['json'] : [];

        if ($response['status'] !== 200 || empty($json['access_token']) || empty($json['refresh_token'])) {
            $reason = (string) ($json['error_description'] ?? $json['error'] ?? ('HTTP ' . $response['status']));

            throw new FortnoxException(t('Fortnox godkände inte inloggningen: {reason}', ['reason' => mb_substr($reason, 0, 200)]));
        }

        Secrets::setSetting('fortnox_access_token', (string) $json['access_token']);
        Secrets::setSetting('fortnox_refresh_token', (string) $json['refresh_token']);
        DB::setSetting('fortnox_access_expires', (string) (time() + (int) ($json['expires_in'] ?? 3600)));
    }

    /**
     * Giltig access-token. Förnyas med refresh-token när den snart går ut.
     * Refresh-token byts vid varje förnyelse, så två samtidiga förnyelser
     * får inte ske: ett databaslås håller ordning på det.
     */
    private static function accessToken(): string
    {
        if (!self::connected()) {
            throw new FortnoxException(t('Helpdesken är inte kopplad till Fortnox.'));
        }

        $expires = (int) DB::getSetting('fortnox_access_expires');
        $token   = Secrets::getSetting('fortnox_access_token');

        if ($token && $expires > time() + 60) {
            return $token;
        }

        DB::value('SELECT GET_LOCK(?, 15)', ['helpdesk_fortnox_token']);

        try {
            // En annan förfrågan kan ha hunnit förnya medan vi väntade på låset
            $expires = (int) DB::getSetting('fortnox_access_expires');
            $token   = Secrets::getSetting('fortnox_access_token');

            if ($token && $expires > time() + 60) {
                return $token;
            }

            try {
                self::tokenRequest([
                    'grant_type'    => 'refresh_token',
                    'refresh_token' => (string) Secrets::getSetting('fortnox_refresh_token'),
                ]);
            } catch (FortnoxException $e) {
                // Refresh-token har gått ut eller återkallats: kopplingen måste göras om
                self::disconnect();

                throw new FortnoxException(t('Kopplingen till Fortnox har gått ut. Koppla igen under Administration → Moduler → Fortnox.'));
            }

            return (string) Secrets::getSetting('fortnox_access_token');
        } finally {
            DB::value('SELECT RELEASE_LOCK(?)', ['helpdesk_fortnox_token']);
        }
    }

    /**
     * Anrop mot Fortnox API. $path är relativ, t.ex. "customers?page=2".
     */
    public static function request(string $method, string $path, ?array $body = null): array
    {
        if (!preg_match('~^[a-z]+(/[A-Za-z0-9_-]+)*(\?[A-Za-z0-9_=&.-]*)?$~', $path)) {
            throw new InvalidArgumentException('Ogiltig sökväg till Fortnox.');
        }

        $response = Http::request($method, self::API_URL . $path, [
            'Authorization' => 'Bearer ' . self::accessToken(),
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ], $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE), 30);

        $json = is_array($response['json']) ? $response['json'] : [];

        if ($response['status'] >= 400) {
            $message = (string) ($json['ErrorInformation']['message'] ?? $json['ErrorInformation']['Message'] ?? $json['message'] ?? ('HTTP ' . $response['status']));

            throw new FortnoxException(t('Fortnox svarade: {message}', ['message' => mb_substr($message, 0, 300)]));
        }

        return $json;
    }

    /**
     * Hämta en lista med alla sidor.
     */
    private static function listAll(string $resource, string $wrapper): array
    {
        $items = [];

        for ($page = 1; $page <= 20; $page++) {
            $json = self::request('GET', $resource . '?limit=500&page=' . $page);

            foreach ($json[$wrapper] ?? [] as $item) {
                $items[] = $item;
            }

            if ($page >= (int) ($json['MetaInformation']['@TotalPages'] ?? 1)) {
                break;
            }
        }

        return $items;
    }

    /**
     * Kunder: kundnummer => "Namn (orgnr)".
     */
    public static function customers(): array
    {
        $result = [];

        foreach (self::listAll('customers', 'Customers') as $customer) {
            $number = (string) ($customer['CustomerNumber'] ?? '');

            if ($number === '') {
                continue;
            }

            $label = (string) ($customer['Name'] ?? '');

            if (!empty($customer['OrganisationNumber'])) {
                $label .= ' (' . $customer['OrganisationNumber'] . ')';
            }

            $result[$number] = $label;
        }

        asort($result, SORT_NATURAL | SORT_FLAG_CASE);

        return $result;
    }

    /**
     * Artiklar: artikelnummer => "Benämning (enhet)".
     */
    public static function articles(): array
    {
        $result = [];

        foreach (self::listAll('articles', 'Articles') as $article) {
            $number = (string) ($article['ArticleNumber'] ?? '');

            if ($number === '') {
                continue;
            }

            $label = (string) ($article['Description'] ?? '');

            if (!empty($article['Unit'])) {
                $label .= ' (' . $article['Unit'] . ')';
            }

            $result[$number] = $label;
        }

        return $result;
    }

    // ---------------------------------------------------------
    // Bolag => kund
    // ---------------------------------------------------------

    public static function mapping(): array
    {
        $rows = DB::all('SELECT company, customer_number FROM fortnox_customers');

        return array_column($rows, 'customer_number', 'company');
    }

    public static function saveMapping(array $mapping): void
    {
        DB::transaction(function () use ($mapping) {
            DB::query('DELETE FROM fortnox_customers');

            foreach ($mapping as $company => $number) {
                $company = mb_substr(trim((string) $company), 0, 190);
                $number  = trim((string) $number);

                if ($company === '' || $number === '') {
                    continue;
                }

                if (!preg_match('/^[A-Za-z0-9_-]{1,50}$/', $number)) {
                    throw new InvalidArgumentException(t('Ogiltigt kundnummer: {number}', ['number' => mb_substr($number, 0, 50)]));
                }

                DB::insert('fortnox_customers', [
                    'company'         => $company,
                    'customer_number' => $number,
                ]);
            }
        });
    }

    // ---------------------------------------------------------
    // Fakturering
    // ---------------------------------------------------------

    /**
     * Ej fakturerade tidposter i perioden, per bolag.
     * [bolag => ['customer' => ?kundnr, 'entries' => [...], 'minutes' => int]]
     */
    public static function billable(string $from, string $to): array
    {
        $rows = DB::all(
            "SELECT e.*, t.subject
             FROM time_entries e
             JOIN tickets t ON t.id = e.ticket_id
             WHERE e.work_date BETWEEN ? AND ?
               AND e.fortnox_invoice IS NULL
               AND e.company IS NOT NULL AND e.company <> ''
             ORDER BY e.company, e.work_date, e.ticket_id, e.id",
            [$from, $to]
        );

        $mapping = self::mapping();
        $result  = [];

        foreach ($rows as $row) {
            $company = $row['company'];

            $result[$company] ??= [
                'customer' => $mapping[$company] ?? null,
                'entries'  => [],
                'minutes'  => 0,
            ];

            $result[$company]['entries'][] = $row;
            $result[$company]['minutes']  += (int) $row['minutes'];
        }

        return $result;
    }

    /**
     * Antal tidposter utan bolag i perioden (kan inte faktureras).
     */
    public static function withoutCompany(string $from, string $to): int
    {
        return (int) DB::value(
            "SELECT COUNT(*) FROM time_entries
             WHERE work_date BETWEEN ? AND ? AND fortnox_invoice IS NULL
               AND (company IS NULL OR company = '')",
            [$from, $to]
        );
    }

    /**
     * Skapa ett fakturautkast per valt bolag. Returnerar resultat per bolag:
     * ['company', 'invoice' => ?nr, 'error' => ?text, 'count', 'minutes'].
     */
    public static function createInvoices(string $from, string $to, array $companies): array
    {
        if (!self::ready()) {
            throw new FortnoxException(t('Fortnox är inte kopplat, eller så saknas artikel för tid.'));
        }

        $billable = self::billable($from, $to);
        $results  = [];

        foreach ($companies as $company) {
            $group = $billable[$company] ?? null;

            if (!$group || !$group['entries']) {
                continue;
            }

            $result = [
                'company' => $company,
                'invoice' => null,
                'error'   => null,
                'count'   => count($group['entries']),
                'minutes' => $group['minutes'],
            ];

            if (!$group['customer']) {
                $result['error'] = t('Bolaget är inte kopplat till någon kund i Fortnox.');
                $results[]       = $result;
                continue;
            }

            $ids = array_map(fn ($e) => (int) $e['id'], $group['entries']);

            // Reservera tidposterna först, så att två samtidiga körningar inte fakturerar samma tid
            if (!self::claim($ids)) {
                $result['error'] = t('Tiden faktureras redan av någon annan. Ladda om sidan.');
                $results[]       = $result;
                continue;
            }

            try {
                $json = self::request('POST', 'invoices', [
                    'Invoice' => [
                        'CustomerNumber' => $group['customer'],
                        'InvoiceDate'    => date('Y-m-d'),
                        'Remarks'        => mb_substr(t('Support enligt tidrapport {from} – {to}', ['from' => $from, 'to' => $to]), 0, 1024),
                        'InvoiceRows'    => self::rows($group['entries']),
                    ],
                ]);

                $number = (string) ($json['Invoice']['DocumentNumber'] ?? '');

                if ($number === '') {
                    throw new FortnoxException(t('Fortnox returnerade inget fakturanummer.'));
                }

                self::markInvoiced($ids, $number);
                $result['invoice'] = $number;
            } catch (Throwable $e) {
                self::release($ids);
                $result['error'] = $e instanceof FortnoxException ? $e->getMessage() : t('Kunde inte nå Fortnox.');

                if (!$e instanceof FortnoxException) {
                    error_log('Helpdesk: Fortnox-fel: ' . $e->getMessage());
                }
            }

            $results[] = $result;
        }

        return $results;
    }

    /**
     * En fakturarad per tidpost med datum, ärende och anteckning.
     * Långa anteckningar fortsätter på textrader utan artikel.
     */
    public static function rows(array $entries): array
    {
        $rows    = [];
        $article = self::article();

        foreach ($entries as $entry) {
            $text   = $entry['work_date'] . ' #' . $entry['ticket_id'] . ' ' . trim(preg_replace('/\s+/u', ' ', (string) $entry['note']));
            $chunks = self::chunks($text, self::ROW_TEXT);

            $rows[] = [
                'ArticleNumber'     => $article,
                'DeliveredQuantity' => number_format((int) $entry['minutes'] / 60, 2, '.', ''),
                'Description'       => array_shift($chunks),
            ];

            foreach ($chunks as $chunk) {
                $rows[] = ['Description' => $chunk];
            }
        }

        return $rows;
    }

    /**
     * Dela text i bitar om högst $max tecken, helst vid mellanslag.
     */
    private static function chunks(string $text, int $max): array
    {
        $chunks = [];

        while (mb_strlen($text) > $max) {
            $cut = mb_strrpos(mb_substr($text, 0, $max + 1), ' ');

            if ($cut === false || $cut < $max / 2) {
                $cut = $max;
            }

            $chunks[] = rtrim(mb_substr($text, 0, $cut));
            $text     = ltrim(mb_substr($text, $cut));
        }

        $chunks[] = $text;

        return $chunks;
    }

    private static function claim(array $ids): bool
    {
        try {
            DB::transaction(function () use ($ids) {
                $stmt = DB::query(
                    "UPDATE time_entries SET fortnox_invoice = 'pending', invoiced_at = ?
                     WHERE " . Users::idListSql('id', $ids) . ' AND fortnox_invoice IS NULL',
                    [date('Y-m-d H:i:s')]
                );

                // Någon hann före med en del av posterna: ångra allt
                if ($stmt->rowCount() !== count($ids)) {
                    throw new FortnoxException('claim');
                }
            });
        } catch (FortnoxException $e) {
            return false;
        }

        return true;
    }

    private static function markInvoiced(array $ids, string $number): void
    {
        DB::query(
            'UPDATE time_entries SET fortnox_invoice = ? WHERE ' . Users::idListSql('id', $ids) . " AND fortnox_invoice = 'pending'",
            [$number]
        );
    }

    private static function release(array $ids): void
    {
        DB::query(
            'UPDATE time_entries SET fortnox_invoice = NULL, invoiced_at = NULL WHERE ' . Users::idListSql('id', $ids) . " AND fortnox_invoice = 'pending'",
            []
        );
    }

    /**
     * Skapade fakturautkast med antal poster och tid, senaste först.
     */
    public static function invoices(int $limit = 50): array
    {
        return DB::all(
            "SELECT fortnox_invoice AS invoice, MAX(company) AS company, COUNT(*) AS entries,
                    SUM(minutes) AS minutes, MAX(invoiced_at) AS invoiced_at,
                    MIN(work_date) AS first_date, MAX(work_date) AS last_date
             FROM time_entries
             WHERE fortnox_invoice IS NOT NULL
             GROUP BY fortnox_invoice
             ORDER BY MAX(invoiced_at) DESC
             LIMIT " . (int) $limit
        );
    }

    /**
     * Gör tidposterna på en faktura fakturerbara igen (t.ex. om utkastet togs bort i Fortnox).
     */
    public static function releaseInvoice(string $number): int
    {
        return DB::query(
            'UPDATE time_entries SET fortnox_invoice = NULL, invoiced_at = NULL WHERE fortnox_invoice = ?',
            [$number]
        )->rowCount();
    }
}
