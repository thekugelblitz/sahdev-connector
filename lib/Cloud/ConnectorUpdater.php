<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * The Update button (Workspace > Sahdev Cloud > Updates).
 *
 * Each license heartbeat tells which connector release Sahdev Cloud holds (latest_connector). This class
 * downloads it from Cloud (license/download), checks it against the manifest signed with the Sahdev release
 * key (sahdev-connector release workflow; Cloud cannot sign), zips the installed folder as a backup and swaps
 * the folders. A failed self-check puts the old folder back. Nothing updates without an admin's click.
 */
class ConnectorUpdater
{
    // Ed25519 public key of the release signing key (scripts/new-release-signing-key.ps1). Tests set SAHDEV_RELEASE_PUBLIC_KEY.
    const RELEASE_KEY = 'PM1kNHVadKvWpPd2IHRKQc7pIqRumZ+NUm9kC/vr9lE=';
    const MODULE = 'sahdevcloud';
    const KEEP_BACKUPS = 2;
    // Sahdev Cloud portal (ConnectorController): the latest release zip, and the page with its install guide.
    const DOWNLOAD_PATH = '/portal/connector/download';
    const GUIDE_PATH = '/portal/connector';
    const CHECK_EVERY_SECONDS = 3600; // cron asks Cloud for the balance and new releases every hour
    const LOW_BALANCE_CHECK_SECONDS = 240; // while the balance banner shows: every cron run (WHMCS runs it every 5 min), so added funds clear it within minutes

    public static function releaseKey(): string
    {
        return defined('SAHDEV_RELEASE_PUBLIC_KEY') ? (string) constant('SAHDEV_RELEASE_PUBLIC_KEY') : self::RELEASE_KEY;
    }

