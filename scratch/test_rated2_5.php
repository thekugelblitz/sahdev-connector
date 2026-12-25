<?php
/** Offline checks for rated-2 bugs r32-r38 (AccountOps, AccountShell). Fakes only the WHMCS database and the WHM call. */
namespace WHMCS\Database {
    class Capsule
    {
        public static $tables = []; // table name => list of rows (assoc arrays)
        public static function table($name) { return new Query($name); }
        public static function schema() { return new Schema(); }
    }
    class Schema
    {
        public function hasTable($t) { return isset(Capsule::$tables[$t]); }
    }
    class Query
    {
        private $table;
        private $filters = [];
        private $order = null;
        private $limit = null;
        public function __construct($name) { $this->table = $name; }
        public function where($col, $op, $val = null)
        {
            if (func_num_args() === 2) { $val = $op; $op = '='; }
            $this->filters[] = [$col, $op, $val];

            return $this;
        }
        public function whereIn($col, array $vals) { $this->filters[] = [$col, 'in', $vals]; return $this; }
        public function leftJoin(...$args) { return $this; }
        public function orderBy($col, $dir = 'asc') { $this->order = [$col, $dir]; return $this; }
        public function limit($n) { $this->limit = $n; return $this; }
        private function matches(array $r)
        {
            foreach ($this->filters as [$c, $op, $v]) {
                $x = $r[$c] ?? null;
                $ok = $op === 'in' ? in_array($x, $v, true) : ($op === '<' ? $x < $v : ($op === '>' ? $x > $v : $x == $v));
                if (!$ok) return false;
            }

            return true;
        }
        private function rows()
        {
            $rows = [];
            foreach (Capsule::$tables[$this->table] ?? [] as $r) {
                if ($this->matches($r)) $rows[] = $r;
            }
            if ($this->order) {
                [$c, $d] = $this->order;
                usort($rows, static function ($a, $b) use ($c, $d) { $r = ($a[$c] <=> $b[$c]); return $d === 'desc' ? -$r : $r; });
            }
            if ($this->limit !== null) $rows = array_slice($rows, 0, $this->limit);

            return $rows;
        }
        public function get($fields = ['*']) { return array_map(static function ($r) { return (object) $r; }, $this->rows()); }
        public function first() { return $this->get()[0] ?? null; }
        public function count() { return count($this->rows()); }
        public function update(array $set)
        {
            $n = 0;
            foreach (Capsule::$tables[$this->table] ?? [] as $k => $r) {
                if ($this->matches($r)) { Capsule::$tables[$this->table][$k] = array_merge($r, $set); $n++; }
            }

            return $n;
        }
    }
}

namespace {
    define('WHMCS', true);
    require __DIR__ . '/../autoload.php';

    use SahdevCloud\Lib\AccountOps as Ops;
    use SahdevCloud\Lib\ServerTelemetryService as S;

    // What the fake WHM answers. $E['handlers']["Module::function"] = callable($params) => data | null (not available) | ['__error' => text]
    $E = ['calls' => [], 'handlers' => [], 'deny' => null, 'fail_checks' => 0];

    function e_uapi(string $fn, array $q)
    {
        global $E;
        $E['calls'][] = $fn;
        $h = $E['handlers'][$fn] ?? null;
        $ans = $h === null ? null : $h($q);
        if ($E['deny'] === $fn) return ['status' => 0, 'errors' => ['Failed to load module'], 'data' => null];
        $err = $ans === null ? 'That is not available on this account.' : (is_array($ans) && isset($ans['__error']) ? $ans['__error'] : null);

        return $err !== null ? ['status' => 0, 'errors' => [$err], 'data' => null] : ['status' => 1, 'errors' => null, 'data' => $ans];
    }

