<?php
/**
 * Builds the Sahdev Cloud Connector release: the WHMCS addon "sahdevcloud".
 *
 *   php scripts/package_release.php [--out=build/release] [--no-zip]
 *
 * Output: <out>/sahdevcloud-<version>/ with modules/addons/sahdevcloud/ and the Sahdev Chat server module's loader
 * modules/servers/sahdevchat/ (upload into the WHMCS root), and
 * INSTALL.md and RELEASE-NOTES.md, plus sahdevcloud-<version>.zip and release.json (sha256) when ext-zip is loaded.
 *
 * The connector has no local AI engine: prompts, provider routing, AI calls and parsing run on
 * Sahdev Cloud, and the release only packages what is in the repo.
 *
 * Guards (the build fails on any of them): a PHP lint error, a require of a file that is not in the
 * package, a key/secret file, or private-key text in a shipped file.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$root = dirname(__DIR__);
$opts = getopt('', ['out::', 'no-zip']);
$module = 'sahdevcloud';
$edition = 'cloud';
$out = rtrim((string) ($opts['out'] ?? $root . '/build/release'), '/\\');
$zip = !isset($opts['no-zip']) && class_exists('ZipArchive');

preg_match("/'version'\s*=>\s*'([0-9][0-9A-Za-z.\-]*)'/", (string) file_get_contents("{$root}/sahdevcloud.php"), $m);
$version = $m[1] ?? '';
if ($version === '') {
    fail('Could not read the version from sahdevcloud.php.');
}

const INCLUDE_FILES = ['.htaccess', 'sahdevcloud.php', 'hooks.php', 'ajax.php', 'console.php', 'autoload.php', 'embed.js', 'toolsapi-2hs-in-openapi.json', 'whmcs.json', 'logo.png'];
const INCLUDE_DIRS = ['controllers', 'lib', 'modules', 'ui', 'templates', 'cron', 'server-helper'];

const FORBIDDEN_NAMES = '/(\.jks|\.keystore|\.pem|\.p12|google-services\.json|\.env)$/i';

$base = "{$out}/{$module}-{$version}";
$dest = "{$base}/modules/addons/{$module}";
removeTree($base);
mkdir($dest, 0775, true);

foreach (INCLUDE_FILES as $f) {
    copy("{$root}/{$f}", "{$dest}/{$f}");
}
foreach (INCLUDE_DIRS as $d) {
    copyTree("{$root}/{$d}", "{$dest}/{$d}");
}
@mkdir("{$dest}/knowledgebase", 0775); // Cloud mirrors runbooks here
// The Sahdev Chat server module's loader at the WHMCS root (the addon also writes it, for the Update button).
mkdir("{$base}/modules/servers/sahdevchat", 0775, true);
copy("{$root}/modules/servers/sahdevchat/whmcs-loader.php", "{$base}/modules/servers/sahdevchat/sahdevchat.php");
if (is_file("{$root}/docs/V6-RELEASE.md")) {
    copy("{$root}/docs/V6-RELEASE.md", "{$base}/RELEASE-NOTES.md");
}
copy("{$root}/docs/INSTALL.md", "{$base}/INSTALL.md");

$problems = [];
$files = listFiles($dest);
foreach ($files as $file) {
    $rel = substr($file, strlen($dest) + 1);
    if (preg_match(FORBIDDEN_NAMES, $rel)) {
        $problems[] = "secret-like file shipped: {$rel}";
    }
    if (substr($file, -4) !== '.php') {
        continue;
    }
    $src = (string) file_get_contents($file);
    // Key material after the header (a real newline or an escaped "\n"), not a form placeholder.
    if (preg_match('~-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----(\s|\\\\n)+[A-Za-z0-9+/]{40}~', $src)) {
        $problems[] = "private key text in {$rel}";
    }
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $lint, $code);
    if ($code !== 0) {
        $problems[] = "lint: {$rel}: " . implode(' ', $lint);
    }
    $lint = [];
    // require/include of a literal path next to this file: a missing target is a fatal error in WHMCS.
    preg_match_all('/\b(?:require|include)(?:_once)?\s*\(?\s*(__DIR__|dirname\(__DIR__\))\s*\.\s*\'([^\'$]+)\'/', $src, $req, PREG_SET_ORDER);
    foreach ($req as [, $anchor, $path]) {
        $dir = $anchor === '__DIR__' ? dirname($file) : dirname($file, 2);
        if (!file_exists($dir . $path) && strpos($path, 'init.php') === false) {
            $problems[] = "missing require target in {$rel}: {$anchor} . '{$path}'";
        }
    }
}
if ($problems) {
    fail("Release build failed:\n - " . implode("\n - ", array_unique($problems)));
}

$summary = ['version' => $version, 'edition' => $edition, 'files' => count($files), 'path' => $base];
if ($zip) {
    $zipPath = "{$out}/{$module}-{$version}.zip";
    @unlink($zipPath);
    $z = new ZipArchive();
    $z->open($zipPath, ZipArchive::CREATE);
    foreach (listFiles($base) as $file) {
        $z->addFile($file, str_replace('\\', '/', substr($file, strlen($base) + 1)));
    }
    $z->close();
    $summary['zip'] = $zipPath;
    $summary['sha256'] = hash_file('sha256', $zipPath);
    file_put_contents("{$out}/release.json", json_encode([
        'version' => $version, 'edition' => $edition, 'filename' => basename($zipPath),
        'size' => filesize($zipPath), 'sha256' => $summary['sha256'], 'built_at' => gmdate('c'),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

// ---------------------------------------------------------------------------------------------

function copyTree(string $from, string $to): void
{
    if (!is_dir($from)) {
        return;
    }
    @mkdir($to, 0775, true);
    foreach (scandir($from) as $entry) {
        // Repo tooling never ships; .htaccess does (it protects module folders).
        if ($entry === '.' || $entry === '..' || ($entry[0] === '.' && $entry !== '.htaccess')) {
            continue;
        }
        $src = "{$from}/{$entry}";
        is_dir($src) ? copyTree($src, "{$to}/{$entry}") : copy($src, "{$to}/{$entry}");
    }
}

function listFiles(string $dir): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) {
            $out[] = str_replace('\\', '/', $f->getPathname());
        }
    }
    sort($out);

    return $out;
}

function removeTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

function fail(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}
