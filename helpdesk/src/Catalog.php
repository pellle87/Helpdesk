<?php
/**
 * Beställningskatalog och beställningar.
 * En beställning blir ett vanligt ärende med ticket_type = 'order'
 * plus rader i order_lines.
 */

class Catalog
{
    /**
     * Aktiva artiklar grupperade per grupp, i gruppernas ordning.
     */
    public static function grouped(bool $onlyActive = true): array
    {
        $groups = [];

        foreach (self::all($onlyActive) as $item) {
            $groups[$item['group_name']][] = $item;
        }

        return $groups;
    }

    /**
     * Alla artiklar sorterade på gruppens ordning och sedan artikelns.
     */
    public static function all(bool $onlyActive = false): array
    {
        self::syncGroups();

        return DB::all(
            'SELECT i.*
             FROM catalog_items i
             LEFT JOIN catalog_groups g ON g.name = i.group_name
             ' . ($onlyActive ? 'WHERE i.is_active = 1' : '') . '
             ORDER BY COALESCE(g.sort_order, 999999), i.group_name, i.sort_order, i.name'
        );
    }

    // -------------------------------------------------------------
    // Grupper (katalogens kategorier)
    // -------------------------------------------------------------

    /**
     * Alla grupper i ordning, med antal artiklar.
     */
    public static function groups(): array
    {
        self::syncGroups();

        return DB::all(
            'SELECT g.id, g.name, g.sort_order,
                    (SELECT COUNT(*) FROM catalog_items i WHERE i.group_name = g.name) AS item_count
             FROM catalog_groups g
             ORDER BY g.sort_order, g.name'
        );
    }

