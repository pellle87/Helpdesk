<?php
/**
 * Uppdatering från GitHub-releaser (samma princip som i vmmon).
 *
 * Flöde:
 *  1. Hämta senaste release från GitHub (eller ladda upp en zip manuellt)
 *  2. Kontrollera att zip-filen är en Helpdesk-release och läs versionen
 *  3. Backup av filer och databas
 *  4. Underhållsläge, ersätt filer (config.php och storage/ rörs inte)
 *  5. Kör SQL-migreringar install/upgrade_<version>.sql mellan gammal och ny version
 *
 * I Docker-containern är uppdateringen avstängd. Där uppdaterar man imagen i stället.
 */

class Updater
{
    // Kontrollera GitHub högst var 12:e timme (vid fel: en gång i timmen)
    private const CHECK_INTERVAL       = 43200;
    private const CHECK_INTERVAL_ERROR = 3600;

    public static function repo(): string
    {
        return (string) config('update.repo', 'pellle87/Helpdesk');
    }

    /**
     * Körs Helpdesk i en container? Då uppdateras den genom att byta image,
     * inte genom att skriva över filerna inifrån.
     * HELPDESK_CONTAINER=0 stänger av kontrollen, t.ex. om koden ligger i en
     * monterad volym och man ändå vill uppdatera härifrån.
     */
    public static function isContainer(): bool
    {
        static $result = null;

        if ($result !== null) {
            return $result;
        }

        $env = getenv('HELPDESK_CONTAINER');

        if ($env === '1' || $env === '0') {
            return $result = $env === '1';
        }

        // Docker och Podman lägger en markeringsfil i roten
        if (@is_file('/.dockerenv') || @is_file('/run/.containerenv')) {
            return $result = true;
        }

        if (getenv('KUBERNETES_SERVICE_HOST') !== false) {
            return $result = true;
        }

        // Linux: kontrollgruppen för process 1 avslöjar de flesta containermotorer
        $cgroup = @file_get_contents('/proc/1/cgroup');

        return $result = is_string($cgroup)
            && preg_match('/docker|containerd|kubepods|libpod|lxc/i', $cgroup) === 1;
    }

    /**
     * Kontrollera att webbservern kan skriva där uppdatering och backup behöver.
     * Returnerar en lista med problem (tom om allt är ok).
     */
    public static function permissionProblems(): array
    {
        $problems = [];

        foreach (['storage', 'storage/backups', 'storage/update_tmp'] as $relative) {
            $path = APP_ROOT . '/' . $relative;

            if (!is_dir($path)) {
                @mkdir($path, 0750, true);
            }

            if (!is_dir($path) || !is_writable($path)) {
                $problems[] = $relative . '/';
            }
        }

        // Programfilerna måste kunna skrivas över vid uppdatering (inte i containern)
        if (!self::isContainer()) {
            foreach (['', 'src', 'public', 'install'] as $relative) {
                $path = rtrim(APP_ROOT . '/' . $relative, '/');

                if (!is_writable($path)) {
                    $problems[] = ($relative === '' ? 'programmappen' : $relative . '/');
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Vem PHP körs som (för instruktionen om chown).
     */
    public static function phpUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());

            if (!empty($info['name'])) {
                return $info['name'];
            }
        }

        return get_current_user() ?: 'www-data';
    }

    public static function tmpDir(): string
    {
        $dir = APP_ROOT . '/storage/update_tmp';

        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(t('Kan inte skapa mappen ') . $dir);
        }

        return $dir;
    }

    // ---------------------------------------------------------
    // GitHub
    // ---------------------------------------------------------