    /** Keeps what a license reply said about the newest releases (LicenseGuard::activate). */
    public static function remember(array $reply): void
    {
        if (!array_key_exists('latest_connector', $reply) && !array_key_exists('latest_app', $reply)) {
            return; // an older Cloud: keep what we had
        }
        try {
            Capsule::table('tblsahdevcli_settings')->update(['cloud_latest_release' => json_encode([
                'connector' => is_array($reply['latest_connector'] ?? null) ? $reply['latest_connector'] : null,
                'app' => is_array($reply['latest_app'] ?? null) ? $reply['latest_app'] : null,
                'checked_at' => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_SLASHES)]);
        } catch (\Throwable $e) {
            error_log('Sahdev Cloud: could not store the release info: ' . $e->getMessage());
        }
    }

    /** @return array{connector: ?array, app: ?array, checked_at: ?string} */
    public static function latest($settings): array
    {
        $data = json_decode((string) ($settings->cloud_latest_release ?? ''), true);

        return [
            'connector' => is_array($data['connector'] ?? null) ? $data['connector'] : null,
            'app' => is_array($data['app'] ?? null) ? $data['app'] : null,
            'checked_at' => isset($data['checked_at']) ? (string) $data['checked_at'] : null,
        ];
    }

    /** The newest staff app Cloud holds, for the Mobile App page and mobile_heartbeat; null when unknown. */
    public static function appUpdate($settings): ?array
    {
        $app = self::latest($settings)['app'];
        $url = (string) ($app['url'] ?? '');
        if (!$app || !preg_match('#^https://#', $url)) {
            return null;
        }

        return [
            'version' => (string) ($app['version'] ?? ''),
            'build' => (int) ($app['build'] ?? 0),
            'published_at' => (string) ($app['published_at'] ?? ''),
            'size' => (int) ($app['size'] ?? 0),
            'url' => $url,
            // The app reads this right before it downloads, so it checks against the newest file, not this copy.
            'info_url' => $url . '/latest.json',
        ];
    }

    /**
     * From cron: one license heartbeat (whose signed reply carries the balance and names the newest releases) when
     * neither the release info nor the license was refreshed in CHECK_EVERY_SECONDS, or in LOW_BALANCE_CHECK_SECONDS
     * while the balance banner shows. Returns whether it asked. Never throws.
     */
    public static function refreshIfDue(CloudClient $client, $settings, ?int $now = null): bool
    {
        $last = max(
            strtotime((string) (self::latest($settings)['checked_at'] ?? '')) ?: 0,
            strtotime((string) ($settings->cloud_last_heartbeat ?? '')) ?: 0
        );
        $balance = CloudBanner::balance($settings);
        $every = $balance !== null && $balance < CloudBanner::LOW_USD ? self::LOW_BALANCE_CHECK_SECONDS : self::CHECK_EVERY_SECONDS;
        if (($now ?? time()) - $last < $every) {
            return false;
        }
        try {
            LicenseGuard::activate($client, 'heartbeat');
        } catch (\Throwable $e) {
            // Offline: the next cron run tries again, as the log shipping in the same run does.
        }

        return true;
    }

    /** @return array{installed: string, latest: ?array, available: bool} */
    public static function check($settings): array
    {
        $installed = LicenseGuard::connectorVersion();
        $latest = self::latest($settings)['connector'];
        // Cloud copies a new release from GitHub every few minutes, so an install updated another way (git pull)
        // can be ahead of it: then this install is the newest version known, never an older "latest".
        if ($latest !== null && $installed !== '' && version_compare($installed, (string) ($latest['version'] ?? '0'), '>')) {
            $latest = ['version' => $installed];
        }

        return [
            'installed' => $installed,
            'latest' => $latest,
            'available' => $latest !== null && version_compare((string) ($latest['version'] ?? '0'), $installed, '>'),
        ];
    }

    /** @return array{ok: bool, message: string} */
    public static function update(CloudClient $client, $settings, ?string $dir = null, ?callable $probe = null): array
    {
        $dir = $dir ?: self::moduleDir();
        $latest = self::latest($settings)['connector'];
        if ($latest === null) {
            return self::result(false, 'Sahdev Cloud has not reported a connector release yet. Press Check for updates.');
        }
        $manifest = LicenseGuard::signedPayload((string) ($latest['signed_manifest'] ?? ''), self::releaseKey());
        if ($manifest === null || !preg_match('/^\d+\.\d+\.\d+$/', (string) ($manifest['version'] ?? '')) || !preg_match('/^[0-9a-f]{64}$/', (string) ($manifest['sha256'] ?? ''))) {
            return self::result(false, 'This release is not signed with the Sahdev release key, so it was not installed. Nothing was changed.');
        }
        $version = (string) $manifest['version'];
        $installed = LicenseGuard::connectorVersion();
        if (!version_compare($version, $installed, '>')) {
            return self::result(false, "Version {$version} is not newer than the installed {$installed}. Nothing was changed.");
        }
        if (version_compare(PHP_VERSION, (string) ($manifest['min_php'] ?? '7.4'), '<')) {
            return self::result(false, "Version {$version} needs PHP " . $manifest['min_php'] . ' or newer; this server runs ' . PHP_VERSION . '.');
        }
        $problem = self::preflight($dir);
        if ($problem !== null) {
            return self::result(false, $problem);
        }

        $resp = $client->post('license/download', [], 180, false);
        $zip = (string) ($resp['raw'] ?? '');
        if ($resp['code'] !== 200 || !hash_equals((string) $manifest['sha256'], hash('sha256', $zip))) {
            $why = $resp['code'] === 200 ? 'the file does not match the signed release' : CloudErrorMapper::message($resp['code'], $resp['json']);

            return self::result(false, "The download from Sahdev Cloud failed: {$why}. Nothing was changed.");
        }

        return self::install($zip, $version, $installed, $dir, $probe);
    }

    /** Puts the newest backup back (same swap and self-check as an update). */
    public static function rollback(?string $dir = null, ?callable $probe = null): array
    {
        $dir = $dir ?: self::moduleDir();
        $backup = self::backups()[0] ?? null;
        if ($backup === null) {
            return self::result(false, 'There is no backup to go back to.');
        }
        $problem = self::preflight($dir);
        if ($problem !== null) {
            return self::result(false, $problem);
        }

        return self::swapIn($backup['path'], '', $backup['version'], $dir, $probe, false);
    }

    /** @return list<array{path: string, version: string, at: int}> newest first */
    public static function backups(): array
    {
        $list = [];
        foreach ((array) glob(self::backupDir() . '/' . self::MODULE . '-*.zip') as $path) {
            if (preg_match('/-(\d+\.\d+\.\d+)-(\d{14})\.zip$/', (string) $path, $m)) {
                $list[] = ['path' => (string) $path, 'version' => $m[1], 'at' => (int) strtotime($m[2])];
            }
        }
        usort($list, function ($a, $b) { return $b['at'] <=> $a['at']; });

        return $list;
    }

    /** The swap itself, public for scratch/test_connector_updater.php. */
    public static function install(string $zipBytes, string $version, string $installed, string $dir, ?callable $probe = null): array
    {
        $tmp = self::backupDir() . '/incoming-' . bin2hex(random_bytes(6)) . '.zip';
        if (file_put_contents($tmp, $zipBytes) === false) {
            return self::result(false, 'Could not write the download to ' . self::backupDir() . '. Nothing was changed.');
        }
        try {
            // The release zip holds modules/addons/sahdevcloud/... plus INSTALL.md and RELEASE-NOTES.md.
            return self::swapIn($tmp, 'modules/addons/' . self::MODULE . '/', $version, $dir, $probe, true, $installed);
        } finally {
            @unlink($tmp);
        }
    }

    private static function swapIn(string $zipPath, string $prefix, string $version, string $dir, ?callable $probe, bool $backupFirst, string $installed = ''): array
    {
        $parent = dirname($dir);
        $stamp = date('YmdHis');
        $new = $parent . '/.' . self::MODULE . '-new-' . $stamp;
        $old = $parent . '/.' . self::MODULE . '-old-' . $stamp;

        $error = self::extract($zipPath, $prefix, $new);
        if ($error === null && !preg_match("/'version'\s*=>\s*'" . preg_quote($version, '/') . "'/", (string) @file_get_contents($new . '/' . self::MODULE . '.php'))) {
            $error = "the package does not hold version {$version}";
        }
        if ($error !== null) {
            self::removeTree($new);

            return self::result(false, "The package could not be unpacked: {$error}. Nothing was changed.");
        }

        $backup = '';
        if ($backupFirst) {
            $backup = self::backupDir() . '/' . self::MODULE . '-' . ($installed !== '' ? $installed : '0.0.0') . '-' . $stamp . '.zip';
            if (!self::zipTree($dir, $backup)) {
                self::removeTree($new);

                return self::result(false, 'Could not make a backup in ' . self::backupDir() . '. Nothing was changed.');
            }
        }

        if (!@rename($dir, $old)) {
            self::removeTree($new);

            return self::result(false, 'Could not move the installed folder aside (file permissions?). Nothing was changed.');
        }
        if (!@rename($new, $dir)) {
            @rename($old, $dir);
            self::removeTree($new);

            return self::result(false, 'Could not move the new folder into place. The installed version was kept.');
        }

        $ok = $probe ? $probe() : self::probe();
        if ($ok === false) {
            if (@rename($dir, $new) && @rename($old, $dir)) {
                self::removeTree($new);

                return self::result(false, "Version {$version} failed its self-check (WHMCS could not load it), so the previous version was put back.");
            }

            // Nothing is deleted here: the previous version stays in its side folder for a move by hand.
            return self::result(false, "Version {$version} failed its self-check (WHMCS could not load it), and the previous version could not be put back (file permissions?). "
                . 'It is kept in the folder ' . basename($old) . ' beside the module folder: rename that folder to ' . self::MODULE . ' by hand.');
        }
        self::removeTree($old);
        self::pruneBackups();

        return self::result(true, ($backupFirst ? "Updated to {$version}." : "Back on {$version}.")
            . ($ok === null ? ' The self-check could not reach this WHMCS over its own URL; open a WHMCS page to confirm.' : '')
            . ($backup !== '' ? ' Backup: ' . basename($backup) . '.' : ''));
    }

    /** null = could not tell (no route to our own URL); false = WHMCS failed to load the module. */
    public static function probe(): ?bool
    {
        $url = rtrim(CloudClient::systemUrl(), '/') . '/modules/addons/' . self::MODULE . '/ajax.php?action=sahdev_update_probe';
        list($code, $body) = CloudClient::curl('GET', $url, ['Accept: application/json'], null, 20);
        if ($code === 0) {
            return null;
        }

        return $code < 500 && stripos($body, 'Fatal error') === false && stripos($body, 'Parse error') === false;
    }

    public static function moduleDir(): string
    {
        // Tests set SAHDEV_UPDATE_MODULE_DIR, as they set SAHDEV_UPDATE_BACKUP_DIR.
        return defined('SAHDEV_UPDATE_MODULE_DIR') ? (string) constant('SAHDEV_UPDATE_MODULE_DIR') : dirname(__DIR__, 2);
    }

    public static function backupDir(): string
    {
        if (defined('SAHDEV_UPDATE_BACKUP_DIR')) {
            return (string) constant('SAHDEV_UPDATE_BACKUP_DIR');
        }
        // WHMCS attachments: already private to WHMCS and usually outside the web root.
        $base = (string) ($GLOBALS['attachments_dir'] ?? '');
        if ($base === '' || !is_dir($base) || !is_writable($base)) {
            $base = sys_get_temp_dir();
        }

        return rtrim($base, '/\\') . '/sahdevcloud-backups';
    }

    /** Why this server cannot install updates itself, so they must be uploaded by hand; null when it can. Changes nothing. */
    public static function byHand(?string $dir = null): ?string
    {
        $dir = $dir ?: self::moduleDir();
        if (!class_exists('ZipArchive')) {
            return 'This server has no PHP zip extension, so updates must be uploaded by hand.';
        }
        if (!Signature::available()) {
            return 'This server cannot check the release signature (no PHP sodium extension, and PHP is 32-bit), so updates must be uploaded by hand.';
        }
        if (!is_dir($dir) || !is_writable($dir) || !is_writable(dirname($dir))) {
            return 'PHP cannot write to ' . dirname($dir) . ', so updates must be uploaded by hand.';
        }

        return null;
    }

    private static function preflight(string $dir): ?string
    {
        $problem = self::byHand($dir);
        if ($problem !== null) {
            return $problem;
        }
        $backups = self::backupDir();
        if (!is_dir($backups)) {
            @mkdir($backups, 0700, true);
        }
        if (!is_dir($backups) || !is_writable($backups)) {
            return 'PHP cannot write the backup folder ' . $backups . '.';
        }

        return null;
    }

    /** Extracts the entries under $prefix into $to. Refuses absolute paths and "..". */
    private static function extract(string $zipPath, string $prefix, string $to): ?string
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return 'not a zip file';
        }
        $count = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if ($prefix !== '' && strpos($name, $prefix) !== 0) {
                continue;
            }
            $rel = substr($name, strlen($prefix));
            if ($rel === '' || substr($rel, -1) === '/') {
                continue;
            }
            if ($rel[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $rel) || strpos($rel, ':') !== false) {
                $zip->close();

                return 'unsafe path ' . $rel;
            }
            $target = $to . '/' . $rel;
            if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true)) {
                $zip->close();

                return 'could not create ' . dirname($rel);
            }
            if (file_put_contents($target, $zip->getFromIndex($i)) === false) {
                $zip->close();

                return 'could not write ' . $rel;
            }
            $count++;
        }
        $zip->close();

        return $count > 0 ? null : 'it holds no connector files';
    }

    /** Zips $dir (without .git) to $to, paths relative to $dir. */
    private static function zipTree(string $dir, string $to): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($to, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return false;
        }
        $base = strlen(rtrim($dir, '/\\')) + 1;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), $base));
            if ($file->isFile() && strpos($rel, '.git/') !== 0) {
                $zip->addFile($file->getPathname(), $rel);
            }
        }

        return $zip->close() && is_file($to);
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }

    private static function pruneBackups(): void
    {
        foreach (array_slice(self::backups(), self::KEEP_BACKUPS) as $b) {
            @unlink($b['path']);
        }
    }

    private static function result(bool $ok, string $message): array
    {
        return ['ok' => $ok, 'message' => $message];
    }
}
