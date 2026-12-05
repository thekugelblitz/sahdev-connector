<?php
/**
 * Offline regression (6.9.5): the per-request paths stay cheap, and the connector reports its version.
 *  - SchemaManager's hot ensure*() steps (every app poll, chat message and console call) skip their
 *    information_schema checks once this version's ensureAll() has stamped; with an older stamp, no
 *    stamp, or while ensureAll() runs, they still create what is missing.
 *  - MobileApiService::validateToken() writes last_active_at at most once a minute, or on a new IP.
 *  - LicenseGuard::connectorVersion() is the files' version where sahdevcloud.php is not loaded (cron,
 *    ajax.php), not tbladdonmodules, which names the old version until WHMCS runs the upgrade.
 * Real SchemaManager, MobileApiService and LicenseGuard on in-memory SQLite (as test_mobile_token_hashing.php).
 *
 *   php scratch/test_hot_paths.php
 */

namespace WHMCS\Config {
    class Setting
    {
        public static $values = [];
        public static $reads = 0;
        public static function getValue($key) { self::$reads++; return self::$values[$key] ?? null; }
        public static function setValue($key, $value) { self::$values[$key] = $value; }
    }
}

namespace {
    define('WHMCS', true);
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || !extension_loaded('pdo_sqlite')) { echo "SKIP: no illuminate/database at {$vendor}, or no pdo_sqlite\n"; exit(0); }
    require $vendor;
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });

    $root = dirname(__DIR__);
    require $root . '/lib/Cloud/CloudMigrator.php';
    require $root . '/lib/Cloud/LicenseGuard.php';
    foreach (['SchemaManager', 'ChatService', 'MobileApiService'] as $file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use SahdevCloud\Lib\Cloud\CloudMigrator;
    use SahdevCloud\Lib\Cloud\LicenseGuard;
    use SahdevCloud\Lib\MobileApiService as M;
    use SahdevCloud\Lib\SchemaManager;
    use WHMCS\Config\Setting;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    /** Forget what this request read about the stamp, as a new request would. */
    function newRequest(): void
    {
        $p = new ReflectionProperty(SchemaManager::class, 'current');
        $p->setAccessible(true);
        $p->setValue(null, null);
    }
    function running(bool $on): void
    {
        $p = new ReflectionProperty(SchemaManager::class, 'running');
        $p->setAccessible(true);
        $p->setValue(null, $on);
    }

    $s = Capsule::schema();
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username'); $t->string('password'); $t->string('firstname'); $t->string('lastname'); $t->string('email'); $t->integer('disabled')->default(0); });
    $s->create('tblconfiguration', function ($t) { $t->string('setting'); $t->text('value')->nullable(); });
    Capsule::table('tbladmins')->insert(['username' => 'aarav', 'password' => password_hash('pw', PASSWORD_DEFAULT), 'firstname' => 'Aarav', 'lastname' => 'S', 'email' => 'a@example.test']);
    $stampKey = 'SahdevCloudSchemaStamp';

    echo "[1/3] Hot-path schema steps...\n";
    Setting::$values[$stampKey] = '0.0.1|' . time();
    SchemaManager::ensureRateLimitsTable();
    check($s->hasTable('tblsahdevcli_rate_limits'), 'an older version\'s stamp: the step still creates its table');

    newRequest();
    Setting::$values[$stampKey] = CloudMigrator::VERSION . '|' . (time() - 7200);
    Setting::$reads = 0;
    SchemaManager::ensureCloudNoncesTable();
    SchemaManager::ensureVisitorTable();
    SchemaManager::ensureChatSessionsTable();
    check(!$s->hasTable('tblsahdevcli_cloud_nonces') && !$s->hasTable('tblsahdevcli_chat_sessions'), 'this version\'s stamp (even 2 h old): the steps skip their checks');
    check(Setting::$reads === 1, 'the stamp is read once per request, not per step: ' . Setting::$reads . ' read(s)');

    running(true);
    SchemaManager::ensureCloudNoncesTable();
    running(false);
    check($s->hasTable('tblsahdevcli_cloud_nonces'), 'while ensureAll() runs, a step checks and creates even with a current stamp');

    newRequest();
    unset(Setting::$values[$stampKey]);
    SchemaManager::ensureMobileTokensTable();
    check($s->hasTable('tblsahdevcli_mobile_tokens') && $s->hasColumn('tblsahdevcli_mobile_tokens', 'token_hash'), 'no stamp: the step creates its table and columns');

    echo "\n[2/3] Token sign-in writes at most once a minute...\n";
    $login = M::authenticate('aarav', 'pw', 'Pixel');
    $token = (string) ($login['token'] ?? '');
    check(($login['status'] ?? '') === 'success' && $token !== '', 'a phone signs in');
    $id = (int) Capsule::table('tblsahdevcli_mobile_tokens')->where('device_name', 'Pixel')->value('id');
    $at = function () use ($id) { return (string) Capsule::table('tblsahdevcli_mobile_tokens')->where('id', $id)->value('last_active_at'); };
    $set = function (int $secondsAgo, string $ip) use ($id) {
        Capsule::table('tblsahdevcli_mobile_tokens')->where('id', $id)->update(['last_active_at' => date('Y-m-d H:i:s', time() - $secondsAgo), 'last_ip' => $ip]);
    };
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

    $set(30, '203.0.113.7');
    $before = $at();
    check(M::validateToken($token) !== null && $at() === $before, 'seen 30 s ago from the same IP: signed in, nothing written');
    $set(90, '203.0.113.7');
    $before = $at();
    check(M::validateToken($token) !== null && $at() !== $before && strtotime($at()) >= time() - 5, 'seen 90 s ago: last_active_at moves to now');
    $set(10, '198.51.100.4');
    M::validateToken($token);
    check((string) Capsule::table('tblsahdevcli_mobile_tokens')->where('id', $id)->value('last_ip') === '203.0.113.7' && strtotime($at()) >= time() - 5, 'a new IP is written at once');
    Capsule::table('tblsahdevcli_mobile_tokens')->where('id', $id)->update(['last_active_at' => null]);
    M::validateToken($token);
    check($at() !== '', 'a token never seen before gets its first last_active_at');

    echo "\n[3/3] The connector reports its version...\n";
    check(!function_exists('sahdevcloud_config'), 'as in cron and ajax.php, sahdevcloud.php is not loaded');
    check(LicenseGuard::connectorVersion() === CloudMigrator::VERSION && CloudMigrator::VERSION !== '', 'connectorVersion() is the files\' version ' . CloudMigrator::VERSION);

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