    /**
     * Skapa gruppen om den inte finns. Nya grupper hamnar sist.
     */
    public static function ensureGroup(string $name): void
    {
        $name = mb_substr(trim($name), 0, 100);

        if ($name === '' || DB::value('SELECT COUNT(*) FROM catalog_groups WHERE name = ?', [$name])) {
            return;
        }

        $last = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) FROM catalog_groups');
        DB::insert('catalog_groups', ['name' => $name, 'sort_order' => $last + 10]);
    }

    /**
     * Spara ordning (lista med grupp-id) och nya namn ([id => namn]).
     * Byter en grupp namn till ett namn som redan finns slås de ihop.
     */
    public static function saveGroups(array $order, array $names): void
    {
        DB::transaction(function () use ($order, $names) {
            foreach (array_values(array_map('intval', $order)) as $position => $groupId) {
                DB::update('catalog_groups', ['sort_order' => ($position + 1) * 10], 'id = :id', ['id' => $groupId]);
            }

            foreach ($names as $groupId => $name) {
                $group = DB::one('SELECT * FROM catalog_groups WHERE id = ?', [(int) $groupId]);
                $name  = mb_substr(trim((string) $name), 0, 100);

                if (!$group || $name === '' || $name === $group['name']) {
                    continue;
                }

                DB::query('UPDATE catalog_items SET group_name = ? WHERE group_name = ?', [$name, $group['name']]);

                if (DB::value('SELECT COUNT(*) FROM catalog_groups WHERE name = ? AND id <> ?', [$name, $group['id']])) {
                    // Namnet finns redan: artiklarna har flyttats dit, ta bort den gamla gruppen
                    DB::query('DELETE FROM catalog_groups WHERE id = ?', [$group['id']]);
                } else {
                    DB::update('catalog_groups', ['name' => $name], 'id = :id', ['id' => $group['id']]);
                }
            }
        });
    }

    /**
     * Ta bort en grupp som inte har några artiklar.
     */
    public static function deleteGroup(int $groupId): bool
    {
        $group = DB::one('SELECT * FROM catalog_groups WHERE id = ?', [$groupId]);

        if (!$group || DB::value('SELECT COUNT(*) FROM catalog_items WHERE group_name = ?', [$group['name']])) {
            return false;
        }

        DB::query('DELETE FROM catalog_groups WHERE id = ?', [$groupId]);

        return true;
    }

    /**
     * Grupper som bara finns på artiklar (t.ex. från äldre versioner) läggs in i tabellen.
     */
    private static function syncGroups(): void
    {
        $missing = DB::all(
            'SELECT DISTINCT i.group_name
             FROM catalog_items i
             LEFT JOIN catalog_groups g ON g.name = i.group_name
             WHERE g.id IS NULL'
        );

        foreach ($missing as $row) {
            self::ensureGroup($row['group_name']);
        }
    }

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM catalog_items WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------------
    // Produktbild och länk
    // ------------------------------------------------------------------

    private const IMAGE_TYPES = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    public static function imagePath(array $item): ?string
    {
        return !empty($item['image_file']) ? APP_ROOT . '/storage/' . $item['image_file'] : null;
    }

    public static function imageUrl(array $item): ?string
    {
        if (empty($item['image_file'])) {
            return null;
        }

        // Versionen gör att en ny bild visas direkt trots cache
        return url('catalog_image.php', ['id' => (int) $item['id'], 'v' => substr(md5((string) $item['image_file']), 0, 8)]);
    }

    /**
     * Hämta produktbilden från artikelns länk och spara den.
     */
    public static function fetchImage(int $itemId): void
    {
        $item = self::find($itemId);

        if (!$item || empty($item['product_url'])) {
            throw new InvalidArgumentException(t('Artikeln har ingen länk.'));
        }

        $image = ProductImage::fetch($item['product_url']);

        self::storeImage($itemId, $image['data'], $image['mime'], $image['ext']);
    }

    /**
     * Spara en bild som administratören laddat upp.
     */
    public static function uploadImage(int $itemId, array $file): void
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(t('Bilden kunde inte laddas upp.'));
        }

        if ($file['size'] > image_upload_limit()) {
            throw new InvalidArgumentException(t('Bilden är för stor (max {size}).', ['size' => format_megabytes(image_upload_limit())]));
        }

        $data = (string) file_get_contents($file['tmp_name']);
        $info = @getimagesizefromstring($data);

        if ($info === false || !isset(self::IMAGE_TYPES[$info['mime']])) {
            throw new InvalidArgumentException(t('Filen är ingen bild (PNG, JPG, GIF eller WebP).'));
        }

        self::storeImage($itemId, $data, $info['mime'], self::IMAGE_TYPES[$info['mime']]);
    }

    public static function removeImage(int $itemId): void
    {
        $item = self::find($itemId);

        if ($item && ($path = self::imagePath($item)) && is_file($path)) {
            @unlink($path);
        }

        DB::update('catalog_items', ['image_file' => null, 'image_mime' => null], 'id = :id', ['id' => $itemId]);
    }

    /**
     * Produktbilder visas små, så stora bilder skalas ned till högst 800 px (kräver GD).
     *
     * @return array{0:string, 1:string, 2:string} data, mime, ändelse
     */
    private static function shrink(string $data, string $mime, string $ext): array
    {
        $info = @getimagesizefromstring($data);

        if (!function_exists('imagecreatefromstring') || $info === false || $mime === 'image/gif' || max($info[0], $info[1]) <= 800) {
            return [$data, $mime, $ext];
        }

        @ini_set('memory_limit', '512M');

        $source = @imagecreatefromstring($data);

        if (!$source) {
            return [$data, $mime, $ext];
        }

        $scale  = 800 / max($info[0], $info[1]);
        $width  = max(1, (int) round($info[0] * $scale));
        $height = max(1, (int) round($info[1] * $scale));
        $target = imagecreatetruecolor($width, $height);

        // Vit bakgrund, som på produktkorten
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);

        ob_start();
        imagejpeg($target, null, 85);
        $jpeg = (string) ob_get_clean();

        imagedestroy($source);
        imagedestroy($target);

        return $jpeg !== '' ? [$jpeg, 'image/jpeg', 'jpg'] : [$data, $mime, $ext];
    }

    private static function storeImage(int $itemId, string $data, string $mime, string $ext): void
    {
        [$data, $mime, $ext] = self::shrink($data, $mime, $ext);

        $dir = APP_ROOT . '/storage/catalog';

        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(t('Kan inte skapa mappen för bilder.'));
        }

        $stored = 'catalog/item-' . $itemId . '-' . bin2hex(random_bytes(6)) . '.' . $ext;

        if (file_put_contents(APP_ROOT . '/storage/' . $stored, $data) === false) {
            throw new RuntimeException(t('Kunde inte spara bilden.'));
        }

        // Den gamla bilden tas bort först när den nya är sparad
        self::removeImage($itemId);

        DB::update('catalog_items', ['image_file' => $stored, 'image_mime' => $mime], 'id = :id', ['id' => $itemId]);
    }

    /**
     * Rimlig produktlänk, eller null.
     */
    public static function cleanUrl(string $url): ?string
    {
        $url = trim($url);

        if ($url === '') {
            return null;
        }

        if (!preg_match('~^https?://~i', $url)) {
            $url = 'https://' . $url;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException(t('Länken ser inte ut som en webbadress.'));
        }

        return mb_substr($url, 0, 1000);
    }

    /**
     * Bolag att välja mellan vid beställning. Tom lista = inget val visas.
     * Bolag och grupper hålls ihop: finns det ena skapas det andra.
     */
    public static function companies(): array
    {
        self::syncOnce();

        return self::companyList();
    }

    private static function companyList(): array
    {
        $companies = json_decode((string) DB::getSetting('order_companies'), true);

        return is_array($companies) ? array_values(array_filter($companies, 'is_string')) : [];
    }

    /**
     * Leveransadresser per bolag: bolag => [adress, ...]
     */
    public static function addressMap(): array
    {
        $map = json_decode((string) DB::getSetting('order_company_addresses'), true);
        $out = [];

        foreach (is_array($map) ? $map : [] as $company => $list) {
            if (is_array($list)) {
                $out[(string) $company] = array_values(array_filter($list, 'is_string'));
            }
        }

        return $out;
    }

    public static function addresses(string $company): array
    {
        return self::addressMap()[$company] ?? [];
    }

    /**
     * Spara bolagen från administrationen. Varje rad: name, old (tidigare namn) och addresses (en per rad).
     * Byter man namn följer användare, instruktioner och gruppen med.
     */
    public static function saveCompanyRows(array $rows): void
    {
        $names   = [];
        $map     = [];
        $renames = [];

        foreach ($rows as $row) {
            $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 150);
            $old  = trim((string) ($row['old'] ?? ''));

            if ($name === '' || in_array(mb_strtolower($name), array_map('mb_strtolower', $names), true)) {
                continue;
            }

            $names[] = $name;
            $map[$name] = self::splitAddresses((string) ($row['addresses'] ?? ''));

            if ($old !== '' && $old !== $name) {
                $renames[$old] = $name;
            }
        }

        foreach ($renames as $old => $new) {
            self::renameReferences($old, $new);
            Groups::renameIfExists($old, $new);
        }

        DB::setSetting('order_companies', json_encode($names, JSON_UNESCAPED_UNICODE));
        DB::setSetting('order_company_addresses', json_encode($map, JSON_UNESCAPED_UNICODE));

        foreach ($names as $name) {
            Groups::ensureNamed($name);
        }
    }

    private static function splitAddresses(string $text): array
    {
        $out = [];

        foreach (preg_split('/\R/u', $text) as $line) {
            $line = mb_substr(trim($line), 0, 500);

            if ($line !== '' && !in_array($line, $out, true)) {
                $out[] = $line;
            }
        }

        return $out;
    }

    /**
     * Bolag som skapas som grupp läggs till i bolagslistan (utan att skapa gruppen igen).
     */
    public static function addCompany(string $name): void
    {
        $list = self::companyList();

        if (!in_array(mb_strtolower($name), array_map('mb_strtolower', $list), true)) {
            $list[] = $name;
            DB::setSetting('order_companies', json_encode($list, JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * En grupp har bytt namn: bolaget med samma namn byter också.
     */
    public static function renameCompanyFromGroup(string $old, string $new): void
    {
        $list = self::companyList();

        if (!in_array($old, $list, true)) {
            self::addCompany($new);

            return;
        }

        $list = array_map(fn ($name) => $name === $old ? $new : $name, $list);
        DB::setSetting('order_companies', json_encode(array_values(array_unique($list)), JSON_UNESCAPED_UNICODE));
        self::renameReferences($old, $new);
    }

    private static function renameReferences(string $old, string $new): void
    {
        $map = self::addressMap();

        if (isset($map[$old])) {
            $map[$new] = $map[$new] ?? $map[$old];
            unset($map[$old]);
            DB::setSetting('order_company_addresses', json_encode($map, JSON_UNESCAPED_UNICODE));
        }

        DB::query('UPDATE users SET order_company = ? WHERE order_company = ?', [$new, $old]);
        DB::query('UPDATE IGNORE kb_article_companies SET company = ? WHERE company = ?', [$new, $old]);
    }

    /**
     * Första gången: alla befintliga grupper blir bolag och alla bolag blir grupper.
     */
    private static function syncOnce(): void
    {
        static $done = false;

        if ($done) {
            return;
        }

        $done = true;

        if (DB::getSetting('company_group_synced') === '1') {
            return;
        }

        foreach (Groups::options() as $groupName) {
            self::addCompany($groupName);
        }

        foreach (self::companyList() as $company) {
            Groups::ensureNamed($company);
        }

        DB::setSetting('company_group_synced', '1');
    }

    /**
     * Textfälten som beställaren fyller i: [['label' => 'Namn', 'required' => true], ...]
     * Artiklar från före 0.45 har bara needs_note och note_label.
     */
    public static function fields(array $item): array
    {
        if (isset($item['fields']) && $item['fields'] !== null && $item['fields'] !== '') {
            $fields = json_decode((string) $item['fields'], true);

            return is_array($fields) ? array_values($fields) : [];
        }

        if (!empty($item['needs_note'])) {
            return [['label' => $item['note_label'] ?: t('Kommentar'), 'required' => true]];
        }

        return [];
    }

    /**
     * Textfälten från administrationens formulär, som JSON.
     */
    public static function fieldsFromRequest(array $labels, array $required): string
    {
        $fields = [];

        foreach (array_values($labels) as $index => $label) {
            $label = mb_substr(trim((string) $label), 0, 100);

            if ($label === '') {
                continue;
            }

            $fields[] = ['label' => $label, 'required' => !empty($required[$index])];
        }

        return json_encode(array_slice($fields, 0, 10), JSON_UNESCAPED_UNICODE);
    }

    public static function groupNames(): array
    {
        self::syncGroups();

        return DB::all('SELECT name AS group_name FROM catalog_groups ORDER BY sort_order, name');
    }

    public static function orderLines(int $ticketId): array
    {
        return DB::all(
            'SELECT ol.*, u.name AS ordered_by_name, ci.product_url
             FROM order_lines ol
             LEFT JOIN users u ON u.id = ol.ordered_by
             LEFT JOIN catalog_items ci ON ci.id = ol.item_id
             WHERE ol.ticket_id = ?
             ORDER BY ol.id',
            [$ticketId]
        );
    }

    /**
     * Markera en artikelrad som beställd (eller ångra). Loggas i tidslinjen.
     * Returnerar den uppdaterade raden, eller null om raden inte finns på ärendet.
     */
    public static function setOrdered(int $ticketId, int $lineId, bool $ordered, int $userId): ?array
    {
        $line = DB::one('SELECT * FROM order_lines WHERE id = ? AND ticket_id = ?', [$lineId, $ticketId]);

        if (!$line) {
            return null;
        }

        if ($ordered === ($line['ordered_at'] !== null)) {
            return $line;
        }

        DB::update('order_lines', [
            'ordered_at' => $ordered ? date('Y-m-d H:i:s') : null,
            'ordered_by' => $ordered ? $userId : null,
        ], 'id = :id', ['id' => $lineId]);

        DB::update('tickets', ['last_activity_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $ticketId]);

        $item = (int) $line['quantity'] . ' × ' . $line['item_name'];
        Tickets::logEvent($ticketId, $userId, $ordered ? 'item_ordered' : 'item_unordered', null, mb_substr($item, 0, 255));

        return DB::one('SELECT * FROM order_lines WHERE id = ?', [$lineId]);
    }

    /**
     * Validera inskickade rader från beställningsformuläret.
     *
     * $qty:   [item_id => antal]
     * $notes: [item_id => text]
     *
     * Returnerar ['lines' => [...], 'errors' => [...]]
     */
    public static function validateLines(array $qty, array $notes): array
    {
        $lines  = [];
        $errors = [];

        foreach ($qty as $itemId => $quantity) {
            $quantity = (int) $quantity;

            if ($quantity <= 0) {
                continue;
            }

            $item = self::find((int) $itemId);

            if (!$item || !$item['is_active']) {
                continue;
            }

            if ($quantity > (int) $item['max_qty']) {
                $errors[] = "Max {$item['max_qty']} st av {$item['name']}.";
                continue;
            }

            // Textfälten sparas som "Rubrik: värde", en rad per fält
            $values  = $notes[$itemId] ?? [];
            $values  = is_array($values) ? $values : [$values];
            $rows    = [];
            $missing = false;

            foreach (self::fields($item) as $index => $field) {
                $value = trim(preg_replace('/\s+/u', ' ', (string) ($values[$index] ?? '')));

                if ($value === '') {
                    if ($field['required']) {
                        $errors[] = t('Fyll i "{field}" för {item}.', ['field' => $field['label'], 'item' => $item['name']]);
                        $missing  = true;
                    }

                    continue;
                }

                $rows[] = $field['label'] . ': ' . mb_substr($value, 0, 255);
            }

            if ($missing) {
                continue;
            }

            $lines[] = [
                'item'     => $item,
                'quantity' => $quantity,
                'note'     => implode("\n", $rows),
            ];
        }

        if (!$lines && !$errors) {
            $errors[] = t('Välj minst en artikel.');
        }

        return ['lines' => $lines, 'errors' => $errors];
    }

    /**
     * Skapa en beställning som ärende.
     *
     * $info: for_whom, message
     */
    public static function createOrder(array $user, array $lines, array $info): array
    {
        $subject = t('Beställning: ') . implode(', ', array_map(
            fn ($l) => $l['quantity'] . ' st ' . $l['item']['name'],
            $lines
        ));

        if (mb_strlen($subject) > 200) {
            $subject = mb_substr($subject, 0, 197) . '...';
        }

        $body = self::buildBody($user, $lines, $info);

        $categoryId = DB::value("SELECT id FROM categories WHERE name = 'Beställning' LIMIT 1");

        return DB::transaction(function () use ($user, $lines, $subject, $body, $categoryId) {
            $result = Tickets::create([
                'subject'      => $subject,
                'body'         => $body,
                'requester_id' => $user['id'],
                'created_by'   => $user['id'],
                'category_id'  => $categoryId,
                'priority'     => 'normal',
                'source'       => 'web',
                'ticket_type'  => 'order',
            ]);

            foreach ($lines as $line) {
                DB::insert('order_lines', [
                    'ticket_id'  => $result['ticket_id'],
                    'item_id'    => $line['item']['id'],
                    'item_name'  => $line['item']['name'],
                    'group_name' => $line['item']['group_name'],
                    'quantity'   => $line['quantity'],
                    'note'       => $line['note'] !== '' ? $line['note'] : null,
                ]);
            }

            return $result;
        });
    }

    /**
     * Tolka fältet "Beställs till".
     *
     * Antingen en person som valts i listan ($userId) eller en e-postadress.
     * Finns adressen inte skapas ett konto när beställningen skickas ($invite = true).
     * Tomt, eller beställaren själv, betyder att beställningen gäller beställaren.
     *
     * @return array{user: ?array, email: ?string, error: ?string}
     */
    public static function resolveRecipient(array $orderer, string $text, int $userId): array
    {
        $none = ['user' => null, 'email' => null, 'error' => null];
        $text = trim($text);

        if ($text === '') {
            return $none;
        }

        $recipient = null;

        if ($userId > 0) {
            $recipient = Users::find($userId);

            if ($recipient && !Users::canSee($orderer, $userId)) {
                $recipient = null;
            }
        }

        if ($recipient === null) {
            if (!filter_var($text, FILTER_VALIDATE_EMAIL)) {
                return array_merge($none, ['error' => t('Välj en person i listan eller skriv en e-postadress.')]);
            }

            $email = mb_strtolower($text);

            if (Users::isServiceAccount($email)) {
                return array_merge($none, ['error' => t('Ogiltig e-postadress.')]);
            }

            $recipient = Users::findByEmail($email);

            if ($recipient === null) {
                return ['user' => null, 'email' => $email, 'error' => null];
            }
        }

        if (!$recipient['is_active']) {
            return array_merge($none, ['error' => t('{name} har ett inaktiverat konto.', ['name' => $recipient['name']])]);
        }

        // Beställaren själv: ingen deltagare
        if ((int) $recipient['id'] === (int) $orderer['id']) {
            return $none;
        }

        return ['user' => $recipient, 'email' => null, 'error' => null];
    }

    /**
     * Textbeskrivning av beställningen (blir första kommentaren och syns i mail).
     */
    private static function buildBody(array $user, array $lines, array $info): string
    {
        $rows = [];

        foreach ($lines as $line) {
            $row = '- ' . $line['quantity'] . ' st ' . $line['item']['name'] . ' (' . $line['item']['group_name'] . ')';

            if ($line['note'] !== '') {
                $row .= "\n    " . str_replace("\n", "\n    ", $line['note']);
            }

            $rows[] = $row;
        }

        $text  = "Beställda artiklar:\n" . implode("\n", $rows) . "\n\n";
        $text .= t('Beställare: ') . $user['name'] . ' <' . $user['email'] . ">\n";
        $text .= t('Beställs till: ') . (trim($info['for_whom'] ?? '') !== '' ? trim($info['for_whom']) : $user['name']) . "\n";

        if (trim($info['company'] ?? '') !== '') {
            $text .= t('Bolag:') . ' ' . trim($info['company']) . "\n";
        }

        if (trim($info['delivery'] ?? '') !== '') {
            $text .= "\n" . t('Leveransadress:') . "\n" . trim($info['delivery']) . "\n";
        }

        if (trim($info['message'] ?? '') !== '') {
            $text .= "\n" . t('Övrig info:') . "\n" . trim($info['message']) . "\n";
        }

        return $text;
    }
}
