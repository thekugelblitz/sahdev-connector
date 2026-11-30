<?php
/**
 * The connector must load in the same PHP request as the production sahdev addon: WHMCS includes
 * every active addon's hooks.php, so a shared global function or class name is a fatal redeclare.
 *
 * Loads the production module's hooks.php (SAHDEV_PROD_DIR, default ../sahdev-main-v6) and the
 * connector's hooks.php in one process, in both orders, with WHMCS stubs. Without a production
 * checkout it uses a stand-in that declares the old names recorded in the parity manifest.
 *
 *   php scratch/test_side_by_side.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$root = dirname(__DIR__);

if (($argv[1] ?? '') === '--child') {
    // Child process: WHMCS stubs, then both hooks files in the given order.
    define('WHMCS', true);
    $GLOBALS['hooks'] = [];
    function add_hook($name, $priority, $fn) { $GLOBALS['hooks'][] = $name; }
    foreach (array_slice($argv, 2) as $hooksFile) require $hooksFile;
    $out = ['hooks' => count($GLOBALS['hooks'])];
    $cloud = new ReflectionClass('SahdevCloud\Lib\DisplayText');
    $out['cloud_class'] = str_replace('\\', '/', $cloud->getFileName());
    if (class_exists('Sahdev\Lib\DisplayText')) {
        $out['prod_class'] = str_replace('\\', '/', (new ReflectionClass('Sahdev\Lib\DisplayText'))->getFileName());
    }
    echo json_encode($out);
    exit(0);
}

function expect($cond, $msg) { if (!$cond) { fwrite(STDERR, "FAIL: {$msg}\n"); exit(1); } echo "ok - {$msg}\n"; }

$prodDir = getenv('SAHDEV_PROD_DIR') ?: dirname($root) . '/sahdev-main-v6';
$real = is_file("{$prodDir}/hooks.php") && is_file("{$prodDir}/sahdev.php");
if (!$real) {
    // Stand-in for the production module: every name the connector used to share with it.
    $manifest = json_decode((string) file_get_contents("{$root}/docs/saas/parity-manifest.json"), true);
    $old = [];
    foreach ($manifest['items'] as $entry) {
        if (preg_match('/^function:(\w+)$/', $entry['renamed_from'] ?? '', $m)) $old[] = $m[1];
    }
    expect(count($old) >= 15, 'manifest records the renamed sahdev_* functions');
    $prodDir = sys_get_temp_dir() . '/sahdev_prod_stub_' . bin2hex(random_bytes(4));
    mkdir("{$prodDir}/lib", 0777, true);
    $php = "<?php\n";
    foreach ($old as $fn) $php .= "function {$fn}() {}\n";
    file_put_contents("{$prodDir}/hooks.php", $php . "require_once __DIR__ . '/lib/DisplayText.php';\n");
    file_put_contents("{$prodDir}/lib/DisplayText.php", "<?php\nnamespace Sahdev\\Lib;\nfinal class DisplayText {}\n");
}
echo ($real ? "Production module: {$prodDir}" : 'Production module not found; using a stand-in with the old names') . "\n";

$prodHooks = realpath("{$prodDir}/hooks.php");
$cloudHooks = realpath("{$root}/hooks.php");
foreach (['production first' => [$prodHooks, $cloudHooks], 'connector first' => [$cloudHooks, $prodHooks]] as $label => $order) {
    $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg(__FILE__) . ' --child ' . implode(' ', array_map('escapeshellarg', $order)) . ' 2>&1';
    exec($cmd, $lines, $code);
    $text = implode("\n", $lines);
    $lines = [];
    expect($code === 0 && stripos($text, 'redeclare') === false, "{$label}: both hooks.php load without a fatal error" . ($code === 0 ? '' : "\n{$text}"));
    $out = json_decode((string) substr($text, (int) strrpos($text, '{"hooks"')), true);
    expect(($out['hooks'] ?? 0) > 10, "{$label}: hooks registered");
    expect(strpos($out['cloud_class'] ?? '', str_replace('\\', '/', $root) . '/lib/') === 0, "{$label}: SahdevCloud\\Lib resolves to the connector");
    expect(strpos($out['prod_class'] ?? '', str_replace('\\', '/', realpath($prodDir)) . '/lib/') === 0, "{$label}: Sahdev\\Lib resolves to the production module");
}
echo "PASS: connector loads side by side with the production module\n";
