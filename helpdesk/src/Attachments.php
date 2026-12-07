<?php
/**
 * Bilagor: uppladdning, lagring på disk och uppslag.
 */

class Attachments
{
    /**
     * Normalisera $_FILES['x'] med flera filer till en lista.
     */
    public static function normalizeFiles(?array $files): array
    {
        if (!$files || !isset($files['name'])) {
            return [];
        }

        if (!is_array($files['name'])) {
            return [$files];
        }

        $list = [];

        foreach ($files['name'] as $i => $name) {
            $list[] = [
                'name'     => $name,
                'type'     => $files['type'][$i],
                'tmp_name' => $files['tmp_name'][$i],
                'error'    => $files['error'][$i],
                'size'     => $files['size'][$i],
            ];
        }

        return $list;
    }

    /**
     * Kontrollera uppladdade filer innan något sparas.
     * Returnerar en lista med felmeddelanden (tom om allt är ok).
     */
    public static function validateUploads(array $files): array
    {
        $errors  = [];
        $maxSize = (int) config('uploads.max_size_mb', 15) * 1024 * 1024;

        foreach ($files as $file) {
            if ($file['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            if ($file['error'] !== UPLOAD_ERR_OK) {
                $errors[] = t('Filen ') . $file['name'] . t(' kunde inte laddas upp (fel ') . $file['error'] . ').';
                continue;
            }

            if ($file['size'] > $maxSize) {
                $errors[] = t('Filen ') . $file['name'] . t(' är för stor (max ') . config('uploads.max_size_mb') . t(' MB).');
            }

            if (!self::extensionAllowed($file['name'])) {
                $errors[] = t('Filtypen för ') . $file['name'] . t(' är inte tillåten.');
            }
        }

        return $errors;
    }

    public static function extensionAllowed(string $filename): bool
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($ext, config('uploads.allowed_ext', []), true);
    }

    /**
     * Spara uppladdade filer (redan validerade) och koppla dem till ett ärende/kommentar.
     */
    public static function saveUploads(array $files, int $ticketId, ?int $commentId, ?int $userId): int
    {
        $count = 0;

        foreach ($files as $file) {
            if ($file['error'] !== UPLOAD_ERR_OK) {
                continue;
            }

            $content = file_get_contents($file['tmp_name']);

            if ($content === false) {
                continue;
            }

            self::store($file['name'], $content, $ticketId, $commentId, $userId);
            $count++;
        }

        return $count;
    }

    /**
     * Spara en fil från rått innehåll (används även för bilagor i inkommande mail).
     */
    public static function store(string $originalName, string $content, ?int $ticketId, ?int $commentId, ?int $userId, bool $inline = false): ?int
    {
        $originalName = self::cleanFilename($originalName);

        if (!self::extensionAllowed($originalName)) {
            return null;
        }

        $subDir   = date('Y/m');
        $dir      = rtrim(config('uploads.path'), '/') . '/' . $subDir;
        $ext      = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $stored   = $subDir . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        $fullPath = rtrim(config('uploads.path'), '/') . '/' . $stored;

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(t('Kunde inte skapa bilagemappen: ') . $dir);
        }

        if (file_put_contents($fullPath, $content) === false) {
            throw new RuntimeException(t('Kunde inte spara bilagan.'));
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($fullPath) ?: 'application/octet-stream';

        return DB::insert('attachments', [
            'ticket_id'     => $ticketId,
            'comment_id'    => $commentId,
            'original_name' => $originalName,
            'stored_name'   => $stored,
            'mime_type'     => $mime,
            'size_bytes'    => strlen($content),
            'uploaded_by'   => $userId,
            'is_inline'     => $inline ? 1 : 0,
        ]);
    }

    /**
     * Bild som klistras in i texten innan ärendet eller kommentaren finns.
     * Sparas utan ärende och kopplas med claimInline() när texten sparas.
     */
    public static function storeInline(array $file, int $userId): int
    {
        $errors = self::validateUploads([$file]);

        if ($errors) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($file['tmp_name']) ?: '';

        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            throw new InvalidArgumentException(t('Filen är inte en bild (PNG, JPG, GIF eller WebP).'));
        }

        $name = $file['name'] ?: 'bild.' . explode('/', $mime)[1];

        if (!pathinfo($name, PATHINFO_EXTENSION)) {
            $name .= '.' . explode('/', $mime)[1];
        }

        $id = self::store($name, (string) file_get_contents($file['tmp_name']), null, null, $userId, true);

        if (!$id) {
            throw new InvalidArgumentException(t('Bilden kunde inte sparas.'));
        }

        return $id;
    }

    /**
     * Koppla inklistrade bilder till ärendet och kommentaren.
     * Bara egna, ännu inte kopplade bilder tas med.
     *
     * @param int[] $imageIds
     */
    public static function claimInline(array $imageIds, int $userId, int $ticketId, int $commentId): void
    {
        $imageIds = array_values(array_filter(array_map('intval', $imageIds)));

        if (!$imageIds) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($imageIds), '?'));

        DB::query(
            "UPDATE attachments SET ticket_id = ?, comment_id = ?
             WHERE id IN ({$placeholders}) AND ticket_id IS NULL AND uploaded_by = ? AND is_inline = 1",
            array_merge([$ticketId, $commentId], $imageIds, [$userId])
        );
    }

    /**
     * Inklistrade bilder som aldrig sparades i något ärende (körs av cron).
     */
    public static function cleanupPending(int $hours = 24): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - $hours * 3600);
        $rows   = DB::all('SELECT * FROM attachments WHERE ticket_id IS NULL AND created_at < ?', [$cutoff]);

        foreach ($rows as $row) {
            @unlink(self::fullPath($row));
            DB::query('DELETE FROM attachments WHERE id = ?', [$row['id']]);
        }

        return count($rows);
    }

    public static function cleanFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F"<>:|?*]/u', '', $name);
        $name = trim($name, ". \t");

        return $name === '' ? 'fil' : mb_substr($name, 0, 200);
    }

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM attachments WHERE id = ?', [$id]);
    }

    public static function fullPath(array $attachment): string
    {
        return rtrim(config('uploads.path'), '/') . '/' . $attachment['stored_name'];
    }

    public static function isImage(array $attachment): bool
    {
        return in_array($attachment['mime_type'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'], true);
    }

    /**
     * Alla bilagor i ett ärende, grupperade per kommentar-id.
     */
    public static function forTicketGrouped(int $ticketId): array
    {
        $grouped = [];

        // Inklistrade bilder visas i texten, inte i bilagelistan
        foreach (DB::all('SELECT * FROM attachments WHERE ticket_id = ? AND is_inline = 0 ORDER BY id', [$ticketId]) as $row) {
            $grouped[(int) $row['comment_id']][] = $row;
        }

        return $grouped;
    }
}
