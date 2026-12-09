<?php
/**
 * Backup av filer och databas (används av uppdateringen och kan köras manuellt).
 *
 * En backup är en zip med:
 *   helpdesk/...    programfilerna (utan bilagor, backuper och temporära filer)
 *   database.sql    databasdump, en SQL-sats per rad
 */

class Backup
{
    /**
     * Antal backuper att spara (Administration -> Uppdatering).
     */
    public static function keep(): int
    {
        $value = DB::getSetting('backup_keep');

        return $value === null ? 5 : max(1, min(50, (int) $value));
    }

    /**
     * Ska bilagor (storage/attachments) ingå i backupen?
     */
    public static function includeAttachments(): bool
    {
        return DB::getSetting('backup_attachments') === '1';
    }

    /**
     * Mappen som valts under Administration -> Uppdatering (tom = standard).
     */
    public static function customDir(): string
    {
        return rtrim(trim((string) DB::getSetting('backup_dir')), '/\\');
    }

    public static function defaultDir(): string
    {
        return APP_ROOT . '/storage/backups';
    }

    /**
     * Den valda mappen om den går att använda, annars standardmappen.
     */
    public static function dir(): string
    {
        $custom = self::customDir();

        if ($custom !== '' && self::usable($custom)) {
            return $custom;
        }

        $dir = self::defaultDir();

        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(t('Kan inte skapa backupmappen: ') . $dir);
        }

        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }

        return $dir;
    }

    /**
     * Finns en vald mapp som inte går att använda? Visas som varning på sidan.
     */
    public static function customDirProblem(): ?string
    {
        $custom = self::customDir();

        return $custom !== '' && !self::usable($custom) ? $custom : null;
    }

    /**
     * Kontrollera en mapp som ska sparas som backupmapp. Returnerar ett felmeddelande eller null.
     */
    public static function validateDir(string $dir): ?string
    {
        $invalid = !preg_match('~^(/|[A-Za-z]:[\\\\/])~', $dir)
            || str_contains($dir, '..')
            || str_contains($dir, "\0")
            || strlen($dir) > 240;

        if ($invalid) {
            return t('Ange en absolut sökväg, t.ex. /var/backups/helpdesk.');
        }

        // Backuper innehåller databasen och får inte gå att ladda ner direkt från webben.
        // Kontrolleras både före (sökvägen som den är skriven) och efter att mappen skapats (symlänkar).
        if (self::insidePublic($dir)) {
            return t('Backupmappen får inte ligga i public-mappen.');
        }

        if (!self::usable($dir)) {
            return t('Mappen {dir} kan inte skapas eller skrivas av webbservern.', ['dir' => $dir]);
        }

        if (self::insidePublic((string) realpath($dir))) {
            return t('Backupmappen får inte ligga i public-mappen.');
        }

        return null;
    }

    private static function insidePublic(string $dir): bool
    {
        $public = str_replace('\\', '/', (string) realpath(APP_ROOT . '/public')) . '/';
        $path   = str_replace('\\', '/', $dir) . '/';

        return str_starts_with($path, $public);
    }

    private static function usable(string $dir): bool
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        return is_dir($dir) && is_writable($dir);
    }

    /**
     * Skapa en backup. Returnerar sökvägen till zip-filen.
     */
    public static function create(string $label = 'manuell'): string
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException(t('PHP-tillägget zip (ZipArchive) saknas.'));
        }

        @set_time_limit(600);

        $dir  = self::dir();
        $name = sprintf(
            'helpdesk-%s-%s-%s-%s.zip',
            APP_VERSION,
            preg_replace('/[^a-z0-9]+/i', '', $label),
            date('Ymd-His'),
            // Slumpdel så att namnet inte kan gissas om mappen ändå skulle nås från webben
            bin2hex(random_bytes(4))
        );
        $file = $dir . '/' . $name;
        $dump = $dir . '/dump-' . bin2hex(random_bytes(6)) . '.sql';

        try {
            self::dumpDatabase($dump);

            $zip = new ZipArchive();

            if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException(t('Kan inte skapa backupfilen.'));
            }

            $zip->addFile($dump, 'database.sql');
            $zip->addFromString('backup.json', json_encode([
                'version' => APP_VERSION,
                'created' => date('c'),
                'label'   => $label,
            ]));

            foreach (self::appFiles() as $absolute => $relative) {
                $zip->addFile($absolute, 'helpdesk/' . $relative);
            }

            if (!$zip->close()) {
                throw new RuntimeException(t('Backupen kunde inte skrivas.'));
            }
        } finally {
            @unlink($dump);
        }

        self::prune();

        return $file;
    }

    /**
     * Programfiler som ska med i backupen.
     *
     * @return array<string, string> absolut sökväg => relativ sökväg
     */
    private static function appFiles(): array
    {
        $files    = [];
        $skipDir  = self::relativeBackupDir();
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(APP_ROOT, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS)
        );

        foreach ($iterator as $item) {
            if (!$item->isFile()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen(APP_ROOT) + 1));

            if (
                str_starts_with($relative, 'storage/backups/')
                || ($skipDir !== null && str_starts_with($relative, $skipDir))
                || str_starts_with($relative, 'storage/update_tmp/')
                || (str_starts_with($relative, 'storage/attachments/') && !self::includeAttachments())
                || str_starts_with($relative, 'storage/sessions/')
                || $relative === 'storage/maintenance.flag'
            ) {
                continue;
            }

            $files[$item->getPathname()] = $relative;
        }

        return $files;
    }

    /**
     * Dumpa databasen till en fil. Varje SQL-sats står på en egen rad.
     */
    /**
     * Den valda backupmappen relativt programmappen, om den ligger där (så att den inte tas med i backupen).
     */
    private static function relativeBackupDir(): ?string
    {
        $root = str_replace('\\', '/', (string) realpath(APP_ROOT)) . '/';
        $dir  = str_replace('\\', '/', (string) realpath(self::dir())) . '/';

        return str_starts_with($dir, $root) ? substr($dir, strlen($root)) : null;
    }

    public static function dumpDatabase(string $file): void
    {
        $pdo = DB::pdo();
        $out = fopen($file, 'wb');

        if (!$out) {
            throw new RuntimeException(t('Kan inte skriva databasdumpen.'));
        }

        fwrite($out, "-- Helpdesk " . APP_VERSION . " databasdump " . date('c') . "\n");
        fwrite($out, "SET NAMES utf8mb4;\n");
        fwrite($out, "SET FOREIGN_KEY_CHECKS = 0;\n");

        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);

        foreach ($tables as [$table]) {
            $create = $pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1];

            fwrite($out, 'DROP TABLE IF EXISTS `' . $table . "`;\n");
            fwrite($out, preg_replace('/\s*\R\s*/', ' ', $create) . ";\n");

            $stmt = $pdo->query('SELECT * FROM `' . $table . '`', PDO::FETCH_NUM);

            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                $values = array_map(
                    fn ($value) => $value === null ? 'NULL' : $pdo->quote((string) $value),
                    $row
                );

                fwrite($out, 'INSERT INTO `' . $table . '` VALUES (' . implode(', ', $values) . ");\n");
            }
        }

        fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n");
        fclose($out);
    }

    /**
     * Återställ databas och filer från en backup.
     */
    public static function restore(string $file, array &$log): void
    {
        @set_time_limit(600);

        $zip = new ZipArchive();

        if ($zip->open($file) !== true) {
            throw new RuntimeException(t('Kan inte öppna backupen.'));
        }

        $sql = $zip->getFromName('database.sql');

        if ($sql === false) {
            $zip->close();
            throw new RuntimeException(t('Backupen innehåller ingen databas.'));
        }

        $zip->close();

        // Vid återställning tas även storage/ med (bilagor, bilder, krypteringsnyckel)
        $count = Updater::extract($file, 'helpdesk/', APP_ROOT, true);
        $log[] = t('Återställde {count} filer.', ['count' => $count]);

        $pdo        = DB::pdo();
        $statements = 0;

        foreach (preg_split('/\R/', $sql) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '--')) {
                continue;
            }

            $pdo->exec(rtrim($line, ';'));
            $statements++;
        }

        $log[] = t('Databasen återställd ({count} SQL-satser).', ['count' => $statements]);
    }

    /**
     * Befintliga backuper, nyast först.
     */
    public static function all(): array
    {
        $list = [];

        try {
            $dir = self::dir();
        } catch (Throwable $e) {
            return [];
        }

        foreach (glob($dir . '/helpdesk-*.zip') ?: [] as $file) {
            $list[] = [
                'name'    => basename($file),
                'size'    => filesize($file),
                'created' => filemtime($file),
            ];
        }

        usort($list, fn ($a, $b) => $b['created'] <=> $a['created']);

        return $list;
    }

    /**
     * Sökväg till en backup utifrån namnet (skyddar mot ../).
     */
    public static function path(string $name): ?string
    {
        if (!preg_match('/^helpdesk-[A-Za-z0-9.\-]+\.zip$/', $name)) {
            return null;
        }

        $file = self::dir() . '/' . $name;

        return is_file($file) ? $file : null;
    }

    public static function delete(string $name): bool
    {
        $file = self::path($name);

        return $file !== null && @unlink($file);
    }

    /**
     * Behåll bara de senaste backuperna.
     */
    private static function prune(): void
    {
        foreach (array_slice(self::all(), self::keep()) as $old) {
            @unlink(self::dir() . '/' . $old['name']);
        }
    }
}
