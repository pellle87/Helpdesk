<?php
/**
 * Instruktioner (kunskapsbank).
 *
 * Operatörer skriver instruktioner och väljer om vanliga användare får läsa dem.
 * Texten formateras med en liten, säker syntax:
 *
 *   # Rubrik, ## Underrubrik
 *   - punktlista        1. numrerad lista
 *   **fet text**        `kod`
 *   ```                 kodblock (flera rader)
 *   [bild:12]           bild nummer 12 (läggs in automatiskt vid uppladdning)
 *
 * All text HTML-escapas innan formateringen läggs på, så ingen HTML kan smugglas in.
 */

class Kb
{
    private const IMAGE_TYPES = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;

    // ---------------------------------------------------------
    // Uppslag
    // ---------------------------------------------------------

    public static function find(int $id): ?array
    {
        return DB::one(
            'SELECT a.*, c.name AS created_by_name, u.name AS updated_by_name
             FROM kb_articles a
             LEFT JOIN users c ON c.id = a.created_by
             LEFT JOIN users u ON u.id = a.updated_by
             WHERE a.id = ?',
            [$id]
        );
    }

    public static function canRead(array $article, array $user): bool
    {
        if (Auth::isOperator($user)) {
            return true;
        }

        if (!$article['is_public']) {
            return false;
        }

        $groups = self::groupIds((int) $article['id']);

        return !$groups || (bool) array_intersect($groups, Groups::idsFor((int) $user['id']));
    }

    /**
     * SQL-villkor: instruktionen saknar gruppbegränsning eller användaren är med i en av grupperna.
     */
    private static function groupSql(array $user, array &$params, string $alias = 'a'): string
    {
        $groupIds = Groups::idsFor((int) $user['id']);
        $sql      = "(NOT EXISTS (SELECT 1 FROM kb_article_groups kg WHERE kg.article_id = {$alias}.id)";

        if ($groupIds) {
            $sql   .= " OR EXISTS (SELECT 1 FROM kb_article_groups kg WHERE kg.article_id = {$alias}.id AND kg.group_id IN ("
                . implode(',', array_fill(0, count($groupIds), '?')) . '))';
            $params = array_merge($params, $groupIds);
        }

        return $sql . ')';
    }

    /**
     * Grupperna som får se instruktionen. Tom lista = alla.
     */
    public static function groupIds(int $articleId): array
    {
        return array_map('intval', array_column(
            DB::all('SELECT group_id FROM kb_article_groups WHERE article_id = ?', [$articleId]),
            'group_id'
        ));
    }

    public static function setGroups(int $articleId, array $groupIds): void
    {
        DB::query('DELETE FROM kb_article_groups WHERE article_id = ?', [$articleId]);

        foreach (array_unique(array_filter(array_map('intval', $groupIds))) as $groupId) {
            DB::insert('kb_article_groups', ['article_id' => $articleId, 'group_id' => $groupId]);
        }
    }

    /**
     * Sök och lista. Användare ser bara publika instruktioner.
     */
    public static function search(array $user, string $q, string $category): array
    {
        $where  = [];
        $params = [];

        if (!Auth::isOperator($user)) {
            $where[] = 'a.is_public = 1';
            $where[] = self::groupSql($user, $params);
        }

        if ($category !== '') {
            $where[]  = 'a.category = ?';
            $params[] = $category;
        }

        $q = trim($q);

        if ($q !== '') {
            // Alla ord måste finnas i rubrik, kategori eller text
            foreach (preg_split('/\s+/', $q) as $word) {
                $like     = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $word) . '%';
                $where[]  = '(a.title LIKE ? OR a.category LIKE ? OR a.body LIKE ?)';
                array_push($params, $like, $like, $like);
            }
        }

        $sql = 'SELECT a.id, a.title, a.category, a.body, a.is_public, a.views, a.updated_at
                FROM kb_articles a'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY ' . ($q !== '' ? 'a.title' : 'a.category IS NULL, a.category, a.title')
            . ' LIMIT 200';

