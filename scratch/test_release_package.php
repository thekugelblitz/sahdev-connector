<?php
/**
 * Builds the connector release (scripts/package_release.php, no zip) into a temp folder and checks
 * it: the layout, nothing from the repo tooling or secrets, no local AI engine, and no reference to
 * the production v5 addon.
 *
 *   php scratch/test_release_package.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
function expect($cond, $msg) { if (!$cond) { fwrite(STDERR, "FAIL: {$msg}\n"); exit(1); } }

$root = dirname(__DIR__);
$out = sys_get_temp_dir() . '/sahdev_release_' . bin2hex(random_bytes(4));
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$root}/scripts/package_release.php") . ' --no-zip --out=' . escapeshellarg($out) . ' 2>&1', $lines, $code);
expect($code === 0, "the build passes its own guards:\n" . implode("\n", $lines));
$summary = json_decode(implode("\n", $lines), true);
preg_match("/'version'\s*=>\s*'([^']+)'/", file_get_contents("{$root}/sahdevcloud.php"), $m);
expect(($summary['version'] ?? '') === $m[1] && $summary['edition'] === 'cloud', 'summary names the sahdevcloud.php version');

$mod = "{$summary['path']}/modules/addons/sahdevcloud";
expect(is_file("{$summary['path']}/INSTALL.md"), 'shipped: INSTALL.md');
// Sahdev Chat server module: the code inside the addon, its loader where WHMCS looks for server modules.
expect(is_file("{$mod}/modules/servers/sahdevchat/sahdevchat.php"), 'shipped: the Sahdev Chat server module inside the addon');
expect((string) @file_get_contents("{$summary['path']}/modules/servers/sahdevchat/sahdevchat.php") === (string) file_get_contents("{$root}/modules/servers/sahdevchat/whmcs-loader.php"), 'shipped: the Sahdev Chat loader at modules/servers/sahdevchat');
foreach (['sahdevcloud.php', 'hooks.php', 'ajax.php', 'console.php', 'autoload.php', 'lib/Cloud/CloudMigrator.php', 'lib/Cloud/ParallelImport.php', 'modules/ToolsExecution/ToolsExecutionService.php', 'ui', 'knowledgebase'] as $p) {
    expect(file_exists("{$mod}/{$p}"), "shipped: {$p}");
}
foreach (['saas2', 'scratch', 'mobile', 'mobile_apk', 'design', 'build', 'docs', '.agents', '.github', 'scripts', 'CODEBASE.md'] as $p) {
    expect(!file_exists("{$mod}/{$p}"), "not shipped: {$p}");
}
// A git checkout on a live site holds these folders too: each must refuse web requests.
foreach (['scratch', 'mobile', 'docs', '.agents', '.github', 'scripts'] as $p) {
    expect(!is_dir("{$root}/{$p}") || strpos((string) @file_get_contents("{$root}/{$p}/.htaccess"), 'Require all denied') !== false, "web access blocked: {$p}");
}
// Top-level developer and metadata files (CODEBASE.md, whmcs.json, ...): the root .htaccess refuses them,
// in a checkout and in the zip, and never a type the browser loads (ui/, embed.js, logo.png, ajax.php).
$rootRules = (string) @file_get_contents("{$root}/.htaccess");
expect(is_file("{$mod}/.htaccess") && (string) file_get_contents("{$mod}/.htaccess") === $rootRules, 'shipped: the root .htaccess');
// 6.9.39: the root helper ships for the owner to copy to a cPanel server; the web never serves it.
foreach (['Helper', 'Helper.conf', 'SahdevHelper.pm', 'install.sh', 'uninstall.sh'] as $f) {
    expect(is_file("{$mod}/server-helper/{$f}") && strpos((string) file_get_contents("{$mod}/server-helper/{$f}"), "\r") === false, "shipped with Linux line ends: server-helper/{$f}");
}
expect(strpos((string) @file_get_contents("{$mod}/server-helper/.htaccess"), 'Require all denied') !== false, 'web access blocked: server-helper');
// 6.9.43: scripts/sign_helper.php signs one version for all three parts; a server takes only a newer one.
$hv = static function (string $file, string $pattern): string { return preg_match($pattern, (string) @file_get_contents($file), $v) ? $v[1] : ''; };
$helperVersion = $hv("{$root}/server-helper/Helper", "/^our \\\$VERSION = '([0-9.]+)';/m");
expect($helperVersion !== '' && $helperVersion === $hv("{$root}/server-helper/SahdevHelper.pm", "/^our \\\$VERSION = '([0-9.]+)';/m")
    && $helperVersion === $hv("{$root}/lib/AccountHelper.php", "/const VERSION = '([0-9.]+)';/"), 'the root helper has one version: Helper, SahdevHelper.pm and AccountHelper::VERSION');
expect(strpos((string) file_get_contents("{$root}/server-helper/Helper"), "our \$RELEASE_KEY = '" . (preg_match("/const RELEASE_KEY = '([^']*)'/", (string) file_get_contents("{$root}/lib/Cloud/ConnectorUpdater.php"), $rk) ? $rk[1] : 'x') . "';") !== false,
    'the root helper trusts the release key the Update button trusts');
expect(preg_match('/<FilesMatch "([^"]+)">/', $rootRules, $fm) === 1 && strpos($rootRules, 'Require all denied') !== false, 'root .htaccess denies by file type');
foreach (['CODEBASE.md', 'README.md', 'whmcs.json', 'toolsapi-2hs-in-openapi.json', 'cron/README.md', 'templates/x.tpl', 'docs/a.YML'] as $f) {
    expect(preg_match('~' . $fm[1] . '~', basename($f)) === 1, "web access blocked: {$f}");
}
foreach (['ajax.php', 'console.php', 'embed.js', 'logo.png', 'ui/help.js', 'ui/admin.css', 'ui/fonts/inter.woff2', 'ui/brand.svg'] as $f) {
    expect(preg_match('~' . $fm[1] . '~', basename($f)) === 0, "still served: {$f}");
}

// No local AI engine ships: no provider classes, and no code that calls an AI vendor directly.
foreach (['AIProviderInterface', 'GoogleAIProvider', 'OpenRouterAIProvider', 'ReplicateAIProvider', 'LMStudioAIProvider'] as $class) {
    expect(!file_exists("{$mod}/lib/{$class}.php"), "not shipped: lib/{$class}.php");
}
$shipped = listShipped($mod);
foreach ($shipped as $file) {
    $src = (string) file_get_contents($file);
    // AdminController only pre-fills the OpenRouter URL in the provider form (a value Cloud uses).
    expect(strpos($file, 'AdminController.php') !== false || !preg_match('~generativelanguage\.googleapis|openrouter\.ai/api|api\.replicate\.com~', $src), 'no direct AI vendor call in ' . substr($file, strlen($mod) + 1));
    // Nothing may point at the production v5 addon (sahdev / tblsahdev_).
    expect(!preg_match('/tblsahdev_|\b(module|m)=sahdev(?!\w)|modules\/addons\/sahdev(?!\w)/', $src), 'no production addon reference in ' . substr($file, strlen($mod) + 1));
}
expect(strpos(file_get_contents("{$mod}/sahdevcloud.php"), 'function sahdevcloud_activate()') !== false, 'WHMCS entry file and functions are sahdevcloud_*');

// Clean up the temp build.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
rmdir($out);

echo "PASS: connector release package ({$summary['files']} files, sahdevcloud addon, no local AI engine, no tooling or secrets)\n";

function listShipped($dir) { $o = []; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) if (preg_match('/\.(php|js|css|tpl|html?)$/', $f->getFilename())) $o[] = $f->getPathname(); return $o; }