    S::$curl = static function ($url, $headers) {
        global $E;
        $ok = static function ($uapi) { return [json_encode(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['uapi' => $uapi]]), 200, '']; };
        if (strpos($url, '/json-api/getdomainowner?') !== false) {
            return [json_encode(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['user' => null]]), 200, ''];
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $fn = $q['cpanel_module'] . '::' . $q['cpanel_function'];
        if ($fn === 'Batch::strict') {
            $E['calls'][] = 'BATCH';
            $inner = [];
            for ($i = 0; isset($q['command-' . $i]); $i++) $inner[] = json_decode($q['command-' . $i], true);
            $results = [];
            foreach ($inner as $c) {
                $r = e_uapi($c[0] . '::' . $c[1], (array) ($c[2] ?? []));
                $results[] = $r + ['messages' => null, 'warnings' => null, 'metadata' => []];
                if (!$r['status']) break; // cPanel's strict batch stops at the first failure
            }

            return $ok(['status' => 1, 'errors' => null, 'data' => $results]);
        }

        return $ok(e_uapi($fn, $q));
    };

    function e_ctx(array $over = [])
    {
        $ctx = [
            'acct' => ['cp_user' => 'alice', 'server_id' => 1, 'hostname' => 'web1.example.net', 'ipaddress' => '192.0.2.10', 'secure' => 'on',
                'whm_user' => 'root', 'accesshash' => 'fake-token-for-tests', 'whm_pass' => 'fake-password-for-tests', 'domain' => 'example.com'],
            'docroot' => '/home/alice/public_html', 'host' => 'example.com', 'ip' => '192.0.2.10', 'vhost' => 'example.com',
            'stop' => microtime(true) + 60, 'now' => time(), 'silent' => 0, 'failed' => [], 'calls' => 0, 'checks' => [],
            'match' => '', 'findings' => [], 'settings' => (object) ['compliance_mode' => 0, 'pii_scrub_enabled' => 0],
            'intent' => 'all', 'code' => 200, 'pre' => [],
        ];

        return array_replace($ctx, $over);
    }

    // Calls a private static method of AccountOps (the real code) with its arguments; $args may hold references.
    function e_private(string $method, array $args)
    {
        $m = new ReflectionMethod(Ops::class, $method);
        $m->setAccessible(true);

        return $m->invokeArgs(null, $args);
    }

    function e_file_handlers(array $files)
    {
        global $E;
        $E['handlers']['Fileman::get_file_information'] = static function ($q) use ($files) {
            $f = $files[$q['path'] ?? ''] ?? null;

            return $f === null ? null : ['size' => strlen($f['content']), 'mtime' => $f['mtime'], 'type' => 'file', 'exists' => 1];
        };
        $E['handlers']['Fileman::get_file_content'] = static function ($q) use ($files) {
            $path = rtrim((string) ($q['dir'] ?? ''), '/') . '/' . ($q['file'] ?? '');
            $f = $files[$path] ?? null;

            return $f === null ? null : ['content' => $f['content']];
        };
    }

    $E_fails = 0;
    function e_check(bool $ok, string $name)
    {
        global $E_fails;
        echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
        if (!$ok) $E_fails++;
    }
    function e_done()
    {
        global $E_fails;
        echo $E_fails === 0 ? "PASS: all rated-2 checks of this file (exit 0)\n" : "RESULT: bug shows ($E_fails FAIL line(s))\n";
        exit($E_fails === 0 ? 0 : 1);
    }
}

namespace {
    use SahdevCloud\Lib\AccountOps;
    use SahdevCloud\Lib\AccountShell;
    use WHMCS\Database\Capsule;

    // r32: "PHP Stack trace:" header is left out
    $now = strtotime('2026-12-25 12:00:00 UTC');
    $r = AccountOps::fold([
        [0, '[25-Dec-2026 11:50:00 UTC] PHP Fatal error:  Uncaught Error: Class "Foo" not found in /home/alice/a.php:3'],
        [0, '[25-Dec-2026 11:50:00 UTC] PHP Stack trace:'],
        [0, '[25-Dec-2026 11:50:00 UTC] PHP   1. {main}() /home/alice/a.php:0'],
    ], $now);
    e_check(count($r[0]) === 1 && stripos($r[0][0], 'stack trace') === false, 'r32 stack trace header left out');