    /**
     * HTTP GET mot GitHub. Sparar till fil om $file anges.
     *
     * @return array{0:int, 1:string, 2:string} [statuskod, innehåll, felmeddelande]
     */
    private static function githubGet(string $url, ?string $file = null): array
    {
        $ch     = curl_init($url);
        $handle = $file ? fopen($file, 'wb') : null;

        $options = [
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_MAXREDIRS       => 5,
            CURLOPT_TIMEOUT         => 120,
            CURLOPT_CONNECTTIMEOUT  => 10,
            CURLOPT_USERAGENT       => 'helpdesk/' . APP_VERSION,
            CURLOPT_HTTPHEADER      => ['Accept: application/vnd.github+json'],
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ];

        if ($handle) {
            $options[CURLOPT_FILE] = $handle;
        } else {
            $options[CURLOPT_RETURNTRANSFER] = true;
        }

        curl_setopt_array($ch, $options);

        $body  = curl_exec($ch);
        $code  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        curl_close($ch);

        if ($handle) {
            fclose($handle);
        }

        return [$code, is_string($body) ? $body : '', $error];
    }

    /**
     * Senaste release på GitHub, eller null om inga releaser är publicerade än.
     *
     * @return array{version:string, url:string, notes:string, page:string}|null
     */
    public static function latestRelease(): ?array
    {
        [$code, $body, $error] = self::githubGet('https://api.github.com/repos/' . self::repo() . '/releases/latest');

        // GitHub svarar 404 när repot finns men saknar releaser
        if ($code === 404) {
            return null;
        }

        $json = $code === 200 ? json_decode($body, true) : null;

        if (!is_array($json) || empty($json['tag_name'])) {
            throw new RuntimeException(t('Kunde inte hämta senaste release från GitHub: ') . ($error ?: 'HTTP ' . $code));
        }

        $version = ltrim((string) $json['tag_name'], 'vV');

        if (!preg_match('/^\d+(\.\d+)*$/', $version)) {
            throw new RuntimeException(t('Releasens tagg är inte ett versionsnummer: ') . $json['tag_name']);
        }

        // Föredra Helpdesk_<version>.zip, annars GitHubs källkods-zip
        $url  = '';
        $name = '';

        foreach ((array) ($json['assets'] ?? []) as $asset) {
            if (preg_match('/^helpdesk[_-].*\.zip$/i', (string) ($asset['name'] ?? '')) && !empty($asset['browser_download_url'])) {
                $url  = (string) $asset['browser_download_url'];
                $name = (string) $asset['name'];
                break;
            }
        }

        // Signaturen till zip-filen (<zip>.sig), se ReleaseSignature
        $sig = '';

        foreach ((array) ($json['assets'] ?? []) as $asset) {
            if ($name !== '' && (string) ($asset['name'] ?? '') === $name . '.sig' && !empty($asset['browser_download_url'])) {
                $sig = (string) $asset['browser_download_url'];
                break;
            }
        }

        if ($url === '') {
            $url = (string) ($json['zipball_url'] ?? '');
        }

        return [
            'version' => $version,
            'url'     => str_starts_with($url, 'https://') ? $url : '',
            'name'    => $name,
            'sig'     => str_starts_with($sig, 'https://') ? $sig : '',
            'notes'   => (string) ($json['body'] ?? ''),
            'page'    => (string) ($json['html_url'] ?? ''),
        ];
    }

    /**
     * Kontrollera om det finns en ny version. Sparar resultatet i settings och
     * mailar administratörerna en gång per ny version.
     */
    public static function autoCheck(bool $force = false): ?array
    {
        $now       = time();
        $lastCheck = (int) DB::getSetting('update_checked_at');
        $lastError = (string) DB::getSetting('update_error');
        $interval  = $lastError === '' ? self::CHECK_INTERVAL : self::CHECK_INTERVAL_ERROR;

        if (!$force && $now - $lastCheck < $interval) {
            return null;
        }

        DB::setSetting('update_checked_at', (string) $now);

        try {
            $release = self::latestRelease();
        } catch (Throwable $e) {
            DB::setSetting('update_error', $e->getMessage());
            return null;
        }

        DB::setSetting('update_error', '');

        if ($release === null) {
            DB::setSetting('update_latest', '');
            DB::setSetting('update_notes', '');
            DB::setSetting('update_no_release', '1');

            return null;
        }

        DB::setSetting('update_no_release', '');
        DB::setSetting('update_latest', $release['version']);
        DB::setSetting('update_notes', mb_substr($release['notes'], 0, 5000));

        if (
            version_compare($release['version'], APP_VERSION, '>')
            && DB::getSetting('update_notified') !== $release['version']
            && config('update.notify_admins', true)
        ) {
            self::notifyAdmins($release);
            DB::setSetting('update_notified', $release['version']);
        }

        return $release;
    }

