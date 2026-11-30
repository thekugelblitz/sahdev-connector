<?php
/**
 * Builds the v6 release (scripts/package_release.php, no zip) into a temp folder and checks it:
 * the layout, the Cloud-edition marker, nothing from the repo tooling or secrets, and the engine
 * stubs (same class names, same interface, a clear "activate Sahdev Cloud" error).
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
foreach (['sahdevcloud.php', 'hooks.php', 'ajax.php', 'autoload.php', 'lib/Cloud/CloudMigrator.php', 'lib/Cloud/cloud-edition.json', 'modules/ToolsExecution/ToolsExecutionService.php', 'ui', 'knowledgebase'] as $p) {
    expect(file_exists("{$mod}/{$p}"), "shipped: {$p}");
}
foreach (['saas2', 'scratch', 'mobile', 'mobile_apk', 'design', 'build', 'docs', '.agents', '.github', 'scripts', 'CODEBASE.md'] as $p) {
    expect(!file_exists("{$mod}/{$p}"), "not shipped: {$p}");
}
expect(json_decode(file_get_contents("{$mod}/lib/Cloud/cloud-edition.json"), true)['edition'] === 'cloud', 'edition marker');
expect(!is_file("{$root}/lib/Cloud/cloud-edition.json"), 'the dev tree stays unmarked');
expect(strpos(file_get_contents("{$mod}/lib/OpenRouterAIProvider.php"), 'curl_') === false, 'the OpenRouter engine is not shipped');

// Load the shipped stubs in this process: same names, same interface, clear error.
define('WHMCS', true);
require "{$mod}/lib/AIProviderInterface.php";
foreach (['GoogleAIProvider', 'OpenRouterAIProvider', 'ReplicateAIProvider', 'LMStudioAIProvider'] as $class) {
    require "{$mod}/lib/{$class}.php";
    $fq = "Sahdev\\Lib\\{$class}";
    $p = new $fq('key', 'http://x');
    expect($p instanceof \Sahdev\Lib\AIProviderInterface && $p->getAvailableModels() === [], "{$class}: same interface");
    foreach ([function () use ($p) { $p->generateResponse([], [], 'Professional', ''); }, function () use ($p) { $p->generateChat([], []); }, function () use ($fq) { $fq::getPresetModelList(); }] as $call) {
        $msg = '';
        try { $call(); } catch (\RuntimeException $e) { $msg = $e->getMessage(); }
        expect(strpos($msg, 'activate your license') !== false, "{$class}: local AI calls ask for Sahdev Cloud");
    }
}

// Nothing in the package may point at the production v5 addon (sahdev / tblsahdev_).
foreach (listShipped($mod) as $file) {
    $src = (string) file_get_contents($file);
    expect(!preg_match('/tblsahdev_|\b(module|m)=sahdev(?!\w)|modules\/addons\/sahdev(?!\w)/', $src), 'no production addon reference in ' . substr($file, strlen($mod) + 1));
}
expect(is_file("{$mod}/sahdevcloud.php") && strpos(file_get_contents("{$mod}/sahdevcloud.php"), 'function sahdevcloud_activate()') !== false, 'WHMCS entry file and functions are sahdevcloud_*');
// Clean up the temp build.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
rmdir($out);

echo "PASS: v6 release package ({$summary['files']} files, Cloud edition, engine stubs, no tooling or secrets)\n";

function listShipped($dir) { $o = []; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) if (preg_match('/\.(php|js|css|tpl|html?)$/', $f->getFilename())) $o[] = $f->getPathname(); return $o; }
