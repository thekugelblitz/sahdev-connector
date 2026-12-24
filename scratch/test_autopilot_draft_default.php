<?php
/**
 * A lost Draft Mode setting must never turn into public replies:
 *   php scratch/test_autopilot_draft_default.php
 */
define('WHMCS', true);
$root = dirname(__DIR__);
require $root . '/lib/Cloud/CloudLogShipper.php';
$fails = 0;
function check($ok, $msg) { global $fails; echo ($ok ? 'ok   ' : 'FAIL ') . $msg . "\n"; if (!$ok) $fails++; }

// ParallelImport copies only columns that exist at activation, so activation must create every Autopilot column.
$processor = file_get_contents($root . '/lib/AutopilotProcessor.php');
$module = file_get_contents($root . '/sahdevcloud.php');
$activate = substr($module, strpos($module, 'function sahdevcloud_activate'), strpos($module, 'ParallelImport::run()') - strpos($module, 'function sahdevcloud_activate'));
preg_match_all("/'(autopilot_\w+)'\s*=>\s*\['type'/", $processor, $cols);
check(count($cols[1]) >= 18, 'found the processor columns');
$missing = array_filter($cols[1], function ($c) use ($activate) { return !preg_match("/'{$c}'\s*=>\s*\[/", $activate); });
check(!$missing, 'activation creates every Autopilot column before the import: ' . implode(', ', $missing));

// Every place that creates the column, and Cloud's registry, default to draft.
check(preg_match_all("/'autopilot_draft_mode'\s*=>\s*\['boolean', 1\]/", $activate) === 2, 'activation default is draft');
check(preg_match("/'autopilot_draft_mode'\s*=>\s*\['type' => 'boolean', 'default' => 1\]/", $processor) === 1, 'cron default is draft');
$admin = file_get_contents($root . '/controllers/AdminController.php');
check(preg_match("/'autopilot_draft_mode'\s*=>\s*\['boolean', 1\]/", $admin) === 1 && strpos($admin, "if (\$type === 'boolean') \$t->boolean(\$col)->default(1);") !== false, 'admin page defaults are draft');
$registry = json_decode(file_get_contents($root . '/docs/saas/contracts/settings-registry.json'), true)['settings'];
check($registry['autopilot_draft_mode']['default'] === true, 'Cloud registry default is draft');

// The decision itself: absent or null = draft, only an explicit 0 replies. AutoResolve::maySend is the only place that reads it.
require $root . '/lib/AutoResolve.php';
$send = function ($s) { return \SahdevCloud\Lib\AutoResolve::maySend($s, 1); };
check(!$send([]) && !$send(['autopilot_draft_mode' => null]) && !$send(['autopilot_draft_mode' => 1]) && $send(['autopilot_draft_mode' => 0]) && $send(['autopilot_draft_mode' => '0']), 'draft unless explicitly 0');
check(substr_count($processor, 'autopilot_draft_mode') === 1, 'the processor does not decide on Draft Mode by itself');
preg_match_all('/\$isDraftMode = (.+?);/', $processor, $m);
check(count($m[1]) === 3 && count(preg_grep('/AutoResolve::maySend/', $m[1])) === 3, 'every posting path asks maySend');

check(strpos($processor, 'Identity.Profile') === false, 'the admin record is not logged');
$clean = \SahdevCloud\Lib\Cloud\CloudLogShipper::redactText('{"id":1,"password":"p1","passwordhash":"$2y$10$abc","authdata":"a1","firstname":"Ann"}');
check(strpos($clean, 'p1') === false && strpos($clean, '$2y$') === false && strpos($clean, 'a1') === false && strpos($clean, 'Ann') !== false, 'password hashes masked before shipping');

echo $fails ? "FAIL: {$fails} check(s)\n" : "PASS: autopilot draft default\n";
exit($fails ? 1 : 0);