    private static function notifyAdmins(array $release): void
    {
        $link    = url('admin/update.php');
        $version = h($release['version']);
        $current = h(APP_VERSION);
        $notes   = $release['notes'] !== '' ? '<pre style="white-space:pre-wrap;font-family:inherit;">' . h($release['notes']) . '</pre>' : '';

        $how = self::isContainer()
            ? '<p>Uppdatera med <code>docker compose pull &amp;&amp; docker compose up -d</code>.</p>'
            : '<p><a href="' . h($link) . '">Öppna uppdateringssidan</a> för att installera.</p>';

        $html = "<p>Version {$version} av Helpdesk finns (du har {$current}).</p>{$notes}{$how}";

        foreach (DB::all("SELECT * FROM users WHERE role = 'admin' AND is_active = 1") as $admin) {
            Mailer::queue($admin['email'], $admin['name'], t('Ny version av Helpdesk: ') . $release['version'], $html);
        }
    }

    /**
     * Hämta signaturen för releasen och kontrollera den nedladdade zip-filen.
     * Kastar RuntimeException (och tar bort filen) om den inte får installeras.
     *
     * @return string[] Vad som kontrollerades
     */
    public static function verifyDownload(array $release, string $file): array
    {
        try {
            if ($release['sig'] === '') {
                throw new RuntimeException(t('Releasen saknar signatur (.sig) och installeras inte. Ladda upp zip-filen manuellt om du litar på den.'));
            }

            [$code, $body, $error] = self::githubGet($release['sig']);

            if ($code !== 200) {
                throw new RuntimeException(t('Signaturen kunde inte hämtas från GitHub: ') . ($error ?: 'HTTP ' . $code));
            }

            return ReleaseSignature::verify($file, $release['name'], (string) $body);
        } catch (RuntimeException $e) {
            @unlink($file);
            throw $e;
        }
    }

    public static function download(string $url): string
    {
        foreach (glob(self::tmpDir() . '/release-*.zip') ?: [] as $old) {
            @unlink($old);
        }

        $file = self::tmpDir() . '/release-' . bin2hex(random_bytes(6)) . '.zip';

        [$code, , $error] = self::githubGet($url, $file);

        if ($code !== 200 || !is_file($file) || filesize($file) < 1000) {
            @unlink($file);
            throw new RuntimeException(t('Nedladdningen från GitHub misslyckades: ') . ($error ?: 'HTTP ' . $code));
        }

        return $file;
    }

    // ---------------------------------------------------------
    // Zip-hantering
    // ---------------------------------------------------------