    // r34: Header and SetEnvIf values are hidden
    $secret = str_repeat('c', 22);
    e_file_handlers(['/home/alice/public_html/.htaccess' => ['content' => "SetEnv A_KEY {$secret}\nRequestHeader set X-Up {$secret}\nSetEnvIf Host . API_KEY={$secret}\nHeader set X-Api-Key {$secret}\nHeader always set X-Other \"{$secret} x\"\n", 'mtime' => time() - 60]]);
    $ctx = e_ctx();
    e_private('htaccess', [&$ctx]);
    $ev = $ctx['checks'][0]['evidence'] ?? '';
    e_check($ev !== '' && strpos($ev, $secret) === false && strpos($ev, 'X-Api-Key [hidden]') !== false && strpos($ev, 'API_KEY=[') !== false, 'r34 no secret value in htaccess evidence');

    // r35: the certificate of the site's own vhost wins over an older entry that lists the name
    $n = time();
    $E['handlers']['SSL::installed_hosts'] = static function ($q) use ($n) {
        return [
            ['servername' => 'old.example.org', 'certificate' => ['domains' => ['example.com'], 'not_after' => $n - 5 * 86400, 'issuer.organizationName' => 'Old CA']],
            ['servername' => 'example.com', 'certificate' => ['domains' => ['example.com', 'www.example.com'], 'not_after' => $n + 60 * 86400, 'issuer.organizationName' => 'New CA']],
        ];
    };
    $ctx = e_ctx(['now' => $n, 'vhost' => 'example.com']);
    e_private('ssl', [&$ctx]);
    e_check(strpos($ctx['checks'][0]['evidence'] ?? '', 'days left') !== false && !preg_grep('/expired/i', $ctx['findings']), 'r35 own vhost certificate reported');

    // r37: six due rows, 1-5 keep failing: row 6 is tried within 3 runs
    $rows = [];
    for ($id = 1; $id <= 6; $id++) {
        $rows[] = ['id' => $id, 'service_id' => 100 + $id, 'cp_user' => 'alice' . $id, 'server_id' => 1, 'status' => 'added', 'removed_at' => 0, 'expires_at' => 1, 'opened_at' => time(), 'note' => null];
    }
    Capsule::$tables['tblsahdevcli_account_keys'] = $rows;
    for ($i = 0; $i < 3; $i++) AccountShell::sweep();
    e_check(Capsule::$tables['tblsahdevcli_account_keys'][5]['note'] !== null, 'r37 due row 6 tried within 3 cron runs');

    // r38: no command after the deadline, and no more time than is left
    class R5_FakeSsh
    {
        public $cmds = [];
        public function setTimeout($t) {}
        public function exec($command, $callback) { $this->cmds[] = $command; return ''; }
        public function getExitStatus() { return 0; }
        public function isTimeout() { return false; }
    }
    $prop = new ReflectionProperty(AccountShell::class, 'open');
    $prop->setAccessible(true);
    $m = new ReflectionMethod(AccountShell::class, 'within');
    $m->setAccessible(true);
    $a = new R5_FakeSsh();
    $prop->setValue(null, ['1:alice' => ['ssh' => $a, 'home' => '/home/alice']]);
    $m->invokeArgs(null, [['server_id' => 1, 'cp_user' => 'alice'], '/home/alice', ['php', '-v'], microtime(true) + 2.0]);
    $b = new R5_FakeSsh();
    $prop->setValue(null, ['1:alice' => ['ssh' => $b, 'home' => '/home/alice']]);
    $m->invokeArgs(null, [['server_id' => 1, 'cp_user' => 'alice'], '/home/alice', ['du'], microtime(true) - 1.0]);
    preg_match('/timeout -k 2 (\d+)/', $a->cmds[0] ?? '', $tm);
    e_check(isset($tm[1]) && (int) $tm[1] <= 2 && count($b->cmds) === 0, 'r38 time limit follows the deadline, no start after it');

    e_done();
}