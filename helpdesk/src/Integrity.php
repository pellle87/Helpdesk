<?php
/**
 * Integritetskontroll av programfilerna (som Nextclouds "code integrity check").
 *
 * Varje release har integrity.json med SHA-256 för alla programfiler, signerad med
 * Ed25519 och ML-DSA-65 (integrity.json.sig). Kontrollen pekar ut filer som ändrats,
 * saknas eller inte hör till releasen (extra filer).
 *
 * Det här är en varningslampa, inte ett skydd: kontrollen körs av samma PHP-kod som
 * den kontrollerar, så den stoppar inte någon som redan kan skriva i programmappen.
 * Den upptäcker däremot ändringar, misslyckade uppdateringar och kvarglömda filer.
 */

class Integrity
{
    public const MANIFEST  = APP_ROOT . '/integrity.json';
    public const SIGNATURE = APP_ROOT . '/integrity.json.sig';

    /** Högst så många filnamn sparas per lista */
    private const MAX_LIST = 200;

    /** Kör kontrollen automatiskt en gång per dygn */
    private const INTERVAL = 86400;

    /**
     * Ska filen eller mappen ingå i kontrollen? Samma regler som tools/make-integrity.mjs.
     */
    private static function skip(string $relative): bool
    {
        return $relative === 'config.php'
            || $relative === 'integrity.json'
            || $relative === 'integrity.json.sig'
            || $relative === 'storage'
            || str_starts_with($relative, 'storage/')
            || str_ends_with($relative, '.log')
            || in_array('.git', explode('/', $relative), true);
    }

    /**
     * Kör kontrollen och spara resultatet.
     *
     * Status:
     *  ok            alla filer stämmer
     *  problems      ändrade, saknade eller extra filer
     *  invalid       manifestet saknar giltig signatur eller gäller en annan version
     *  no_manifest   installationen har inget manifest (t.ex. en git-klon)
     *
     * @param string $version Versionen som ska vara installerad (APP_VERSION, eller den nya vid uppdatering)
     */
    public static function check(string $version = APP_VERSION): array
    {
        $result = [
            'status'     => 'ok',
            'version'    => $version,
            'checked_at' => date('Y-m-d H:i:s'),
            'files'      => 0,
            'signature'  => [],
            'error'      => '',
            'modified'   => [],
            'missing'    => [],
            'extra'      => [],
        ];

        try {
            $manifest = self::loadManifest($version, $result['signature']);
        } catch (IntegrityMissing $e) {
            $result['status'] = 'no_manifest';
            $result['error']  = $e->getMessage();

            return self::save($result);
        } catch (RuntimeException $e) {
            $result['status'] = 'invalid';
            $result['error']  = $e->getMessage();

            return self::save($result);
        }

        $expected        = $manifest['files'];
        $result['files'] = count($expected);
        $found           = [];

        foreach (self::walk(APP_ROOT, '') as $relative => $path) {
            $found[$relative] = true;

            if (!isset($expected[$relative])) {
                $result['extra'][] = $relative;
                continue;
            }

            $hash = @hash_file('sha256', $path);

            if ($hash === false || !hash_equals((string) $expected[$relative], $hash)) {
                $result['modified'][] = $relative;
            }
        }

        foreach (array_keys($expected) as $relative) {
            if (!isset($found[$relative])) {
                $result['missing'][] = (string) $relative;
            }
        }

        if ($result['modified'] || $result['missing'] || $result['extra']) {
            $result['status'] = 'problems';
        }

        return self::save($result);
    }