        return DB::all($sql, $params);
    }

    public static function categories(array $user): array
    {
        $sql    = 'SELECT DISTINCT a.category FROM kb_articles a WHERE a.category IS NOT NULL AND a.category <> ""';
        $params = [];

        if (!Auth::isOperator($user)) {
            $sql .= ' AND a.is_public = 1 AND ' . self::groupSql($user, $params);
        }

        return array_column(DB::all($sql . ' ORDER BY a.category', $params), 'category');
    }

    public static function countVisible(array $user): int
    {
        if (Auth::isOperator($user)) {
            return (int) DB::value('SELECT COUNT(*) FROM kb_articles');
        }

        $params = [];

        return (int) DB::value(
            'SELECT COUNT(*) FROM kb_articles a WHERE a.is_public = 1 AND ' . self::groupSql($user, $params),
            $params
        );
    }

    // ---------------------------------------------------------
    // Spara och ta bort
    // ---------------------------------------------------------

    public static function save(?int $id, array $data, int $userId): int
    {
        $row = [
            'title'      => mb_substr(trim($data['title']), 0, 200),
            'category'   => trim($data['category']) !== '' ? mb_substr(trim($data['category']), 0, 100) : null,
            'body'       => $data['body'],
            'is_public'  => $data['is_public'] ? 1 : 0,
            'updated_by' => $userId,
        ];

        return DB::transaction(function () use ($id, $row, $userId) {
            if ($id) {
                DB::update('kb_articles', $row, 'id = :id', ['id' => $id]);
            } else {
                $row['created_by'] = $userId;
                $id = DB::insert('kb_articles', $row);
            }

            self::linkImages($id, $row['body'], $userId);

            return $id;
        });
    }

    /**
     * Koppla bilder som används i texten till instruktionen.
     */
    private static function linkImages(int $articleId, string $body, int $userId): void
    {
        preg_match_all('/\[bild:(\d+)\]/', $body, $m);

        // Bilder som ännu inte hör till någon instruktion kopplas hit.
        // Bilder från andra instruktioner får behålla sin koppling.
        foreach (array_unique(array_map('intval', $m[1])) as $imageId) {
            DB::query(
                'UPDATE kb_images SET article_id = ? WHERE id = ? AND article_id IS NULL',
                [$articleId, $imageId]
            );
        }
    }

    /**
     * Ta bort en instruktion. Dess bilder tas bort om ingen annan
     * instruktion använder dem, annars flyttas de dit.
     */
    public static function delete(int $id): void
    {
        $usage = self::imageUsage();

        foreach (DB::all('SELECT * FROM kb_images WHERE article_id = ?', [$id]) as $image) {
            $others = array_values(array_filter(
                $usage[(int) $image['id']] ?? [],
                fn ($article) => (int) $article['id'] !== $id
            ));

            if ($others) {
                DB::query('UPDATE kb_images SET article_id = ? WHERE id = ?', [$others[0]['id'], $image['id']]);
            } else {
                @unlink(self::imagePath($image));
                DB::query('DELETE FROM kb_images WHERE id = ?', [$image['id']]);
            }
        }

        DB::query('DELETE FROM kb_articles WHERE id = ?', [$id]);
    }

    public static function countView(int $id): void
    {
        DB::query('UPDATE kb_articles SET views = views + 1, updated_at = updated_at WHERE id = ?', [$id]);
    }

    // ---------------------------------------------------------
    // Bilder
    // ---------------------------------------------------------

    /**
     * Spara en uppladdad bild. Returnerar bildens id.
     */
    public static function storeImage(array $file, int $userId): int
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(t('Bilden kunde inte laddas upp.'));
        }

        if ($file['size'] > self::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException(t('Bilden är för stor (max 10 MB).'));
        }

        // Kontrollera innehållet, inte filnamnet
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';

        if (!isset(self::IMAGE_TYPES[$mime]) || @getimagesize($file['tmp_name']) === false) {
            throw new InvalidArgumentException(t('Filen är ingen bild (PNG, JPG, GIF eller WebP).'));
        }

        $subDir = 'kb/' . date('Y/m');
        $dir    = APP_ROOT . '/storage/' . $subDir;

        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(t('Kan inte skapa mappen för bilder.'));
        }

        $stored = $subDir . '/' . bin2hex(random_bytes(16)) . '.' . self::IMAGE_TYPES[$mime];

        if (!move_uploaded_file($file['tmp_name'], APP_ROOT . '/storage/' . $stored)) {
            throw new RuntimeException(t('Kunde inte spara bilden.'));
        }

        return DB::insert('kb_images', [
            'original_name' => Attachments::cleanFilename((string) $file['name']),
            'stored_name'   => $stored,
            'mime_type'     => $mime,
            'size_bytes'    => (int) $file['size'],
            'uploaded_by'   => $userId,
        ]);
    }

    public static function findImage(int $id): ?array
    {
        return DB::one(
            'SELECT i.*, a.is_public
             FROM kb_images i
             LEFT JOIN kb_articles a ON a.id = i.article_id
             WHERE i.id = ?',
            [$id]
        );
    }

    public static function imagePath(array $image): string
    {
        return APP_ROOT . '/storage/' . $image['stored_name'];
    }

    /**
     * Vilka instruktioner använder respektive bild?
     *
     * @return array<int, list<array{id:int, title:string, is_public:int}>>
     */
    public static function imageUsage(): array
    {
        $usage = [];

        foreach (DB::all('SELECT id, title, body, is_public FROM kb_articles') as $article) {
            preg_match_all('/\[bild:(\d+)\]/', $article['body'], $m);

            foreach (array_unique(array_map('intval', $m[1])) as $imageId) {
                $usage[$imageId][] = [
                    'id'        => (int) $article['id'],
                    'title'     => $article['title'],
                    'is_public' => (int) $article['is_public'],
                ];
            }
        }

        return $usage;
    }

    /**
     * Alla uppladdade bilder med uppgift om var de används, nyast först.
     */
    public static function library(): array
    {
        $usage  = self::imageUsage();
        $images = DB::all(
            'SELECT i.id, i.original_name, i.size_bytes, i.created_at, u.name AS uploaded_by_name
             FROM kb_images i
             LEFT JOIN users u ON u.id = i.uploaded_by
             ORDER BY i.created_at DESC, i.id DESC'
        );

        foreach ($images as &$image) {
            $image['used_in'] = array_map(
                fn ($article) => ['id' => $article['id'], 'title' => $article['title']],
                $usage[(int) $image['id']] ?? []
            );
            $image['url'] = url('kb_image.php', ['id' => $image['id']]);
        }

        return $images;
    }

    /**
     * Får användaren se bilden? Bilder i synliga instruktioner är öppna
     * för alla inloggade, övriga bara för operatörer.
     */
    public static function canViewImage(array $image, array $user): bool
    {
        if (Auth::isOperator($user) || $image['is_public']) {
            return true;
        }

        foreach (self::imageUsage()[(int) $image['id']] ?? [] as $article) {
            if ($article['is_public'] && self::canRead(['id' => $article['id'], 'is_public' => 1], $user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ta bort en bild som inte används i någon instruktion.
     */
    public static function deleteImage(int $id): void
    {
        $image = DB::one('SELECT * FROM kb_images WHERE id = ?', [$id]);

        if (!$image) {
            throw new InvalidArgumentException(t('Bilden finns inte.'));
        }

        $usedIn = self::imageUsage()[$id] ?? [];

        if ($usedIn) {
            throw new InvalidArgumentException(
                t('Bilden används i ') . implode(', ', array_column($usedIn, 'title')) . t('. Ta bort den ur texten först.')
            );
        }

        @unlink(self::imagePath($image));
        DB::query('DELETE FROM kb_images WHERE id = ?', [$id]);
    }

    // ---------------------------------------------------------
    // Formatering
    // ---------------------------------------------------------

    /**
     * Gör om instruktionstext till säker HTML.
     */
    public static function render(string $text): string
    {
        $lines  = preg_split('/\R/', $text);
        $html   = [];
        $list   = null;
        $para   = [];
        $code   = null;

        $flushPara = function () use (&$para, &$html) {
            if ($para) {
                $html[] = '<p>' . implode('<br>', $para) . '</p>';
                $para   = [];
            }
        };

        $closeList = function () use (&$list, &$html) {
            if ($list) {
                $html[] = '</' . $list . '>';
                $list   = null;
            }
        };

        foreach ($lines as $line) {
            // Kodblock
            if (preg_match('/^\s*```/', $line)) {
                if ($code === null) {
                    $flushPara();
                    $closeList();
                    $code = [];
                } else {
                    $html[] = '<pre class="kb-code">' . h(implode("\n", $code)) . '</pre>';
                    $code   = null;
                }
                continue;
            }

            if ($code !== null) {
                $code[] = $line;
                continue;
            }

            $trimmed = trim($line);

            if ($trimmed === '') {
                $flushPara();
                $closeList();
                continue;
            }

            // Rubriker
            if (preg_match('/^(#{1,3})\s+(.+)$/', $trimmed, $m)) {
                $flushPara();
                $closeList();
                $level  = strlen($m[1]) + 1;
                $html[] = "<h{$level}>" . self::inline($m[2]) . "</h{$level}>";
                continue;
            }

            // Listor
            if (preg_match('/^([-*]|\d+\.)\s+(.+)$/', $trimmed, $m)) {
                $flushPara();
                $type = ctype_digit(rtrim($m[1], '.')) ? 'ol' : 'ul';

                if ($list !== $type) {
                    $closeList();
                    $html[] = '<' . $type . '>';
                    $list   = $type;
                }

                $html[] = '<li>' . self::inline($m[2]) . '</li>';
                continue;
            }

            // Bild ensam på en rad
            if (preg_match('/^\[bild:(\d+)\]$/', $trimmed, $m)) {
                $flushPara();
                $closeList();
                $html[] = '<figure class="kb-figure">' . self::imageTag((int) $m[1]) . '</figure>';
                continue;
            }

            $closeList();
            $para[] = self::inline($trimmed);
        }

        if ($code !== null) {
            $html[] = '<pre class="kb-code">' . h(implode("\n", $code)) . '</pre>';
        }

        $flushPara();
        $closeList();

        return implode("\n", $html);
    }

    /**
     * Formatering inom en rad: escape först, sedan fet, kod, bilder och länkar.
     */
    private static function inline(string $text): string
    {
        $html = h($text);

        // `kod` (innehållet skyddas från övrig formatering)
        $codes = [];
        $html  = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$codes) {
            $codes[] = '<code>' . $m[1] . '</code>';
            return "\x00" . (count($codes) - 1) . "\x00";
        }, $html);

        $html = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $html);

        $html = preg_replace(
            '~(https?://[^\s<]+)~i',
            '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>',
            $html
        );

        $html = preg_replace_callback('/\[bild:(\d+)\]/', fn ($m) => self::imageTag((int) $m[1]), $html);

        return preg_replace_callback("/\x00(\d+)\x00/", fn ($m) => $codes[(int) $m[1]], $html);
    }

    private static function imageTag(int $id): string
    {
        $src = h(url('kb_image.php', ['id' => $id]));

        return '<a href="' . $src . '" class="lightbox"><img src="' . $src . '" alt="Bild ' . $id . '" loading="lazy" class="kb-image"></a>';
    }

    /**
     * Förhandsvisning till listan: de första raderna med radbrytningar,
     * listpunkter och numrering kvar, men utan övrig formatering.
     * Rubriker hoppas över eftersom kortet redan har en rubrik.
     */
    public static function preview(string $text, int $maxLines = 4): string
    {
        $lines  = [];
        $inCode = false;

        foreach (preg_split('/\R/', $text) as $line) {
            $trimmed = trim($line);

            if (preg_match('/^```/', $trimmed)) {
                $inCode = !$inCode;
                continue;
            }

            if ($inCode || $trimmed === '' || preg_match('/^#{1,3}\s/', $trimmed)) {
                continue;
            }

            $trimmed = trim(preg_replace(['/\[bild:\d+\]/', '/\*\*(.+?)\*\*/', '/`([^`]+)`/'], ['', '$1', '$1'], $trimmed));

            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^[-*]\s+(.+)$/', $trimmed, $m)) {
                $html = '<span class="kb-preview-marker">•</span>' . h($m[1]);
            } elseif (preg_match('/^(\d+)\.\s+(.+)$/', $trimmed, $m)) {
                $html = '<span class="kb-preview-marker">' . (int) $m[1] . '.</span>' . h($m[2]);
            } else {
                $html = h($trimmed);
            }

            $lines[] = '<span class="kb-preview-line">' . $html . '</span>';

            if (count($lines) >= $maxLines) {
                break;
            }
        }

        return implode('', $lines);
    }

    /**
     * Första bilden i texten, till miniatyren i listan.
     */
    public static function firstImage(string $text): ?int
    {
        return preg_match('/\[bild:(\d+)\]/', $text, $m) ? (int) $m[1] : null;
    }

    /**
     * Kort utdrag utan formatering, för listan.
     */
    public static function excerpt(string $text, int $length = 160): string
    {
        $plain = preg_replace(['/\[bild:\d+\]/', '/```/', '/[#*`]+/', '/^\s*([-]|\d+\.)\s+/m'], '', $text);
        $plain = trim(preg_replace('/\s+/', ' ', $plain));

        return mb_strlen($plain) > $length ? mb_substr($plain, 0, $length) . '…' : $plain;
    }
}