    /**
     * Kontrollera att zip-filen är en Helpdesk-release.
     *
     * @return array{version:string, prefix:string}
     */
    public static function inspect(string $file): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException(t('PHP-tillägget zip (ZipArchive) saknas på servern.'));
        }

        $zip = new ZipArchive();

        if ($zip->open($file) !== true) {
            throw new RuntimeException(t('Filen är ingen giltig zip-fil.'));
        }

        // Hitta src/bootstrap.php med kortast sökväg (fungerar för både vår zip och GitHubs källkods-zip)
        $best = null;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (preg_match('~^((?:[^/]+/)*)src/bootstrap\.php$~', $name, $m)) {
                if ($best === null || strlen($m[1]) < strlen($best['prefix'])) {
                    $best = ['prefix' => $m[1], 'index' => $i];
                }
            }
        }

        if ($best === null) {
            $zip->close();
            throw new RuntimeException('Filen verkar inte vara en Helpdesk-release (src/bootstrap.php saknas).');
        }

        $bootstrap = (string) $zip->getFromIndex($best['index']);
        $zip->close();

        if (!preg_match("~define\('APP_VERSION',\s*'([0-9][0-9.]*)'\)~", $bootstrap, $m)) {
            throw new RuntimeException(t('Kunde inte läsa versionen i zip-filen.'));
        }

        return ['version' => $m[1], 'prefix' => $best['prefix']];
    }

    /**
     * Filer som aldrig ersätts: lokal konfiguration och allt i storage/.
     */
    private static function skip(string $relative, bool $includeStorage = false): bool
    {
        if ($relative === 'config.php') {
            return true;
        }

        if (!str_starts_with($relative, 'storage/')) {
            return false;
        }

        // Vid återställning av backup: storage/ ska med, utom det som hör till den här körningen
        return !$includeStorage
            || str_starts_with($relative, 'storage/backups/')
            || str_starts_with($relative, 'storage/update_tmp/')
            || str_starts_with($relative, 'storage/sessions/')
            || $relative === 'storage/maintenance.flag';
    }

    /**
     * Packa upp filerna under $prefix till $target. Returnerar antal filer.
     */
    public static function extract(string $file, string $prefix, string $target, bool $includeStorage = false): int
    {
        $zip = new ZipArchive();

        if ($zip->open($file) !== true) {
            throw new RuntimeException(t('Kan inte öppna zip-filen.'));
        }

        $count = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if ($prefix !== '' && !str_starts_with($name, $prefix)) {
                continue;
            }

            $relative = substr($name, strlen($prefix));

            // Mappar, sökvägar som försöker ta sig ut och skyddade filer hoppas över
            if (
                $relative === ''
                || str_ends_with($relative, '/')
                || str_contains($relative, '..')
                || str_starts_with($relative, '/')
                || str_contains($relative, "\0")
                || self::skip($relative, $includeStorage)
            ) {
                continue;
            }

            $destination = $target . '/' . $relative;
            $directory   = dirname($destination);

            if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new RuntimeException(t('Kan inte skapa mappen ') . dirname($relative));
            }

            $data = $zip->getFromIndex($i);

            if ($data === false) {
                throw new RuntimeException(t('Kan inte läsa ') . $relative . t(' ur zip-filen.'));
            }

            // Skriv till temporär fil och byt namn, så att ingen sida läser en halvskriven fil
            $temp = $destination . '.upd' . getmypid();

            if (@file_put_contents($temp, $data) === false || !@rename($temp, $destination)) {
                @unlink($temp);

                if (@file_put_contents($destination, $data) === false) {
                    throw new RuntimeException(t('Kan inte skriva ') . $relative . t('. Kontrollera filrättigheterna.'));
                }
            }

            $count++;
        }

        $zip->close();

        return $count;
    }

    /**
     * SQL-migreringar i zip-filen som ska köras (version > gammal och <= ny).
     *
     * @return array<string, string> version => sökväg i zip-filen
     */
    public static function migrations(string $file, string $prefix, string $old, string $new): array
    {
        $zip = new ZipArchive();
        $zip->open($file);

        $found = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (
                preg_match('~^' . preg_quote($prefix, '~') . 'install/upgrade_(\d+\.\d+)\.sql$~', $name, $m)
                && version_compare($m[1], $old, '>')
                && version_compare($m[1], $new, '<=')
            ) {
                $found[$m[1]] = $name;
            }
        }

        $zip->close();
        uksort($found, 'version_compare');

        return $found;
    }

    public static function readEntry(string $file, string $name): string
    {
        $zip = new ZipArchive();
        $zip->open($file);
        $data = $zip->getFromName($name);
        $zip->close();

        return $data === false ? '' : $data;
    }

    /**
     * Kör en SQL-fil sats för sats. Satser som redan är utförda
     * (tabell/kolumn/index finns redan) hoppas över.
     */
    public static function runSql(string $sql, array &$log): void
    {
        $pdo = DB::pdo();
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);

        // Felkoder som betyder "finns redan" eller "finns inte" och kan ignoreras
        $ignore = [1050, 1060, 1061, 1062, 1068, 1091];

        foreach (preg_split('/;\s*(?:\R|$)/', $sql) as $statement) {
            $statement = trim($statement);

            if ($statement === '') {
                continue;
            }

            try {
                $pdo->exec($statement);
            } catch (PDOException $e) {
                $code = (int) ($e->errorInfo[1] ?? 0);

                if (in_array($code, $ignore, true)) {
                    $log[] = t('  hoppade över (finns redan): ') . mb_substr(preg_replace('/\s+/', ' ', $statement), 0, 70);
                    continue;
                }

                throw $e;
            }
        }
    }

    // ---------------------------------------------------------
    // Underhållsläge
    // ---------------------------------------------------------

    public static function maintenanceFile(): string
    {
        return APP_ROOT . '/storage/maintenance.flag';
    }

    public static function setMaintenance(bool $on): void
    {
        if ($on) {
            @file_put_contents(self::maintenanceFile(), (string) time());
        } else {
            @unlink(self::maintenanceFile());
        }
    }

    // ---------------------------------------------------------
    // Installation
    // ---------------------------------------------------------

    /**
     * Installera en nedladdad/uppladdad release. Returnerar en logg.
     */
    public static function install(string $file): array
    {
        if (self::isContainer()) {
            throw new RuntimeException(t('Uppdatering görs med en ny Docker-image i containerversionen.'));
        }

        @set_time_limit(600);
        ignore_user_abort(true);

        $log  = [];
        $info = self::inspect($file);
        $old  = APP_VERSION;
        $new  = $info['version'];

        if (!version_compare($new, $old, '>')) {
            throw new RuntimeException(t('Versionen i filen ({new}) är inte nyare än den installerade ({old}).', ['new' => $new, 'old' => $old]));
        }

        $backup = Backup::create('fore-' . $new);
        $log[]  = t('Backup skapad: ') . basename($backup);

        $migrations = self::migrations($file, $info['prefix'], $old, $new);

        // Filerna i den nuvarande releasen, för att ta bort sådana som den nya inte har
        $oldFiles = Integrity::manifestFiles();

        self::setMaintenance(true);

        try {
            try {
                $count = self::extract($file, $info['prefix'], APP_ROOT);
                $log[] = t('{count} filer ersatta (config.php och storage/ rördes inte).', ['count' => $count]);

                $removed = Integrity::removeObsolete($oldFiles, Integrity::manifestFiles());

                if ($removed > 0) {
                    $log[] = t('{count} filer som inte finns i den nya versionen togs bort.', ['count' => $removed]);
                }
            } catch (Throwable $e) {
                $log[] = 'FEL: ' . $e->getMessage();
                self::extract($backup, 'helpdesk/', APP_ROOT);
                $log[] = t('Filerna återställdes från backupen.');
                throw new RuntimeException(t('Uppdateringen avbröts. ') . $e->getMessage());
            }

            if (function_exists('opcache_reset')) {
                opcache_reset();
            }

            foreach ($migrations as $version => $entry) {
                $log[] = t('Kör {file}', ['file' => "install/upgrade_{$version}.sql"]);

                try {
                    self::runSql(self::readEntry($file, $entry), $log);
                } catch (Throwable $e) {
                    $log[] = t('FEL i SQL: ') . $e->getMessage();
                    throw new RuntimeException(
                        t('SQL-migreringen misslyckades. Filerna är redan ersatta. Rätta felet och kör filen manuellt, eller återställ backupen.')
                    );
                }
            }

            if (!$migrations) {
                $log[] = t('Inga SQL-migreringar behövdes.');
            }

            DB::setSetting('schema_version', $new);
            $log[] = t('Helpdesk är uppdaterad från {old} till {new}.', ['old' => $old, 'new' => $new]);

            // Kontrollera de nya filerna mot releasens signerade fillista
            try {
                $log[] = t('Kör integritetskontrollen …');
                $log[] = Integrity::summary(Integrity::check($new));
            } catch (Throwable $e) {
                $log[] = t('Integritetskontrollen kunde inte köras') . ': ' . $e->getMessage();
            }
        } finally {
            self::setMaintenance(false);
            @unlink($file);
        }

        return $log;
    }
}