    /**
     * Läs integrity.json och kontrollera signaturen.
     *
     * @throws IntegrityMissing om manifestet saknas
     * @throws RuntimeException om det är ogiltigt
     */
    private static function loadManifest(string $version, array &$signatureInfo): array
    {
        if (!is_file(self::MANIFEST)) {
            throw new IntegrityMissing(t('integrity.json saknas. Det finns bara i installationer från en release (zip eller Docker-image), inte i en git-klon.'));
        }

        $json = (string) file_get_contents(self::MANIFEST);
        $sig  = json_decode((string) @file_get_contents(self::SIGNATURE), true);

        if (!is_array($sig) || ($sig['format'] ?? '') !== 'helpdesk-integrity-sig/1') {
            throw new RuntimeException(t('integrity.json.sig saknas eller är ogiltig.'));
        }

        $sha256 = hash('sha256', $json);

        if (!hash_equals((string) ($sig['sha256'] ?? ''), $sha256)) {
            throw new RuntimeException(t('integrity.json har ändrats efter att den signerades.'));
        }

        $manifest = json_decode($json, true);

        if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'helpdesk-integrity/1' || !is_array($manifest['files'] ?? null)) {
            throw new RuntimeException(t('integrity.json är ogiltig.'));
        }

        $manifestVersion = (string) ($manifest['version'] ?? '');

        $signatureInfo = ReleaseSignature::verifyMessage(
            'helpdesk-integrity:v1:' . $manifestVersion . ':' . $sha256,
            (string) ($sig['ed25519'] ?? ''),
            (string) ($sig['mldsa65'] ?? '')
        );

        if ($manifestVersion !== $version) {
            throw new RuntimeException(t('integrity.json gäller version {manifest}, men version {version} är installerad.', [
                'manifest' => $manifestVersion,
                'version'  => $version,
            ]));
        }

