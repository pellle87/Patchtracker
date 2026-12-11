<?php
declare(strict_types=1);

/**
 * In-app update from GitHub releases (PatchTracker_<version>.zip).
 * Every release is signed; see ReleaseSignature.
 */
final class Updater
{
    private const CACHE_TTL = 21600;

    private static function cacheFile(): string
    {
        return DATA_DIR . '/update_cache.json';
    }

    public static function cached(): ?array
    {
        $f = self::cacheFile();
        if (!is_file($f)) {
            return null;
        }
        $d = json_decode((string) file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }

    public static function updateAvailable(): bool
    {
        $c = self::cached();
        return $c !== null && !empty($c['version']) && version_compare($c['version'], APP_VERSION, '>');
    }

    public static function refreshIfStale(): void
    {
        if (Settings::get('update_check', '1') !== '1') {
            return;
        }
        $c = self::cached();
        if ($c !== null && time() - (int) ($c['checked'] ?? 0) < self::CACHE_TTL) {
            return;
        }
        try {
            self::check(4);
        } catch (Throwable $e) {
            // Retry later; store the failure time so we don't hammer GitHub.
            @file_put_contents(self::cacheFile(), json_encode(['checked' => time(), 'version' => $c['version'] ?? null]));
        }
    }

    public static function check(int $timeout = 10): array
    {
        $rel = self::httpJson('https://api.github.com/repos/' . APP_REPO . '/releases/latest', $timeout);
        $version = ltrim((string) ($rel['tag_name'] ?? ''), 'vV');
        if ($version === '' || !preg_match('/^\d+\.\d+(\.\d+)?$/', $version)) {
            throw new RuntimeException('No valid release found');
        }
        $assets = [];
        foreach ($rel['assets'] ?? [] as $a) {
            $assets[(string) $a['name']] = (string) $a['browser_download_url'];
        }
        $data = [
            'checked' => time(),
            'version' => $version,
            'notes' => mb_substr((string) ($rel['body'] ?? ''), 0, 20000),
            'url' => (string) ($rel['html_url'] ?? ''),
            'published' => (string) ($rel['published_at'] ?? ''),
            'assets' => $assets,
        ];
        if (!is_dir(DATA_DIR)) {
            @mkdir(DATA_DIR, 0750, true);
        }
        file_put_contents(self::cacheFile(), json_encode($data));
        return $data;
    }

    public static function canSelfUpdate(): array
    {
        $problems = [];
        if (IS_DOCKER) {
            $problems[] = t('Docker-installation: uppdatera genom att hämta den nya imagen.');
            return $problems;
        }
        if (!class_exists('ZipArchive')) {
            $problems[] = t('PHP-tillägget zip saknas.');
        }
        if (!ReleaseSignature::keysPresent()) {
            $problems[] = t('De publika signeringsnycklarna saknas i config/keys/.');
        }
        foreach (['', '/src', '/public', '/sql', '/lang'] as $dir) {
            if (!is_writable(APP_ROOT . $dir)) {
                $problems[] = t('Webbservern kan inte skriva till {dir}', ['dir' => basename(APP_ROOT) . $dir]);
            }
        }
        return $problems;
    }

    /** Downloads, verifies and installs a release. Returns a log of what happened. */
    public static function apply(): array
    {
        $log = [];
        if ($problems = self::canSelfUpdate()) {
            throw new RuntimeException(implode(' ', $problems));
        }
        $rel = self::check();
        $ver = $rel['version'];
        if (!version_compare($ver, APP_VERSION, '>')) {
            throw new RuntimeException(t('Ingen nyare version finns.'));
        }
        $zipName = 'PatchTracker_' . $ver . '.zip';
        foreach ([$zipName, $zipName . '.sig'] as $needed) {
            if (empty($rel['assets'][$needed])) {
                throw new RuntimeException(t('Releasen saknar filen {f}', ['f' => $needed]));
            }
        }

        $work = DATA_DIR . '/update';
        self::rrmdir($work);
        mkdir($work, 0750, true);
        $zip = $work . '/' . $zipName;
        self::download($rel['assets'][$zipName], $zip);
        self::download($rel['assets'][$zipName . '.sig'], $zip . '.sig');
        $log[] = t('Hämtade {f}', ['f' => $zipName]);

        foreach (ReleaseSignature::verify($zip, $zipName, (string) file_get_contents($zip . '.sig')) as $line) {
            $log[] = $line;
        }

        // Extract safely
        $za = new ZipArchive();
        if ($za->open($zip) !== true) {
            throw new RuntimeException('Cannot open zip');
        }
        for ($i = 0; $i < $za->numFiles; $i++) {
            $name = (string) $za->getNameIndex($i);
            if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\')
                || !str_starts_with($name, 'patchtracker/')) {
                $za->close();
                throw new RuntimeException('Unsafe path in zip: ' . $name);
            }
        }
        $extract = $work . '/x';
        $za->extractTo($extract);
        $za->close();
        $src = $extract . '/patchtracker';
        $newVer = trim((string) @file_get_contents($src . '/VERSION'));
        if ($newVer !== $ver) {
            throw new RuntimeException('Version mismatch in package');
        }

        // Backup current code
        $backupDir = DATA_DIR . '/backups';
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0750, true);
        }
        $backup = $backupDir . '/patchtracker-' . APP_VERSION . '-' . date('Ymd-His') . '.zip';
        self::zipDir(APP_ROOT, $backup, ['data', 'config/config.php', '.git']);
        $log[] = t('Säkerhetskopia: {f}', ['f' => basename($backup)]);

        // Copy new files, keep config and data
        self::copyTree($src, APP_ROOT, ['data', 'config/config.php']);
        self::rrmdir($work);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        audit('update', APP_VERSION . ' -> ' . $ver);
        $log[] = t('Uppdaterad till {v}. Databasen migreras vid nästa sidladdning.', ['v' => $ver]);
        return $log;
    }

    private static function httpJson(string $url, int $timeout): array
    {
        $body = self::http($url, $timeout, ['Accept: application/vnd.github+json']);
        $d = json_decode($body, true);
        if (!is_array($d)) {
            throw new RuntimeException('Invalid response from GitHub');
        }
        return $d;
    }

    private static function http(string $url, int $timeout, array $headers = [], ?string $saveTo = null): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (!in_array($host, ['api.github.com', 'github.com'], true)) {
            throw new RuntimeException('Unexpected download host');
        }
        $ch = curl_init($url);
        $fh = null;
        $opts = [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => APP_NAME . '/' . APP_VERSION,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FAILONERROR => true,
        ];
        if ($saveTo) {
            $fh = fopen($saveTo, 'wb');
            $opts[CURLOPT_FILE] = $fh;
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($fh) {
            fclose($fh);
        }
        if ($res === false) {
            throw new RuntimeException('Download failed: ' . $err);
        }
        return $saveTo ? '' : (string) $res;
    }

    private static function download(string $url, string $to): void
    {
        self::http($url, 120, [], $to);
        if (filesize($to) > 50 * 1024 * 1024) {
            throw new RuntimeException('Download too large');
        }
    }

    private static function copyTree(string $src, string $dst, array $skip): void
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($src) + 1);
            $rel = str_replace('\\', '/', $rel);
            foreach ($skip as $s) {
                if ($rel === $s || str_starts_with($rel, $s . '/')) {
                    continue 2;
                }
            }
            $target = $dst . '/' . $rel;
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0755, true);
                }
            } elseif (!copy($item->getPathname(), $target)) {
                throw new RuntimeException('Cannot write ' . $rel);
            }
        }
    }

    private static function zipDir(string $dir, string $zipFile, array $skip): void
    {
        $za = new ZipArchive();
        if ($za->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
            foreach ($skip as $s) {
                if ($rel === $s || str_starts_with($rel, $s . '/')) {
                    continue 2;
                }
            }
            $za->addFile($f->getPathname(), 'patchtracker/' . $rel);
        }
        $za->close();
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
