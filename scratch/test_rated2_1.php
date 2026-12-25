<?php
// Rated-2 fixes r41, r61, r62, r64, r65, r67 (and r3, r8 through test_rated2_1b.php). The real lib code runs; each
// section has its own small stubs, so the runner starts every section in a child process: php test_rated2_1.php
namespace WHMCS\Database {
    $sec = $GLOBALS['argv'][1] ?? '';
    if ($sec === 'misc') {
        class Capsule {
            public static function schema() { return new class { public function hasTable($t) { return true; } public function create($t, $f) {} }; }
            public static function table($n) { return new class { public function updateOrInsert($a, $b) { throw new \RuntimeException('table missing'); } public function __call($n, $a) { return $this; } }; }
        }
    }
    if ($sec === 'draft') {
        class Capsule {
            public static $db;
            public static function table($n) { return new Query($n); }
        }
        class Query {
            private $t, $w = [], $b = [];
            public function __construct($t) { $this->t = $t; }
            public function where($c, $o, $v = null) { if (func_num_args() === 2) { $v = $o; $o = '='; } $this->w[] = "$c $o ?"; $this->b[] = $v; return $this; }
            private function s() { return $this->w ? ' WHERE ' . implode(' AND ', $this->w) : ''; }
            public function exists() { return $this->first() !== null; }
            public function first($c = ['*']) { $q = Capsule::$db->prepare('SELECT * FROM ' . $this->t . $this->s() . ' LIMIT 1'); $q->execute($this->b); return $q->fetch(\PDO::FETCH_OBJ) ?: null; }
            public function delete() { $q = Capsule::$db->prepare('DELETE FROM ' . $this->t . $this->s()); $q->execute($this->b); return $q->rowCount(); }
            public function insert($row) { $q = Capsule::$db->prepare('INSERT INTO ' . $this->t . ' (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')'); $q->execute(array_values($row)); return true; }
        }
    }
}
namespace Carbon {
    if (($GLOBALS['argv'][1] ?? '') === 'misc') {
        class Carbon { public static function now() { return 'now'; } }
    }
}
namespace WHMCS\User {
    if (($GLOBALS['argv'][1] ?? '') === 'draft') {
        class Admin {
            public $isDisabled = false;
            public static function find($id) { return new self(); }
            public function hasPermission($n) { return true; }
            public function getSupportDepartmentIds() { return [2]; }
        }
    }
}
namespace SahdevCloud\Lib {
    $sec = $GLOBALS['argv'][1] ?? '';
    if ($sec === 'agent') {
        class ClientPin { public static function mask($v) { return $v; } }
        class AccountTransaction { public static function probe($u, $t) { return []; } public static function ipOf($a) { return ''; } }
        class AccountProposals { public static function adminActor($i) { return 'Admin ' . $i; } }
        class McpTools { const FIND = 'f'; const CALL = 'c'; public static function definitions($a, $b) { return []; } public static function handles($n) { return false; } }
        class AccountGateway {
            public static $files = [];
            public static $dirs = [];
            public static function othersText($a) { return ''; }
            public static function fileGet($acct, $dir, $file, $stop)
            {
                $k = $dir . '/' . $file;

                return isset(self::$files[$k]) ? ['ok' => true, 'bytes' => self::$files[$k]] : ['ok' => false, 'bytes' => '', 'error' => 'none'];
            }
            public static function uapi($a, $m, $f, $args, $stop) { return ['ok' => true, 'data' => self::$dirs[$args['dir']] ?? []]; }
            public static function listNames($d, $filesOnly = false) // same rule as the real one
            {
                $names = [];
                foreach ($d as $e) {
                    if (!($filesOnly && $e['type'] === 'dir')) {
                        $names[] = $e['file'];
                    }
                }

                return $names;
            }
        }
    }
    if ($sec === 'misc') {
        class ClientPin { public static function mask($v) { return $v; } }
    }
    if ($sec === 'draft') {
        class PermissionService { const PERM_TICKET_AI = 'x'; public static function hasPermission($a, $b) { return true; } }
        class MobileApiService { public static function replyTicket($a, $t, $m) { throw new \RuntimeException('db gone'); } }
    }
}
namespace {
    $lib = dirname(__DIR__) . '/lib/';
    $sec = $argv[1] ?? '';
    $fails = 0;
    function check($ok, $label) { global $fails; echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n"; if (!$ok) { $fails++; } }

    if ($sec === '') {
        $bad = 0;
        foreach (['misc', 'agent', 'draft', 'chat'] as $s) {
            $file = $s === 'chat' ? __DIR__ . '/test_rated2_1b.php' : __FILE__;
            passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ($s === 'chat' ? '' : ' ' . $s), $code);
            $bad += $code ? 1 : 0;
        }
        exit($bad ? 1 : 0);
    }
    define('WHMCS', true);

