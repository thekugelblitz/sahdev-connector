<?php
/**
 * ParallelImport against a real MySQL (copy-on-activate of the side-by-side Cloud connector).
 * Needs a MySQL server and illuminate/database (from Sahdev Cloud's vendor/, or set SAHDEV_VENDOR):
 *
 *   SAHDEV_TEST_DSN="mysql:host=127.0.0.1;user=root" php scratch/test_parallel_import.php
 *
 * Skips (exit 0) when either is missing, so CI without MySQL stays green.
 */
$vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
$dsn = getenv('SAHDEV_TEST_DSN') ?: 'mysql:host=127.0.0.1;user=root';
if (!is_file($vendor)) { echo "SKIP: no illuminate/database at {$vendor}\n"; exit(0); }
require $vendor;
parse_str(str_replace(';', '&', substr($dsn, 6)), $cfg);
try {
    $pdo = new PDO("mysql:host={$cfg['host']}", $cfg['user'] ?? 'root', $cfg['password'] ?? '');
} catch (Throwable $e) { echo "SKIP: no MySQL ({$e->getMessage()})\n"; exit(0); }
$db = 'sahdev_parallel_test';
$pdo->exec("DROP DATABASE IF EXISTS {$db}; CREATE DATABASE {$db}");

define('WHMCS', true);
$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver' => 'mysql', 'host' => $cfg['host'], 'database' => $db, 'username' => $cfg['user'] ?? 'root', 'password' => $cfg['password'] ?? '']);
$capsule->setAsGlobal();
class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
// WHMCS stand-ins: the config store and activity log.
eval('namespace WHMCS\Config; class Setting { static $v = []; static function getValue($k) { return self::$v[$k] ?? null; } static function setValue($k, $x) { self::$v[$k] = $x; } }');
$logged = [];
function logActivity($m) { global $logged; $logged[] = $m; }

// The parallel build rewrites the class's PREFIX; do the same to a temp copy.
$src = str_replace("const PREFIX = 'tblsahdevcli_';", "const PREFIX = 'tblsahdevcli_';", file_get_contents(dirname(__DIR__) . '/lib/Cloud/ParallelImport.php'));
$tmp = tempnam(sys_get_temp_dir(), 'pi') . '.php';
file_put_contents($tmp, $src);
require $tmp;

$fails = 0;
function check($ok, $msg) { global $fails; echo ($ok ? 'ok   ' : 'FAIL ') . $msg . "\n"; if (!$ok) $fails++; }
$S = $capsule->schema();
// Production tables with data.
$S->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); $t->string('tone_default'); $t->string('processing_mode')->default('local'); $t->string('cloud_instance_id')->nullable(); });
$S->create('tblsahdevcli_intents', function ($t) { $t->increments('id'); $t->string('intent_key'); $t->string('old_only')->nullable(); });
$S->create('tblsahdevcli_chat_messages', function ($t) { $t->increments('id'); $t->text('body'); });
Capsule()->table('tblsahdevcli_settings')->insert(['id' => 1, 'tone_default' => 'Friendly', 'processing_mode' => 'cloud', 'cloud_instance_id' => 'prod-inst']);
Capsule()->table('tblsahdevcli_intents')->insert([['id' => 7, 'intent_key' => 'REFUND', 'old_only' => 'x'], ['id' => 9, 'intent_key' => 'VIP', 'old_only' => null]]);
Capsule()->table('tblsahdevcli_chat_messages')->insert([['id' => 1, 'body' => 'hello'], ['id' => 2, 'body' => 'world']]);
// New tables as activation leaves them: created and seeded with defaults. One table has no production twin.
$S->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); $t->string('tone_default'); $t->string('processing_mode')->default('local'); $t->string('cloud_instance_id')->nullable(); });
$S->create('tblsahdevcli_intents', function ($t) { $t->increments('id'); $t->string('intent_key'); $t->string('new_col')->default('d'); });
$S->create('tblsahdevcli_chat_messages', function ($t) { $t->increments('id'); $t->text('body'); });
$S->create('tblsahdevcli_new_feature', function ($t) { $t->increments('id'); $t->string('v'); });
Capsule()->table('tblsahdevcli_settings')->insert(['id' => 1, 'tone_default' => 'Professional']);
Capsule()->table('tblsahdevcli_intents')->insert(['intent_key' => 'SEEDED']);
Capsule()->table('tblsahdevcli_new_feature')->insert(['v' => 'keep']);
function Capsule() { return WHMCS\Database\Capsule::connection(); }

$msg = SahdevCloud\Lib\Cloud\ParallelImport::run();
check(strpos($msg, 'Copied 3 tables') === 0, "message: {$msg}");
$set = Capsule()->table('tblsahdevcli_settings')->first();
check($set->tone_default === 'Friendly', 'settings copied');
check($set->processing_mode === 'local' && $set->cloud_instance_id === null, 'Cloud connection not copied (new install connects on its own)');
check(Capsule()->table('tblsahdevcli_intents')->orderBy('id')->pluck('intent_key', 'id')->all() === [7 => 'REFUND', 9 => 'VIP'], 'seeded rows replaced, ids kept');
check(Capsule()->table('tblsahdevcli_intents')->where('id', 7)->value('new_col') === 'd', 'new-only column gets its default');
check(Capsule()->table('tblsahdevcli_chat_messages')->count() === 2, 'history copied');
check(Capsule()->table('tblsahdevcli_new_feature')->value('v') === 'keep', 'table without a production twin untouched');
check(Capsule()->table('tblsahdevcli_intents')->count() === 2 && Capsule()->table('tblsahdevcli_settings')->value('cloud_instance_id') === 'prod-inst', 'production tables unchanged');
Capsule()->table('tblsahdevcli_chat_messages')->insert(['body' => 'trial data']);
check(SahdevCloud\Lib\Cloud\ParallelImport::run() === '' && Capsule()->table('tblsahdevcli_chat_messages')->count() === 3, 'runs once: a re-activation keeps trial data');
check(count($logged) === 1, 'activity logged');

$pdo->exec("DROP DATABASE {$db}");
@unlink($tmp);
echo $fails ? "FAIL: {$fails} check(s)\n" : "PASS: parallel import\n";
exit($fails ? 1 : 0);
