<?php
// 6.9.70: Cloud can ask WHMCS to pull its settings at once (console action sync_settings),
// and the embed script always revalidates (no-cache + ETag, 304 when unchanged).
require __DIR__ . '/copilot_fixture.php';
require_once dirname(__DIR__) . '/lib/Cloud/CloudSync.php';
require_once dirname(__DIR__) . '/lib/Cloud/ConsoleGateway.php';

use SahdevCloud\Lib\Cloud\ConsoleGateway;

$failures = 0;
function check($ok, $label) {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
    if (!$ok) $failures++;
}

check(in_array('sync_settings', ConsoleGateway::ACTIONS, true), 'sync_settings is a console action');
check(!in_array('sync_settings', ConsoleGateway::SESSION_ACTIONS, true), 'sync_settings needs no chat session');

$m = new ReflectionMethod(ConsoleGateway::class, 'dispatch');
$m->setAccessible(true);
try {
    [$code, $body] = $m->invoke(null, 'sync_settings', [], 1, 'Test');
    check($code === 200 && ($body['status'] ?? '') === 'success' && is_array($body['errors'] ?? null), 'sync_settings answers success with an errors list');
} catch (Throwable $e) {
    check(false, 'sync_settings runs: ' . $e->getMessage());
}

$src = file_get_contents(dirname(__DIR__) . '/hooks.php');
$start = strpos($src, 'function sahdevcloud_serve_embed_js');
$fn = substr($src, $start, strpos($src, '// Context Engine 2:', $start) - $start);
check(strpos($fn, "header('Cache-Control: no-cache');") !== false, 'embed_js sends Cache-Control: no-cache');
check(strpos($fn, 'max-age=60') === false, 'embed_js no longer caches for 60 s');
check(strpos($fn, "header('ETag: ' . \$etag);") !== false && strpos($fn, 'sha1($js)') !== false, 'embed_js sends a strong ETag of the script');
check(strpos($fn, 'HTTP_IF_NONE_MATCH') !== false && strpos($fn, 'http_response_code(304)') !== false, 'embed_js answers 304 when If-None-Match matches');

if ($failures) { echo "\nFAIL: $failures check(s) failed\n"; exit(1); }
echo "\nPASS: instant settings sync\n";
