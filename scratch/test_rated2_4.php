<?php
/**
 * Offline regression, rated2 batch 4: CloudSync (runbook cleanup, batch settings 422, sameSetting),
 * AccountHelper::selfTest (clean step after a throw), ChangeHistory (oversized record, said text length).
 *
 *   php scratch/test_rated2_4.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $tables = [];
        public static function table($name) { return new FakeQuery($name); }
        public static function schema()
        {
            return new class {
                public function hasTable($t) { return true; }
                public function hasColumn($t, $c) { return true; }
                public function __call($n, $a) { return null; }
            };
        }
    }
    class FakeQuery
    {
        private $t; private $w = [];
        public function __construct($t) { $this->t = $t; }
        public function where($c, $op = null, $v = null) { $this->w[$c] = func_num_args() === 3 ? $v : $op; return $this; }
        private function match($r) { foreach ($this->w as $c => $v) { if (($r[$c] ?? null) != $v) return false; } return true; }
        private function rows() { return array_values(array_filter(Capsule::$tables[$this->t] ?? [], function ($r) { return $this->match($r); })); }
        public function orderBy(...$a) { return $this; }
        public function first() { $r = $this->rows(); return $r ? (object) $r[0] : null; }
        public function get() { return array_map(function ($r) { return (object) $r; }, $this->rows()); }
        public function value($c) { $r = $this->rows(); return $r ? ($r[0][$c] ?? null) : null; }
        public function exists() { return (bool) $this->rows(); }
        public function insert(array $v) { Capsule::$tables[$this->t][] = $v; return true; }
        public function update(array $v) { foreach (Capsule::$tables[$this->t] ?? [] as $i => $r) { if ($this->match($r)) { Capsule::$tables[$this->t][$i] = array_merge($r, $v); } } return 1; }
    }
}
namespace SahdevCloud\Lib {
    class AccountTransaction
    {
        const SERVERS = 'srv'; const TABLE = 't'; public static $now = null;
        public static function ensureSchema() {}
        public static function seal($s) { return $s; }
        public static function run($a, $c, $p = null) { throw new \TypeError('db broke inside run'); }
        public static function undo(...$a) { return ['ok' => false, 'message' => 'x']; }
    }
    class AccountProposals { const TABLE = 'p'; public static function now() { return 1000; } }
    class FixAgent { public static function redact($s) { return $s; } }
    class ModuleLogger { public static function log(...$a) {} public static function error(...$a) {} }
    class ServerTelemetryService { public static $trace; }
    class AccountGateway
    {
        public static $calls = [];
        public static function byDomain($h) { return ['server_id' => 1, 'cp_user' => 'user1', 'hostname' => 'h.example.com', 'homedir' => '/home/user1', 'domain' => $h]; }
        public static function helper($acct, $cmd, $args = [], $stop = 0, $other = false)
        {
            self::$calls[] = $cmd . (isset($args['step']) ? ':' . $args['step'] : '');
            $s = AccountHelper::shipped();
            if ($cmd === 'about') return ['ok' => true, 'data' => ['version' => '1.1.0', 'admin' => $s['admin'], 'uapi' => $s['uapi']]];
            if ($cmd === 'procs') return $other ? ['ok' => false, 'stage' => 'cpanel', 'error' => 'refused'] : ['ok' => true, 'data' => ['procs' => []]];
            if ($cmd === 'logs') return ['ok' => true, 'data' => ['lines' => []]];
            if ($cmd === 'selftest') return ['ok' => true, 'data' => ['path' => 'public_html/.sahdev-helper-test', 'owner' => 'root:root']];
            if ($cmd === 'owners') return ['ok' => true, 'data' => ['entry' => ['owner' => 'root:root', 'to' => 'user1:user1']]];
            return ['ok' => false, 'error' => '?'];
        }
    }
}
namespace {
    use WHMCS\Database\Capsule;
    use SahdevCloud\Lib\Cloud\CloudSync;

    define('WHMCS', true);
    $fails = 0;
    function check($ok, $msg) { global $fails; if (!$ok) { $fails++; echo "FAIL: $msg\n"; } else { echo "PASS: $msg\n"; } }

    $lib = __DIR__ . '/../lib/';
    foreach (['CloudErrorMapper', 'Signature', 'CloudClient', 'CloudSync'] as $c) require_once $lib . 'Cloud/' . $c . '.php';
    require_once $lib . 'ChangeHistory.php';
    require_once $lib . 'AccountHelper.php';

    $GLOBALS['calls'] = [];
    $GLOBALS['script'] = [];
    $client = function () {
        $t = function ($method, $url, $headers, $body, $timeout) {
            $GLOBALS['calls'][] = compact('method', 'url', 'body');
            $n = array_shift($GLOBALS['script']);
            return $n ?? [200, '{"status":"success"}', ''];
        };
        return new \SahdevCloud\Lib\Cloud\CloudClient('https://cloud.test', 'sk_test', 'test-secret-0123456789', 'billing.example.com', 'whmcs-abc', [], $t);
    };

    // r20: pull keeps a local runbook whose name could never be pushed
    $kb = sys_get_temp_dir() . '/sahdev_r2_4_' . bin2hex(random_bytes(4));
    mkdir($kb);
    file_put_contents("$kb/web hosting.txt", 'hand-placed');
    file_put_contents("$kb/old.txt", 'stale valid name');
    Capsule::$tables = ['tblsahdevcli_settings' => [['id' => 1, 'cloud_synced_at' => '2026-01-01']]];
    $sync = new CloudSync($client(), $kb);
    $GLOBALS['script'] = [[200, json_encode(['runbooks' => []]), '']];
    $sync->pull(['runbooks']);
    check(is_file("$kb/web hosting.txt"), 'r20 hand-placed file with an unpushable name survives the pull');
    check(!is_file("$kb/old.txt"), 'r20 valid-name file Cloud no longer has is still removed');
    @unlink("$kb/web hosting.txt");
    @rmdir($kb);

    // r22: one refused key must not drop the others from pending
    Capsule::$tables = ['tblsahdevcli_settings' => [['id' => 1, 'cloud_synced_at' => '2026-01-01', 'tone_default' => 'old', 'client_chat_title' => 'Old', 'cloud_pending_settings' => null]]];
    $sync = new CloudSync($client(), sys_get_temp_dir());
    $before = $sync->snapshot(['settings']);
    Capsule::table('tblsahdevcli_settings')->update(['tone_default' => 'friendly', 'client_chat_title' => str_repeat('b', 600000)]);
    $GLOBALS['calls'] = [];
    $GLOBALS['script'] = [[422, '{"message":"too long"}', ''], [200, '{"status":"success"}', ''], [422, '{"message":"too long"}', '']];
    $sync->pushChanges($before, ['settings']);
    $sent = [];
    foreach ($GLOBALS['calls'] as $c) { $sent[] = array_keys((array) json_decode($c['body'], true)['settings']); }
    check(count($sent) === 3 && $sent[1] === ['tone_default'] && $sent[2] === ['client_chat_title'], 'r22 the good key is sent alone after the batch got 422');

    // r23: text '0123' is not number 123, but '0.70' is still 0.7
    check(CloudSync::sameSetting('0123', '123') === false, 'r23 0123 vs text 123 differ');
    check(CloudSync::sameSetting('12345678901234567890', '12345678901234567891') === false, 'r23 two 20-digit ids differ');
    check(CloudSync::sameSetting('0.70', 0.7) === true && CloudSync::sameSetting('2048', 2048) === true, 'r23 numbers still match numbers');

    // r24: a throw inside the change step still removes the test file and records the result
    Capsule::$tables = ['srv' => [['server_id' => 1, 'passed' => 1]]];
    $thrown = null;
    try { \SahdevCloud\Lib\AccountHelper::selfTest('example.com', 'admin 1'); } catch (\Throwable $e) { $thrown = $e; }
    check($thrown === null, 'r24 selfTest does not throw' . ($thrown ? ': ' . $thrown->getMessage() : ''));
    check(in_array('selftest:clean', \SahdevCloud\Lib\AccountGateway::$calls, true), 'r24 test file removed after the throw');
    check(isset(Capsule::$tables['srv'][0]['helper_passed']) && Capsule::$tables['srv'][0]['helper_passed'] === 0, 'r24 servers row updated as failed');

    // r25: many short strings still end up under MAX_BYTES
    Capsule::$tables = [];
    \SahdevCloud\Lib\ChangeHistory::keep('run', 0, 5, ['answer' => array_fill(0, 20000, 'abcdefghij')]);
    $row = Capsule::$tables['tblsahdevcli_change_details'][0] ?? null;
    check($row && strlen(gzuncompress($row['data'])) <= \SahdevCloud\Lib\ChangeHistory::MAX_BYTES, 'r25 stored record is not over MAX_BYTES');

    // r27: said keeps SAID_CHARS characters, not display width
    Capsule::$tables = ['p' => [['id' => 1]]];
    \SahdevCloud\Lib\ChangeHistory::said(1, 'said_before', str_repeat('漢', 3000));
    check(mb_strlen(Capsule::$tables['p'][0]['said_before']) === 3000, 'r27 3000 wide chars kept whole');
    \SahdevCloud\Lib\ChangeHistory::said(1, 'said_after', str_repeat('a', 5000));
    $a = Capsule::$tables['p'][0]['said_after'];
    check(mb_strlen($a) === \SahdevCloud\Lib\ChangeHistory::SAID_CHARS && mb_substr($a, -1) === '…', 'r27 long text cut to SAID_CHARS with a marker');

    exit($fails ? 1 : 0);
}