    if ($sec === 'misc') {
        require $lib . 'ClientAi.php';
        require $lib . 'PermissionService.php';
        check(SahdevCloud\Lib\ClientAi::title('0') === '0', 'r41 a first message of 0 titles the chat 0');
        check(SahdevCloud\Lib\ClientAi::title('') === 'New chat', 'r41 an empty first message is still New chat');
        $threw = false;
        try {
            SahdevCloud\Lib\PermissionService::saveRolePermissions(2, ['settings_manage' => false]);
        } catch (\Throwable $e) {
            $threw = true;
        }
        check($threw, 'r67 a database error is not reported as saved (callers catch it and show Failed to save)');
    }

    if ($sec === 'agent') {
        require $lib . 'CaseTimeline.php';
        require $lib . 'FixAgent.php';
        class_alias(\SahdevCloud\Lib\AccountGateway::class, 'G');
        class_alias(\SahdevCloud\Lib\FixAgent::class, 'FixAgent');
        $site = ['domain' => 'example.com', 'path' => '/', 'found' => ['acct' => ['cp_user' => 'u', 'client_id' => 1, 'service_id' => 1]]];
        $seen = null;
        FixAgent::$model = function ($m, $t) use (&$seen) { $seen = $m; return ['content' => 'ok']; };
        FixAgent::reply(1, [['role' => 'user', 'text' => 'EARLIER-QUESTION-ABOUT-LOGIN']], 'now what', $site);
        check(strpos(json_encode($seen), 'EARLIER-QUESTION-ABOUT-LOGIN') !== false, 'r62 an earlier unanswered staff message reaches the model');

        $p = '/home/u/public_html/wp-content/plugins';
        G::$files['/home/u/public_html/wp-includes/version.php'] = '<?php $wp_version = "6.5";';
        G::$dirs[$p] = [['file' => 'wordpress-seo', 'type' => 'dir'], ['file' => 'akismet', 'type' => 'dir'], ['file' => 'index.php', 'type' => 'file'], ['file' => 'hello.php', 'type' => 'file']];
        G::$dirs[$p . '/wordpress-seo'] = [['file' => 'readme.txt', 'type' => 'file'], ['file' => 'wp-seo.php', 'type' => 'file']];
        G::$files[$p . '/wordpress-seo/wp-seo.php'] = "<?php\n/*\n Plugin Name: Example SEO\n Version: 22.0\n*/";
        G::$files[$p . '/akismet/akismet.php'] = "<?php\n/*\n Plugin Name: Example Spam\n Version: 5.3\n*/";
        G::$files[$p . '/hello.php'] = "<?php\n/*\n Plugin Name: Example Hello\n Version: 1.7\n*/";
        $out = ['checked' => []];
        $res = FixAgent::run('wordpress', [], ['found' => ['domain' => ['documentroot' => '/home/u/public_html']], 'path' => '/'], ['homedir' => '/home/u'], $out, microtime(true) + 60);
        check(strpos($res, 'plugins/wordpress-seo: Example SEO 22.0') !== false, 'r64 a plugin whose main file is not <folder>.php still gets its name and version');
        check(strpos($res, 'plugins/akismet: Example Spam 5.3') !== false, 'r64 the usual <folder>/<folder>.php plugin is unchanged');
        check(strpos($res, 'plugins/index.php') === false, 'r64 the blank index.php is not listed as a plugin');
        check(strpos($res, 'plugins/hello.php: Example Hello 1.7') !== false, 'r64 a single-file plugin is listed with its name');

        foreach (['{"db_pw": "hunter2"}' => 'hunter2', '$pw = "abc";' => '"abc"', '$dbpwd = \'xyz987\';' => 'xyz987', 'password: kept1' => 'kept1'] as $in => $secret) {
            check(strpos(FixAgent::redact($in), $secret) === false, 'r65 redacted: ' . $in);
        }
        check(strpos(FixAgent::redact('the pwned list'), 'the pwned list') === 0, 'r65 ordinary words are left alone');
    }

    if ($sec === 'draft') {
        require $lib . 'AutopilotDrafts.php';
        class_alias(\WHMCS\Database\Capsule::class, 'DB');
        DB::$db = new PDO('sqlite::memory:');
        DB::$db->exec('CREATE TABLE tbltickets (id INTEGER, did INTEGER, flag INTEGER)');
        DB::$db->exec('CREATE TABLE tblticketnotes (id INTEGER PRIMARY KEY, ticketid INTEGER, message TEXT, date TEXT)');
        DB::$db->exec('CREATE TABLE tblticketreplies (id INTEGER, tid INTEGER, date TEXT)');
        DB::$db->exec('INSERT INTO tbltickets VALUES (1,2,0)');
        DB::$db->prepare('INSERT INTO tblticketnotes VALUES (10,1,?,?)')->execute([\SahdevCloud\Lib\AutopilotDrafts::PREFIX . 'Hello', '2026-01-01']);
        $threw = false;
        try {
            \SahdevCloud\Lib\AutopilotDrafts::send(1, 10, 7);
        } catch (\Throwable $e) {
            $threw = $e->getMessage() === 'db gone';
        }
        check($threw, 'r61 the error still reaches the caller');
        check((int) DB::$db->query('SELECT COUNT(*) FROM tblticketnotes WHERE id=10')->fetchColumn() === 1, 'r61 the draft note is back after replyTicket threw');
    }
    exit($fails ? 1 : 0);
}