        return $manifest;
    }

    /**
     * Filnamnen i integrity.json (utan signaturkontroll), eller [] om filen saknas.
     * Används av uppdateringen för att ta bort filer som inte finns i den nya releasen.
     */
    public static function manifestFiles(): array
    {
        $manifest = json_decode((string) @file_get_contents(self::MANIFEST), true);

        if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
            return [];
        }

        return array_map('strval', array_keys($manifest['files']));
    }

    /**
     * Ta bort programfiler som fanns i förra releasen men inte i den nya.
     * Bara säkra relativa sökvägar i programmappen, aldrig config.php eller storage/.
     *
     * @return int Antal borttagna filer
     */
    public static function removeObsolete(array $oldFiles, array $newFiles): int
    {
        if (!$oldFiles || !$newFiles) {
            return 0;
        }

        $keep    = array_flip($newFiles);
        $removed = 0;

        foreach ($oldFiles as $relative) {
            if (isset($keep[$relative]) || self::skip($relative)) {
                continue;
            }

            if ($relative === '' || $relative[0] === '/' || str_contains($relative, '\\')
                || in_array('..', explode('/', $relative), true) || str_contains($relative, "\0")) {
                continue;
            }

            $path = APP_ROOT . '/' . $relative;

            if (is_file($path) && !is_link($path) && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Alla filer under programmappen som ingår i kontrollen: relativ sökväg => full sökväg.
     */
    private static function walk(string $dir, string $prefix): Generator
    {
        $entries = @scandir($dir);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $relative = $prefix === '' ? $name : $prefix . '/' . $name;

            if (self::skip($relative)) {
                continue;
            }

            $path = $dir . '/' . $name;

            // Följ inte symboliska länkar till mappar (t.ex. storage i containern)
            if (is_dir($path) && !is_link($path)) {
                yield from self::walk($path, $relative);
            } elseif (is_file($path) || is_link($path)) {
                yield $relative => $path;
            }
        }
    }

    private static function save(array $result): array
    {
        foreach (['modified', 'missing', 'extra'] as $list) {
            sort($result[$list]);
            $result[$list . '_count'] = count($result[$list]);
            $result[$list]            = array_slice($result[$list], 0, self::MAX_LIST);
        }

        DB::setSetting('integrity_result', json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $result;
    }

    /**
     * Senaste resultatet, eller null om kontrollen aldrig körts.
     */
    public static function last(): ?array
    {
        $result = json_decode((string) DB::getSetting('integrity_result'), true);

        return is_array($result) ? $result : null;
    }

    /**
     * Ska administratörerna varnas (ändrade, saknade eller extra filer, eller ogiltigt manifest)?
     */
    public static function hasWarning(): bool
    {
        $last = self::last();

        return $last !== null && in_array($last['status'] ?? '', ['problems', 'invalid'], true);
    }

    /**
     * Bakgrundsjobbet: kör kontrollen en gång per dygn och mejla administratörerna
     * när resultatet blir sämre eller ändras (inte varje dag för samma fynd).
     */
    public static function runScheduled(int $now): ?string
    {
        if ($now - (int) DB::getSetting('integrity_checked_at') < self::INTERVAL) {
            return null;
        }

        DB::setSetting('integrity_checked_at', (string) $now);

        $result = self::check();

        if (!in_array($result['status'], ['problems', 'invalid'], true)) {
            DB::setSetting('integrity_notified', null);

            return $result['status'] === 'ok'
                ? t('Integritetskontroll: {count} filer stämmer.', ['count' => $result['files']])
                : null;
        }

        $fingerprint = hash('sha256', json_encode([
            $result['status'],
            $result['error'],
            $result['modified'],
            $result['missing'],
            $result['extra'],
        ]));

        if (DB::getSetting('integrity_notified') !== $fingerprint) {
            self::notifyAdmins($result);
            DB::setSetting('integrity_notified', $fingerprint);
        }

        return self::summary($result);
    }

    /**
     * En rad som sammanfattar resultatet.
     */
    public static function summary(array $result): string
    {
        return match ($result['status']) {
            'ok'          => t('Alla {count} programfiler stämmer med den signerade listan.', ['count' => $result['files']]),
            'no_manifest' => t('Ingen signerad fillista (integrity.json) finns.'),
            'invalid'     => t('Fillistan kunde inte kontrolleras: {error}', ['error' => $result['error']]),
            default       => t('Integritetskontroll: {modified} ändrade, {missing} saknade och {extra} extra filer.', [
                'modified' => $result['modified_count'] ?? count($result['modified']),
                'missing'  => $result['missing_count'] ?? count($result['missing']),
                'extra'    => $result['extra_count'] ?? count($result['extra']),
            ]),
        };
    }

    private static function notifyAdmins(array $result): void
    {
        $link  = url('admin/update.php') . '#integrity';
        $lists = '';

        $titles = [
            'modified' => t('Ändrade filer'),
            'missing'  => t('Saknade filer'),
            'extra'    => t('Extra filer'),
        ];

        foreach ($titles as $key => $title) {
            if (!$result[$key]) {
                continue;
            }

            $items = array_map(fn ($file) => '<li><code>' . h($file) . '</code></li>', array_slice($result[$key], 0, 30));
            $more  = ($result[$key . '_count'] ?? 0) > 30 ? '<li>…</li>' : '';
            $lists .= '<p><strong>' . h($title) . '</strong></p><ul>' . implode('', $items) . $more . '</ul>';
        }

        $html = '<p>' . h(self::summary($result)) . '</p>'
            . $lists
            . '<p>' . h(t('Om du inte själv har ändrat filerna kan någon ha fått skrivåtkomst till servern. Kontrollera filerna, eller installera om releasen.')) . '</p>'
            . '<p><a href="' . h($link) . '">' . h(t('Öppna integritetskontrollen')) . '</a></p>';

        foreach (DB::all("SELECT * FROM users WHERE role = 'admin' AND is_active = 1") as $admin) {
            Mailer::queue($admin['email'], $admin['name'], t('Helpdesk: integritetskontrollen hittade avvikelser'), $html);
        }
    }
}

/**
 * Installationen har inget manifest (inte ett fel, bara inget att kontrollera mot).
 */
class IntegrityMissing extends RuntimeException
{
}
