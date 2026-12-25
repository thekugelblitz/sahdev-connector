<?php
/**
 * Rated-2 fixes r72 and r55 (record side), on the harness of scratch/test_account_transaction.php (same fake WHM,
 * offline): an interrupted change the cron keeps books its later second look; a Node.js restart whose switch-on
 * fails is recorded as "the app is off", never as "nothing was done".
 *
 *   php scratch/test_rated2_7b.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $db;
        public static function table($name) { return new Query($name); }
        public static function schema() { return new Schema(); }
    }
    class Schema
    {
        public function hasTable($name)
        {
            $q = Capsule::$db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $q->execute([$name]);

            return (bool) $q->fetchColumn();
        }
        public function create($name, $define)
        {
            $t = new Blueprint();
            $define($t);
            $parts = array_map(static function ($c) { return $c->sql(); }, $t->columns);
            foreach ($t->uniques as $cols) $parts[] = 'UNIQUE (' . implode(', ', $cols) . ')';
            Capsule::$db->exec('CREATE TABLE ' . $name . ' (' . implode(', ', $parts) . ')');
        }
        public function hasColumn($table, $column)
        {
            foreach (Capsule::$db->query('PRAGMA table_info(' . $table . ')') as $c) {
                if ($c['name'] === $column) return true;
            }

            return false;
        }
        public function table($name, $define)
        {
            $t = new Blueprint();
            $define($t);
            foreach ($t->columns as $c) Capsule::$db->exec('ALTER TABLE ' . $name . ' ADD COLUMN ' . $c->sql());
        }
    }
    class Blueprint
    {
        public $engine; public $columns = []; public $uniques = [];
        public function __call($type, $args)
        {
            if ($type === 'unique' && isset($args[0]) && is_array($args[0])) { $this->uniques[] = $args[0]; return new Column('', ''); }
            if (!isset($args[0]) || !is_string($args[0])) return new Column('', ''); // a table-level index
            return $this->columns[] = new Column($args[0], $type);
        }
    }
    class Column
    {
        private $name; private $type; private $default = null; private $unique = false;
        public function __construct($name, $type) { $this->name = $name; $this->type = $type; }
        public function __call($modifier, $args) { if ($modifier === 'default') $this->default = $args[0]; if ($modifier === 'unique') $this->unique = true; return $this; }
        public function sql()
        {
            if ($this->type === 'increments') return $this->name . ' INTEGER PRIMARY KEY AUTOINCREMENT';

            return $this->name . ($this->default !== null ? ' DEFAULT ' . (is_string($this->default) ? "'" . $this->default . "'" : (int) $this->default) : '') . ($this->unique ? ' UNIQUE' : '');
        }
    }
    class Query
    {
        private $table; private $joins = ''; private $filters = []; private $params = []; private $limit = 1000; private $order = '';
        public function __construct($name) { $this->table = $name; }
        public function leftJoin($table, $a, $op, $b) { $this->joins .= " LEFT JOIN $table ON $a $op $b"; return $this; }
        private function add($glue, $sql, array $params)
        {
            $this->filters[] = ($this->filters ? " $glue " : '') . $sql;
            $this->params = array_merge($this->params, $params);

            return $this;
        }
        public function where($column, $op = null, $value = null)
        {
            if ($column instanceof \Closure) { $q = new Query(''); $column($q); return $this->add('AND', '(' . implode('', $q->filters) . ')', $q->params); }
            if (is_array($column)) { foreach ($column as $k => $v) $this->where($k, $v); return $this; }
            if (func_num_args() === 2) { $value = $op; $op = '='; }

            return $this->add('AND', "$column $op ?", [$value]);
        }
        public function orWhere($column, $op, $value = null) { return func_num_args() === 2 ? $this->add('OR', "$column = ?", [$op]) : $this->add('OR', "$column $op ?", [$value]); }
        public function orWhereRaw($sql, array $params) { return $this->add('OR', $sql, $params); }
        public function whereIn($column, array $values, $glue = 'AND') { return $this->add($glue, $column . ' IN (' . implode(',', array_fill(0, count($values), '?')) . ')', $values); }
        public function orWhereIn($column, array $values) { return $this->whereIn($column, $values, 'OR'); }
        public function orderBy($column, $direction = 'asc') { $this->order = ' ORDER BY ' . $column . ' ' . $direction; return $this; }
        public function limit($n) { $this->limit = $n; return $this; }
        private $offset = 0;
        public function offset($n) { $this->offset = (int) $n; return $this; }
        public function count() { $q = Capsule::$db->prepare('SELECT COUNT(*) FROM ' . $this->table . $this->joins . $this->tail()); $q->execute($this->params); return (int) $q->fetchColumn(); }
        private function tail() { return $this->filters ? ' WHERE ' . implode('', $this->filters) : ''; }
        public function get($fields = ['*'])
        {
            $q = Capsule::$db->prepare('SELECT ' . implode(',', $fields) . ' FROM ' . $this->table . $this->joins . $this->tail() . $this->order . ' LIMIT ' . $this->limit . ' OFFSET ' . $this->offset);
            $q->execute($this->params);

            return $q->fetchAll(\PDO::FETCH_OBJ);
        }
        public function first() { return $this->limit(1)->get()[0] ?? null; }
        public function insert(array $row)
        {
            Capsule::$db->prepare('INSERT INTO ' . $this->table . ' (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

            return true;
        }
        public function insertGetId(array $row) { $this->insert($row); return (int) Capsule::$db->lastInsertId(); }
        public function update(array $row)
        {
            $q = Capsule::$db->prepare('UPDATE ' . $this->table . ' SET ' . implode(', ', array_map(static function ($k) { return "$k = ?"; }, array_keys($row))) . $this->tail());
            $q->execute(array_merge(array_values($row), $this->params));

            return $q->rowCount();
        }
        public function value($column) { $row = $this->first(); return $row ? $row->$column : null; }
        public function delete()
        {
            $q = Capsule::$db->prepare('DELETE FROM ' . $this->table . $this->tail());
            $q->execute($this->params);

            return $q->rowCount();
        }
        public function updateOrInsert(array $where, array $values)
        {
            $q = new Query($this->table);
            foreach ($where as $k => $v) $q->where($k, $v);
            if ($q->first()) return (bool) $q->update($values);

            return $this->insert($where + $values);
        }
    }
}
namespace {
    define('WHMCS', true);
    require __DIR__ . '/../autoload.php';

    use WHMCS\Database\Capsule as DB;
    use SahdevCloud\Lib\AccountGateway as G;
    use SahdevCloud\Lib\AccountTransaction as T;
    use SahdevCloud\Lib\ServerTelemetryService as S;

    $count = 0;
    function expect($ok, $name) { global $count; $count++; if (!$ok) { fwrite(STDERR, "FAIL: $name\n"); exit(1); } }

    /**
     * The customer's SSH server for lane B (6.9.38), in memory: it lets a key log in only when its line is in the
     * account's .ssh/authorized_keys (as the fake WHM keeps it) with no-pty and no forwarding, and from= naming the
     * address it sees. Commands are taken apart word by word as a shell would, so wrong quoting shows.
     */
    class FakeSsh
    {
        private $files; private $w; private $user = ''; private $status = false; private $late = false;
        public function __construct($host, $port, array &$files, array &$w) { $this->files = &$files; $this->w = &$w; $w['connects'][] = "$host:$port"; }
        public function getServerPublicHostKey() { if ($this->w['down']) throw new \RuntimeException('Connection refused'); return $this->w['hostkey']; }
        public function login($user, $key)
        {
            $blob = explode(' ', $key->getPublicKey()->toString('OpenSSH'))[1];
            foreach (explode("\n", (string) ($this->files["/home/$user/.ssh/authorized_keys"] ?? '')) as $line) {
                if (strpos($line, ' ' . $blob . ' ') === false) continue;
                if (strpos($line, 'no-pty') === false || strpos($line, 'no-port-forwarding') === false || strpos($line, 'no-agent-forwarding') === false) return false;
                if (preg_match('/^from="([^"]+)"/', $line, $m) && $m[1] !== $this->w['ip']) return false;
                $this->user = $user;
                $this->w['logins'][] = $user . (strpos($line, 'from=') === 0 ? ' from' : ' open');

                return true;
            }

            return false;
        }
        public function setTimeout($s) {}
        public function isTimeout() { return $this->late; }
        public function getExitStatus() { return $this->status; }
        public function disconnect() { $this->user = ''; }
        public static function words($s)
        {
            $words = []; $cur = ''; $in = false; $any = false;
            for ($i = 0, $n = strlen($s); $i < $n; $i++) {
                $c = $s[$i];
                if ($in) { if ($c === "'") $in = false; else $cur .= $c; continue; }
                if ($c === "'") { $in = true; $any = true; continue; }
                if ($c === '\\' && $i + 1 < $n) { $cur .= $s[++$i]; $any = true; continue; }
                if ($c === ' ') { if ($any) { $words[] = $cur; $cur = ''; $any = false; } continue; }
                $cur .= $c; $any = true;
            }
            if ($any) $words[] = $cur;

            return $words;
        }
        public function exec($command, $callback)
        {
            if ($this->user === '') throw new \RuntimeException('not logged in');
            $this->w['commands'][] = $command;
            $words = self::words($command);
            if (array_slice($words, 0, 1) !== ['cd'] || array_slice($words, 2, 6) !== ['&&', 'LC_ALL=C', 'timeout', '-k', '2', '10'] || end($words) !== '2>&1') {
                throw new \RuntimeException('not the frame Sahdev sends: ' . $command);
            }
            $dir = $words[1];
            $p = array_slice($words, 8, -1);
            $this->w['programs'][] = $p;
            $this->status = 0; $this->late = false;
            if ($this->w['slow'] === $p[0]) { $this->late = true; $this->status = false; return false; }
            $out = '';
            $mode = function ($path) { return $this->w['modes'][$path] ?? (isset($this->files[$path]) ? '644' : null); };
            switch ($p[0]) {
                case 'id': $out = $this->user . "\n"; break;
                case 'printenv': $out = $this->w['ip'] . " 50122 192.0.2.10 22\n"; break;
                case 'stat':
                    $path = $dir . '/' . $p[4];
                    if (isset($this->w['links'][$path])) $out = "777 symbolic link\n";
                    elseif ($mode($path) !== null) $out = $mode($path) . ' ' . (isset($this->w['isdir'][$path]) ? 'directory' : 'regular file') . "\n";
                    else { $out = "stat: cannot statx '{$p[4]}': No such file or directory\n"; $this->status = 1; }
                    break;
                case 'chmod':
                    $path = $dir . '/' . $p[3];
                    if ($this->w['chmod_fails'] || $mode($path) === null) { $out = "chmod: changing permissions of '{$p[3]}': Operation not permitted\n"; $this->status = 1; }
                    else $this->w['modes'][$path] = $p[1];
                    break;
                case 'find':
                    foreach ($this->w['modes'] as $path => $m) {
                        if (($path !== $dir && strpos($path, $dir . '/') !== 0) || isset($this->w['links'][$path]) || !(((int) $m[1] & 2) || ((int) $m[2] & 2))) continue;
                        $out .= $m . ' ' . (isset($this->w['isdir'][$path]) ? 'd' : 'f') . ' ' . ($path === $dir ? '.' : './' . substr($path, strlen($dir) + 1)) . "\n";
                    }
                    break;
                case 'ls': $out = "total 8\n-rw-r--r-- 1 alice alice 120 Dec  9 10:00 index.php\n" . ($this->w['wp'] ? "-rw-r--r-- 1 alice alice 3000 Dec  9 10:00 wp-config.php\n" : ''); break;
                case 'du': $out = str_repeat("4.0K\t./folder\n", $this->w['du_lines']); break;
                case 'php': $out = "PHP 8.1.27 (cli)\n"; break;
                case 'node': $out = "v18.19.0\n"; break;
                case 'npm': $out = $p[1] === 'ls' ? "shop@1.0.0 /home/alice/shop\n└── (empty)\n" : "10.2.3\n"; break;
                case 'wp': $out = $p[1] === 'core' ? "6.4.2\n" : ($p[1] === 'option' ? "https://example.com\n" : "name,status,version,update\nakismet,active,5.3,none\n"); break;
                case 'tail': $out = "Error: Cannot find module 'express'\nDB password=not-a-real-shell-secret\n"; break;
                default: $out = "sh: {$p[0]}: command not found\n"; $this->status = 127;
            }
            foreach ($out === '' ? [] : str_split($out, 4096) as $chunk) {
                if ($callback($chunk) === true) { $this->status = false; break; }
            }

            return true;
        }
    }

    /**
     * The cPanel server's SSH as root (6.9.43, installing the root helper): root logs in with the password or the key
     * the test set; files are kept in memory; install.sh and uninstall.sh act on the fake helper as the real ones do.
     */
    class FakeRootSsh
    {
        private $w; private $hw; private $in = false;
        public function __construct(array &$w, array &$hw) { $this->w = &$w; $this->hw = &$hw; }
        public function getServerPublicHostKey() { if ($this->w['down']) throw new \RuntimeException('Connection refused'); return $this->w['hostkey']; }
        public function login($user, $secret)
        {
            $this->w['logins'][] = $user;
            if ($user !== 'root') return false;
            if (is_string($secret)) return $this->in = hash_equals($this->w['password'], $secret);

            return $this->in = implode(' ', array_slice(explode(' ', $secret->getPublicKey()->toString('OpenSSH')), 0, 2)) === $this->w['key'];
        }
        public function mkdir($dir, $mode) { if (!$this->in) return false; $this->w['dirs'][$dir] = $mode; return true; }
        public function put($path, $bytes) { if (!$this->in) return false; $this->w['puts'][$path] = $bytes; $this->w['sent'][] = basename($path); return true; }
        public function chmod($mode, $path) { $this->w['modes'][$path] = $mode; return true; }
        public function getExitStatus() { return 0; }
        public function disconnect() { $this->in = false; }
        public function exec($command)
        {
            if (!$this->in) throw new \RuntimeException('not logged in');
            $this->w['execs'][] = $command;
            if (preg_match("~^rm -rf -- '(/root/[^']+)'$~", $command, $m)) {
                foreach (array_keys($this->w['puts']) as $p) if (strpos($p, $m[1] . '/') === 0) unset($this->w['puts'][$p]);
                unset($this->w['dirs'][$m[1]]);

                return '';
            }
            if (!preg_match("~^bash '(/root/\\.sahdev-helper-[0-9a-f]{12})/(install|uninstall)\\.sh' 2>&1$~", $command, $m)) return 'bash: not the command Sahdev sends';
            if ($m[2] === 'uninstall') {
                $this->hw['installed'] = false; $this->hw['owner_key'] = null; $this->hw['v'] = null;

                return "The Sahdev root helper is removed from this server.\n";
            }
            $put = $this->w['puts'];
            $this->hw['installed'] = true;
            $this->hw['v'] = \SahdevCloud\Lib\AccountHelper::VERSION;
            $this->hw['admin'] = hash('sha256', $put[$m[1] . '/Helper']);
            $this->hw['uapi'] = hash('sha256', $put[$m[1] . '/SahdevHelper.pm']);
            $this->hw['owner_key'] = isset($put[$m[1] . '/owner.key']) ? trim($put[$m[1] . '/owner.key']) : null;

            return "Installed the Sahdev root helper:\n" . $this->hw['admin'] . "  /usr/local/cpanel/bin/admin/Sahdev/Helper\n";
        }
    }

    G::$dns = static function ($h) { return ''; }; // no real DNS lookups in tests
    $pushed = [];
    \SahdevCloud\Lib\FixChat::$push = static function ($title, $body, $data) use (&$pushed) { $pushed[] = $data + ['title' => $title]; };
    DB::$db = new PDO('sqlite::memory:');
    DB::$db->sqliteCreateFunction('CONCAT', static function (...$a) { return implode('', $a); });
    DB::$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    DB::$db->exec('CREATE TABLE tblservers (id INTEGER PRIMARY KEY, name TEXT, type TEXT, hostname TEXT, ipaddress TEXT, secure TEXT, port INTEGER, username TEXT, password TEXT, accesshash TEXT, disabled INTEGER)');
    // Not real credentials: the fake WHM below accepts anything.
    DB::$db->exec("INSERT INTO tblservers VALUES (1,'Web 1','cpanel','web1.example.net','192.0.2.10','on',NULL,'root','fake-password-for-tests','fake-token-for-tests',0),"
        . "(2,'Web 2','cpanel','web2.example.net','192.0.2.20','on',NULL,'root','fake-password-for-tests','fake-token-for-tests',0)");
    DB::$db->exec('CREATE TABLE tblhosting (id INTEGER, userid INTEGER, domain TEXT, username TEXT, domainstatus TEXT, server INTEGER, dedicatedip TEXT, suspendreason TEXT)');
    DB::$db->exec("INSERT INTO tblhosting (id,userid,domain,username,domainstatus,server) VALUES (10,1,'example.com','alice','Active',1),(20,2,'other.example.net','bob','Active',1),(30,3,'second.example.org','carol','Active',2)");

    $home = '/home/alice';
    $original = "# the customer's own rules\r\nRewriteEngine On\nSetEnv DB_PASSWORD not-a-real-secret-9\ncaf\xC3\xA9 \xE9\xFF";
    $files = ["$home/public_html/.htaccess" => $original];
    // What the fake server does wrong on request: each key is one kind of trouble a real server can make.
    $world = ['down' => false, 'drop_write' => false, 'mangle' => 0, 'deny' => '', 'post_fails' => '', 'crash' => '', 'ignore_charset' => false, 'memory_cap' => '',
        'shells' => [], 'no_mkdir' => false,
        // The root helper (lane C): installed or not, an older install, owners of paths relative to the home, its own record, processes, log lines.
        'helper' => ['installed' => true, 'old' => false, 'fail' => '', 'owners' => [], 'journal' => [], 'procs' => [], 'logs' => [], 'mail' => [], 'limits' => null]];
    // The settings and error lines of each account's site on the fake server.
    $sites = ['alice' => ['vhost' => 'example.com', 'type' => 'main_domain', 'version' => 'ea-php74', 'versions' => ['ea-php74', 'ea-php81', 'ea-php83'],
        'ini' => ['memory_limit' => '128M', 'max_execution_time' => '30', 'upload_max_filesize' => '2M', 'display_errors' => 'Off'], 'https' => 0, 'can_https' => 1, 'errors' => [],
        'apps' => ['shop' => ['name' => 'shop', 'domain' => 'example.com', 'path' => "$home/shop", 'enabled' => 1, 'envvars' => ['API_SECRET' => 'not-a-real-env-secret']]],
        'dbs' => ['alice_wp'], 'cert_until' => 1900000000, 'acted' => []]];
    $calls = [];
    S::$curl = static function ($url, $headers, $body = null) use (&$calls, &$world, &$files, &$sites) {
        parse_str($body !== null ? $body : (string) parse_url($url, PHP_URL_QUERY), $q); // "cpanel.user" arrives as cpanel_user
        if (strpos($url, '/json-api/getdomainowner?') !== false) {
            // WHM's own call (6.9.44): which account of this server holds a domain.
            $calls[] = ['user' => 'root', 'fn' => 'WHM::getdomainowner', 'url' => $url, 'post' => false, 'q' => $q, 'auth' => $headers[0]];
            $owner = $world['domain_owners'][parse_url($url, PHP_URL_HOST)][$q['domain']] ?? null;

            return [json_encode(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['user' => $owner]]), 200, ''];
        }
        if (strpos($url, '/json-api/accountsummary?') !== false) {
            // WHM's own call (lane B): the account's login shell.
            $calls[] = ['user' => $q['user'], 'fn' => 'WHM::accountsummary', 'url' => $url, 'post' => false, 'q' => $q, 'auth' => $headers[0]];
            if ($world['down']) return [false, 0, 'Connection timed out'];

            return [json_encode(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['acct' => [['user' => $q['user'], 'shell' => $world['shells'][$q['user']] ?? '/bin/bash',
                'owner' => $world['owners'][$q['user']] ?? 'root', 'domain' => $world['acct_domains'][$q['user']] ?? '']]]]), 200, ''];
        }
        $fn = $q['cpanel_module'] . '::' . $q['cpanel_function'];
        $calls[] = ['user' => $q['cpanel_user'], 'fn' => $fn, 'url' => $url, 'post' => $body !== null, 'q' => $q, 'auth' => $headers[0]];
        if ($world['down']) return [false, 0, 'Connection timed out'];
        if ($body !== null && $world['post_fails'] === 'refused') return ['', 401, ''];
        if ($body !== null && $world['post_fails'] === 'timeout') return [false, 0, 'Operation timed out'];
        if ($world['deny'] === $fn) return [json_encode(['metadata' => ['result' => 0, 'reason' => 'Unknown function']]), 200, ''];
        $userHome = '/home/' . $q['cpanel_user'];
        $answer = null;
        $site = $sites[$q['cpanel_user']] ?? null;
        $setting = in_array($fn, ['LangPHP::php_set_vhost_versions', 'LangPHP::php_ini_set_user_basic_directives', 'SSL::toggle_ssl_redirect_for_domains',
            'PassengerApps::enable_application', 'PassengerApps::disable_application', 'PassengerApps::ensure_deps', 'SSL::start_autossl_check', 'Mysql::repair_database', 'Mysql::set_password'], true);
        if ($setting && $world['crash'] === 'before') throw new \RuntimeException('the request died before the change reached the server');
        $helperError = null;
        if ($q['cpanel_module'] === 'SahdevHelper') {
            // The root helper as server-helper/ behaves: the username must be the caller's, owners only go to the user and back by its record.
            $hw = &$world['helper'];
            $u = $q['cpanel_user'];
            $rel = (string) ($q['path'] ?? '');
            $givable = static function ($e) { return preg_match('/^(root|nobody):/', $e['owner']) === 1 && empty($e['special']); };
            $entry = static function ($p, $e) use ($u, $givable) { return ['path' => $p, 'type' => $e['type'], 'owner' => $e['owner'], 'mode' => $e['mode'], 'to' => $givable($e) ? "$u:$u" : '']; };
            if (!$hw['installed']) {
                $helperError = 'Failed to load module “SahdevHelper”: Can’t locate Cpanel/API/SahdevHelper.pm in @INC';
            } elseif (($q['user'] ?? '') !== $u) {
                $helperError = "The cPanel username is required, and it must be this account's own.";
            } elseif ($hw['fail'] === $q['cpanel_function']) {
                $helperError = 'The root helper did not answer.';
            } else {
                switch ($q['cpanel_function']) {
                    case 'about':
                        $ship = \SahdevCloud\Lib\AccountHelper::shipped();
                        if (isset($hw['v'])) { // installed from WHMCS (6.9.43): its own version and files, and whether it holds an owner key
                            $answer = ['version' => $hw['v'], 'admin' => $hw['admin'], 'uapi' => $hw['uapi'], 'owner' => $hw['owner_key'] !== null ? 1 : 0];
                            break;
                        }
                        $answer = ['version' => $hw['old'] ? '0.9.0' : $ship['version'], 'admin' => $hw['old'] ? str_repeat('0', 64) : $ship['admin'], 'uapi' => $ship['uapi']];
                        break;
                    case 'logs':
                        $answer = ['lines' => array_map(static function ($t) { return ['source' => '/usr/local/apache/logs/error_log', 'text' => $t]; }, $hw['logs']), 'modsec' => count(preg_grep('/ModSecurity/', $hw['logs']))];
                        break;
                    case 'mail':
                        $answer = ['lines' => $hw['mail']];
                        break;
                    case 'limits':
                        $answer = $hw['limits'] === null ? ['available' => 0, 'text' => ''] : ['available' => 1, 'text' => $hw['limits']];
                        break;
                    case 'procs':
                        $answer = ['procs' => array_values($hw['procs']), 'more' => 0];
                        break;
                    case 'owners':
                        if ($rel === '') {
                            $answer = ['entries' => [], 'more' => 0, 'roots' => ['public_html']];
                            foreach ($hw['owners'] as $p => $e) {
                                if (strpos($e['owner'], $u . ':') !== 0) $answer['entries'][] = $entry($p, $e);
                            }
                        } elseif (isset($hw['owners'][$rel])) {
                            $answer = ['entry' => $entry($rel, $hw['owners'][$rel])];
                        } else {
                            $helperError = "Could not open $rel: No such file or directory";
                        }
                        break;
                    case 'handback':
                        $e = $hw['owners'][$rel] ?? null;
                        if (!$e || !$givable($e)) { $helperError = 'Only files and folders of root or nobody without setuid or setgid are given back.'; break; }
                        $hw['journal'][] = ['path' => $rel, 'owner' => $e['owner']];
                        if (!$world['drop_write']) $hw['owners'][$rel]['owner'] = "$u:$u";
                        $answer = ['path' => $rel, 'before' => $e['owner'], 'after' => "$u:$u"];
                        break;
                    case 'restore':
                        $e = $hw['owners'][$rel] ?? null;
                        $found = null;
                        foreach ($hw['journal'] as $i => $r) {
                            if ($r['path'] === $rel) $found = $i;
                        }
                        if (!$e || strpos($e['owner'], $u . ':') !== 0) { $helperError = "$rel is not the account's now, so there is nothing to undo."; break; }
                        if ($found === null) { $helperError = "The helper did not give $rel back in the last 48 hours, so it does not take it."; break; }
                        $hw['owners'][$rel]['owner'] = $hw['journal'][$found]['owner'];
                        array_splice($hw['journal'], $found, 1);
                        $answer = ['path' => $rel, 'after' => $hw['owners'][$rel]['owner']];
                        break;
                    case 'stop':
                        $key = ($q['pid'] ?? '') . ':' . ($q['start'] ?? '');
                        if (!isset($hw['procs'][$key])) { $helperError = 'No such process.'; break; }
                        unset($hw['procs'][$key]);
                        $answer = ['pid' => (int) $q['pid'], 'stopped' => 'TERM'];
                        break;
                    case 'selftest':
                        if (($q['step'] ?? '') === 'make') {
                            $hw['owners']['public_html/.sahdev-helper-test'] = ['type' => 'file', 'owner' => 'root:root', 'mode' => '644'];
                            $answer = ['path' => 'public_html/.sahdev-helper-test', 'owner' => 'root:root'];
                        } elseif (($q['step'] ?? '') === 'clean') {
                            unset($hw['owners']['public_html/.sahdev-helper-test']);
                            $answer = ['path' => 'public_html/.sahdev-helper-test', 'removed' => 1];
                        } else {
                            $helperError = 'Unknown test step.';
                        }
                        break;
                    case 'update': // as Helper's UPDATE: files named in the manifest, a newer version only (its signature check is test_root_helper.pl's)
                        $m = json_decode((string) base64_decode(strtr(explode('.', (string) ($q['manifest'] ?? ''))[0], '-_', '+/')), true);
                        $got = [];
                        foreach (['Helper' => 'admin', 'Helper.conf' => 'conf', 'SahdevHelper.pm' => 'uapi'] as $name => $field) {
                            $got[$name] = hash('sha256', (string) @gzdecode((string) base64_decode((string) ($q[$field] ?? ''))));
                        }
                        if (!is_array($m) || ($m['kind'] ?? '') !== 'helper' || $got != $m['files']) { $helperError = 'Helper is not the one the release signed.'; break; }
                        if (!isset($hw['v']) || version_compare($m['version'], $hw['v'], '<=')) { $helperError = 'Only a newer helper is installed.'; break; }
                        $answer = ['version' => $m['version'], 'was' => $hw['v']];
                        if (empty($hw['ignore_update'])) { $hw['v'] = $m['version']; $hw['admin'] = $got['Helper']; $hw['uapi'] = $got['SahdevHelper.pm']; }
                        break;
                    case 'uninstall': // as Helper's UNINSTALL: an order made with the owner key, newer than the last, for at most an hour
                        $now = \SahdevCloud\Lib\AccountTransaction::$now ?? time();
                        if (!preg_match('/\A([0-9]{1,15})\.([0-9]{1,12})\.([0-9a-f]{64})\z/', (string) ($q['order'] ?? ''), $o)) { $helperError = 'Not a remove order.'; break; }
                        if (empty($hw['owner_key'])) { $helperError = 'This helper was installed by hand; run uninstall.sh as root.'; break; }
                        if (!hash_equals(hash_hmac('sha256', "uninstall:$o[1]:$o[2]", (string) hex2bin($hw['owner_key'])), $o[3])) { $helperError = 'The remove order is not signed by the WHMCS that installed this helper.'; break; }
                        if ((int) $o[2] < $now || (int) $o[2] > $now + 3600) { $helperError = 'The remove order expired.'; break; }
                        if ((int) $o[1] <= (int) ($hw['nonce'] ?? 0)) { $helperError = 'The remove order was used already.'; break; }
                        $hw['nonce'] = (int) $o[1];
                        $answer = ['removed' => 1, 'version' => $hw['v']];
                        $hw['installed'] = false; $hw['owner_key'] = null; $hw['v'] = null;
                        break;
                }
            }
            unset($hw);
        } elseif ($fn === 'DomainInfo::single_domain_data' && in_array($q['cpanel_user'], ['example.com' => ['alice'], 'other.example.net' => ['bob'], 'second.example.org' => ['carol'],
            'moved.example.net' => ['oldcopy', 'newhome'], 'lost.example.net' => ['oldcopy', 'elsewhere'], 'resold.example.net' => ['subuser'], 'resold2.example.net' => ['sub2'], 'proxied.example.net' => ['carol']][$q['domain']] ?? [$q['cpanel_user']], true)) {
            // Like cPanel, an account answers only for its own domains.
            $answer = ['user' => $q['cpanel_user'], 'homedir' => $userHome, 'documentroot' => "$userHome/public_html", 'type' => $site['type'] ?? 'main_domain', 'servername' => $site['vhost'] ?? $q['domain']];
            if ($site && !empty($q['return_https_redirect_status'])) $answer += ['is_https_redirecting' => $site['https'], 'can_https_redirect' => $site['can_https']];
        } elseif ($fn === 'LangPHP::php_get_vhost_versions') {
            $answer = $site ? [['vhost' => $site['vhost'], 'version' => $site['version'], 'documentroot' => "$userHome/public_html", 'php_fpm' => 0]] : [];
        } elseif ($fn === 'LangPHP::php_get_installed_versions' && $site) {
            $answer = ['versions' => $site['versions']];
        } elseif ($fn === 'LangPHP::php_ini_get_user_basic_directives' && $site && ($q['type'] ?? '') === 'vhost' && ($q['vhost'] ?? '') === $site['vhost']) {
            $answer = ['directives' => []];
            foreach ($site['ini'] as $key => $value) $answer['directives'][] = ['key' => $key, 'value' => $value, 'type' => 'string', 'info' => 'about ' . $key];
        } elseif ($fn === 'LangPHP::php_set_vhost_versions' && $site && $q['vhost'] === $site['vhost'] && in_array($q['version'], $site['versions'], true)) {
            if (!$world['drop_write']) $sites[$q['cpanel_user']]['version'] = $q['version'];
            $answer = ['vhosts' => [$q['vhost']]];
        } elseif ($fn === 'LangPHP::php_ini_set_user_basic_directives' && $site && ($q['type'] ?? '') === 'vhost' && $q['vhost'] === $site['vhost']) {
            list($key, $value) = explode(':', $q['directive'], 2);
            // A host that caps PHP memory stores its cap when more is asked for.
            if (!$world['drop_write']) $sites[$q['cpanel_user']]['ini'][$key] = $key === 'memory_limit' && $world['memory_cap'] !== '' && (int) $value > (int) $world['memory_cap'] ? $world['memory_cap'] : $value;
            $answer = [];
        } elseif ($fn === 'SSL::toggle_ssl_redirect_for_domains' && $site && in_array($site['vhost'], explode(',', $q['domains']), true)) {
            if (!$world['drop_write']) $sites[$q['cpanel_user']]['https'] = (int) $q['state'];
            $answer = explode(',', $q['domains']);
        } elseif ($fn === 'Stats::get_site_errors' && $site) {
            $answer = $site['errors'];
        } elseif ($fn === 'Fileman::get_file_content') {
            $path = $q['dir'] . '/' . $q['file'];
            if (strpos($path, $userHome . '/') === 0 && isset($files[$path])) {
                $asked = ($q['from_charset'] ?? '') === 'ISO-8859-1' && !$world['ignore_charset'];
                $answer = ['content' => $asked ? mb_convert_encoding($files[$path], 'UTF-8', 'ISO-8859-1') : mb_convert_encoding($files[$path], 'UTF-8', 'UTF-8'), 'dir' => $q['dir'], 'filename' => $q['file']];
            }
        } elseif ($fn === 'Fileman::save_file_content') {
            $path = $q['dir'] . '/' . $q['file'];
            if ($world['crash'] === 'before') throw new \RuntimeException('the request died before the change reached the server');
            $known = $q['dir'] === $userHome || array_filter(array_keys($files), static function ($p) use ($q) { return strpos($p, rtrim($q['dir'], '/') . '/') === 0; });
            if ($world['no_mkdir'] && !$known) {
                $path = ''; // this server does not make a missing folder
            }
            if (strpos($path, $userHome . '/') === 0 && !$world['drop_write']) {
                $bytes = mb_convert_encoding($q['content'], 'ISO-8859-1', 'UTF-8');
                if ($world['mangle'] > 0) { $world['mangle']--; $bytes = str_replace("\r\n", "\n", $bytes) . "\n"; }
                $files[$path] = $bytes;
            }
            if ($world['crash'] === 'after') throw new \RuntimeException('the request died after the change reached the server');
            $answer = $path === '' ? null : ['path' => $path, 'from_charset' => 'UTF-8', 'to_charset' => 'ISO-8859-1'];
        } elseif ($fn === 'Fileman::list_files') {
            // A folder exists when it is the home folder or holds a file.
            $dir = rtrim($q['dir'], '/');
            $names = [];
            foreach (array_keys($files) as $p) {
                if (strpos($p, $dir . '/') === 0) {
                    $rest = substr($p, strlen($dir) + 1);
                    $names[explode('/', $rest)[0]] = strpos($rest, '/') !== false ? 'dir' : 'file';
                }
            }
            if (strpos($dir . '/', $userHome . '/') === 0 && ($names || $dir === $userHome)) {
                $answer = [];
                foreach ($names as $n => $type) $answer[] = ['file' => $n, 'type' => $type, 'nicemode' => '0644'];
            }
        } elseif ($fn === 'Fileman::delete_file') {
            unset($files[$q['path']]);
            $answer = ['path' => $q['path']];
        } elseif ($fn === 'Fileman::get_file_information') {
            $answer = isset($files[$q['path']]) && strpos($q['path'], $userHome . '/') === 0 ? ['exists' => 1, 'type' => 'file', 'size' => strlen($files[$q['path']]), 'mtime' => time(), 'path' => $q['path']] : null;
        } elseif ($fn === 'PassengerApps::list_applications' && $site) {
            $answer = $site['apps'];
        } elseif (($fn === 'PassengerApps::enable_application' || $fn === 'PassengerApps::disable_application') && $site && isset($site['apps'][$q['name']])) {
            if (!$world['drop_write']) $sites[$q['cpanel_user']]['apps'][$q['name']]['enabled'] = $fn === 'PassengerApps::enable_application' ? 1 : 0;
            $sites[$q['cpanel_user']]['acted'][] = $fn;
            $answer = [];
        } elseif ($fn === 'PassengerApps::ensure_deps' && $site && $q['type'] === 'npm' && strpos($q['app_path'] . '/', $userHome . '/') === 0) {
            $sites[$q['cpanel_user']]['acted'][] = $fn . ' ' . $q['app_path'];
            $answer = ['task_id' => '00000000/abc', 'sse_url' => '/sse/UserTasks/00000000_abc/ensure_deps.log'];
        } elseif ($fn === 'SSL::installed_hosts' && $site) {
            $answer = [['servername' => $site['vhost'], 'certificate' => ['domains' => [$site['vhost']], 'not_after' => $site['cert_until'], 'is_self_signed' => 0]]];
        } elseif ($fn === 'SSL::start_autossl_check' && $site) {
            $sites[$q['cpanel_user']]['acted'][] = $fn;
            $answer = [];
        } elseif ($fn === 'Mysql::list_databases' && $site) {
            $answer = array_map(static function ($d) use ($site) { return ['database' => $d, 'disk_usage' => 1024, 'users' => $site['db_users'][$d] ?? []]; }, $site['dbs']);
        } elseif ($fn === 'Mysql::repair_database' && $site && in_array($q['name'], $site['dbs'], true)) {
            $sites[$q['cpanel_user']]['acted'][] = $fn . ' ' . $q['name'];
            $answer = [['table' => 'wp_options', 'msg_type' => 'status', 'msg_text' => 'OK'], ['table' => 'wp_posts', 'msg_type' => 'status', 'msg_text' => 'OK']];
        } elseif ($fn === 'Mysql::set_password' && $site && $body !== null) {
            // The fake keeps each database user's password, so the site check can compare it with wp-config.php.
            $sites[$q['cpanel_user']]['acted'][] = $fn . ' ' . $q['user'];
            $sites[$q['cpanel_user']]['db_pass'][$q['user']] = $q['password'];
            $answer = [];
        }
        if ($setting && $world['crash'] === 'after') throw new \RuntimeException('the request died after the change reached the server');
        $uapi = $helperError !== null ? ['status' => 0, 'errors' => [$helperError], 'data' => null]
            : ($answer === null ? ['status' => 0, 'errors' => ['That is not available on this account.'], 'data' => null] : ['status' => 1, 'errors' => null, 'data' => $answer]);

        return [json_encode(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['uapi' => $uapi]]), 200, ''];
    };
    $site = 200;
    $page = '<html>fine</html>';
    T::$http = static function ($url) use (&$site, &$page) { return [$site, $page]; };
    T::$now = 1800000000;
    $posts = static function () use (&$calls) { return array_values(array_filter($calls, static function ($c) { return $c['post']; })); };
    $row = static function ($id) { return DB::table(T::TABLE)->where('id', $id)->first(); };
    $ht = "$home/public_html/.htaccess";
    $fixed = "RewriteEngine On\n# fixed by Sahdev\n";
    $change = ['dir' => "$home/public_html", 'file' => '.htaccess', 'after' => $fixed, 'label' => 'Take the broken line out of .htaccess', 'url' => 'https://example.com/', 'source' => 'ticket', 'source_id' => 77, 'by' => 'admin 1'];

    // 1. Storage is created by the class itself, and a second call changes nothing.
    T::ensureSchema(); T::ensureSchema();
    expect(DB::schema()->hasTable(T::TABLE) && DB::schema()->hasTable(T::SERVERS), 'Both tables are created');

    // 2. The gateway: a closed list of changes, sent once, as a POST.
    $alice = G::byDomain('example.com') + ['homedir' => $home];
    $calls = []; // 6.9.44: byDomain asks cPanel which account holds the site (one read)
    foreach ([['Fileman', 'upload_files'], ['Mysql', 'delete_database'], ['Email', 'delete_pop'], ['Fileman', 'get_file_content']] as $f) {
        expect(G::change($alice, $f[0], $f[1], [])['stage'] === 'refused', 'Not on the list of changes, refused: ' . $f[1]);
    }
    expect(G::change($alice, 'Fileman', 'delete_file', ['path' => $ht])['stage'] === 'refused' && G::change($alice, 'Fileman', 'delete_file', ['path' => "$home/public_html"])['stage'] === 'refused',
        'Deleting is refused for everything but the server test file');
    expect(G::uapi($alice, 'Fileman', 'save_file_content', ['dir' => $home, 'file' => 'x'])['stage'] === 'refused' && $calls === [], 'A change cannot go out as a read, and nothing was sent so far');
    $bytes = "a\r\nb\n\xC3\xA9 \xE9\xFF\x00\x80 end";
    expect(G::filePut($alice, $home, 'notes.txt', $bytes)['ok'] && $files["$home/notes.txt"] === $bytes, 'The server holds exactly the bytes that were sent');
    expect(G::fileGet($alice, $home, 'notes.txt')['bytes'] === $bytes, 'And reading gives exactly those bytes back');
    $p = $posts();
    expect(count($p) === 1 && $p[0]['url'] === 'https://web1.example.net:2087/json-api/uapi_cpanel' && $p[0]['user'] === 'alice', 'A change is a POST: nothing of it is in the URL: ' . $p[0]['url']);
    $calls = []; $world['post_fails'] = 'timeout';
    expect(!G::filePut($alice, $home, 'notes.txt', 'x')['ok'] && count($posts()) === 1, 'A change that got no answer is not sent a second time');
    $calls = []; $world['post_fails'] = 'refused';
    G::filePut($alice, $home, 'notes.txt', 'x');
    expect(count($posts()) > 1 && $files["$home/notes.txt"] === $bytes, 'A login WHM refused outright lets the next login try (nothing ran)');
    $world['post_fails'] = ''; unset($files["$home/notes.txt"]);
    expect(!G::fileGet($alice, $home, 'missing.txt')['ok'], 'A missing file is an error, not an empty file');

    // 3. Refused before anything is sent.
    $calls = [];
    expect(T::run($alice, $change)['message'] === 'This server has not passed "Test this server" yet, so nothing was changed.' && $calls === [], 'No change on a server that has not passed the test');
    DB::table(T::SERVERS)->insert(['server_id' => 1, 'passed' => 1, 'tested_at' => T::$now]);
    foreach ([['dir' => '/home/bob/public_html'], ['dir' => "$home/../bob"], ['dir' => '/etc'], ['file' => '../x'], ['file' => 'a/b'], ['file' => ''], ['after' => str_repeat('x', T::MAX_BYTES + 1)], ['url' => ''], ['url' => 'file:///etc/hosts']] as $bad) {
        $r = T::run($alice, $bad + $change);
        expect($r['status'] === 'refused' && $r['id'] === 0, 'Refused: ' . json_encode(array_keys($bad)) . ' ' . $r['message']);
    }
    expect($calls === [] && !DB::table(T::TABLE)->first(), 'None of those sent anything or wrote a journal line');
    $r = T::run($alice, ['expect' => hash('sha256', 'an older version')] + $change);
    expect($r['status'] === 'refused' && strpos($r['message'], 'changed since Sahdev looked') !== false && $files[$ht] === $original && $posts() === [], 'A file that changed since the look is not overwritten');
    expect(T::run($alice, ['after' => $original] + $change)['status'] === 'refused' && $posts() === [], 'Nothing to change: nothing sent');

    // 4. A change that is kept.
    $calls = [];
    $r = T::run($alice, ['expect' => hash('sha256', $original)] + $change);
    $j = $row($r['id']);
    expect($r['ok'] && $r['status'] === 'kept' && $files[$ht] === $fixed, 'The change is made and kept: ' . $r['message']);
    expect((int) $j->undo_until === T::$now + 48 * 3600 && $j->source === 'ticket' && (int) $j->source_id === 77 && $j->approved_by === 'admin 1' && (int) $j->client_id === 1,
        'The journal line says who, for which ticket, and until when it can be undone');
    expect(array_column($calls, 'fn') === ['Fileman::get_file_content', 'Fileman::save_file_content', 'Fileman::get_file_content'] && array_unique(array_column($calls, 'user')) === ['alice'],
        'Read, one change, read back; all as the customer\'s own user');
    $text = json_encode($j) . json_encode($r);
    expect(strpos($text, 'not-a-real-secret-9') === false && strpos($text, 'fixed by Sahdev') === false && strpos($text, 'fake-token-for-tests') === false, 'No file content and no key in the journal or the answer');
    expect(strpos((string) $j->before_state, 'not-a-real-secret-9') === false && strlen((string) $j->before_state) > 20, 'The saved copy is stored, not as plain text');

    // 5. Undo on request, and its limits.
    $files[$ht] = $fixed . "# the customer edited this later\n";
    $u = T::undo($r['id'], 'admin 2');
    expect(!$u['ok'] && strpos($u['message'], 'changed again') !== false && $row($r['id'])->status === 'kept', 'Undo does not overwrite newer work: ' . $u['message']);
    $files[$ht] = $fixed;
    T::$now += 47 * 3600;
    $u = T::undo($r['id'], 'admin 2');
    expect($u['ok'] && $u['status'] === 'undone' && $files[$ht] === $original && $row($r['id'])->before_state === null, 'At hour 47 undo puts the exact original back and the saved copy goes');
    expect(!T::undo($r['id'], 'admin 2')['ok'] && !T::undo(999, 'admin 2')['ok'], 'A change is undone once; an unknown number is refused');
    $r = T::run($alice, $change);
    T::$now += 49 * 3600;
    T::cron();
    $j = $row($r['id']);
    expect($j->status === 'closed' && $j->before_state === null && !T::undo($r['id'], 'admin 2')['ok'] && $files[$ht] === $fixed, 'After 48 hours the copy is deleted and undo is closed');
    $files[$ht] = $original;

    // 6. The site answers worse after the change: undone by itself.
    $seen = 0;
    T::$http = static function () use (&$seen) { return $seen++ === 0 ? [200, 'fine'] : [500, 'Internal Server Error']; };
    $r = T::run($alice, $change);
    $j = $row($r['id']);
    expect(!$r['ok'] && $r['status'] === 'undone' && $files[$ht] === $original && $j->before_state === null && (int) $j->check_before === 4 && (int) $j->check_after === 1,
        'A change that breaks the site is undone at once: ' . $r['message']);
    T::$http = static function ($url) use (&$site, &$page) { return [$site, $page]; };
    $site = 500;
    expect(T::run($alice, $change)['status'] === 'kept', 'A site that was already broken and is no worse keeps the change');
    $files[$ht] = $original; $site = 200;
    DB::table(T::TABLE)->where('status', 'kept')->update(['status' => 'closed']);

    // 7. A server that does not do what it says.
    $world['drop_write'] = true;
    $r = T::run($alice, $change);
    expect($r['status'] === 'failed' && $files[$ht] === $original && $row($r['id'])->before_state === null, 'The server says yes but writes nothing: reported, nothing changed');
    $world['drop_write'] = false; $world['mangle'] = 1;
    $r = T::run($alice, ['after' => "line\r\nline\r\n"] + $change);
    expect($r['status'] === 'failed' && $files[$ht] === $original && strpos(json_encode($r['steps']), 'first difference at byte') !== false, 'The server altered the bytes: the original is put back: ' . $r['message']);
    $world['mangle'] = 2;
    $r = T::run($alice, ['after' => "line\r\nline\r\n"] + $change);
    $j = $row($r['id']);
    expect($r['status'] === 'stuck' && $j->before_state !== null && strpos($r['message'], 'a person must look') !== false, 'When even the original cannot be put back, a person is asked and the copy is kept');
    expect(strpos(T::run($alice, $change)['message'], 'needs a person first') !== false, 'That file is not changed again until a person looked');
    DB::table(T::TABLE)->where('id', $r['id'])->update(['status' => 'closed']);
    $files[$ht] = $original;

    // 8. Interrupted: the journal line is there before the change, and the cron finishes it.
    $world['crash'] = 'before';
    try { T::run($alice, $change); expect(false, 'the crash must surface'); } catch (\RuntimeException $e) { expect(true, 'crash'); }
    $open = DB::table(T::TABLE)->where('status', 'open')->first();
    expect($open !== null && $files[$ht] === $original, 'The journal line existed before the change was sent');
    $world['crash'] = '';
    expect(strpos(T::run($alice, $change)['message'], 'not finished yet') !== false, 'One change at a time on an account');
    T::cron();
    expect($row($open->id)->status === 'open', 'A line younger than two minutes is left alone (it may still be running)');
    T::$now += 300;
    T::cron();
    expect($row($open->id)->status === 'failed' && $row($open->id)->before_state === null, 'Interrupted before the server: closed as "nothing was changed"');

    $world['crash'] = 'after';
    try { T::run($alice, $change); } catch (\RuntimeException $e) { }
    $world['crash'] = '';
    $open = DB::table(T::TABLE)->where('status', 'open')->first();
    expect($files[$ht] === $fixed && $open !== null, 'Interrupted after the server took the change: the line is still open');
    T::$now += 300; $world['down'] = true;
    T::cron();
    expect($row($open->id)->status === 'open', 'While the server does not answer the line waits');
    $world['down'] = false;
    T::cron();
    $k = $row($open->id);
    $ok = ($k->status === 'kept' && (int) $k->recheck_at > 0);
    echo ($ok ? 'PASS' : 'FAIL') . " r72 an interrupted change kept by the cron books its second look (status=" . $k->status . " recheck_at=" . (int) $k->recheck_at . ")\n";
    $fails = $ok ? 0 : 1;

    // r55: the restart switched the app off and cPanel refuses to switch it on again.
    DB::table(T::TABLE)->where('id', $open->id)->update(['status' => 'closed']);
    $whm = S::$curl;
    $enables = 0;
    S::$curl = static function ($url, $headers, $body = null) use ($whm, &$enables) {
        if ($body !== null && strpos($body, 'enable_application') !== false) {
            $enables++;
            return [json_encode(['metadata' => ['result' => 1], 'data' => ['uapi' => ['status' => 0, 'errors' => ['simulated cPanel error'], 'data' => null]]]), 200, ''];
        }
        return $whm($url, $headers, $body);
    };
    $r = T::act($alice, ['kind' => 'node_restart', 'app' => 'shop', 'label' => 'Restart the app', 'url' => 'https://example.com/', 'source' => 'ticket', 'source_id' => 77, 'by' => 'admin 1']);
    $j = $row($r['id']);
    $ok = $r['status'] === 'stuck' && $j->status === 'stuck' && $enables === 2 && $sites['alice']['apps']['shop']['enabled'] === 0
        && stripos($r['message'], 'nothing was done') === false && strpos($r['message'], 'The app is off now') !== false;
    echo ($ok ? 'PASS' : 'FAIL') . " r55 a failed switch-on is tried again and recorded as the app being off: " . $r['status'] . ' | ' . $r['message'] . "\n";
    $fails += $ok ? 0 : 1;
    S::$curl = $whm;

    // r53: a client with more than 50 active services still gets the site's own service first.
    for ($i = 1; $i <= 55; $i++) {
        DB::$db->exec("INSERT INTO tblhosting (id,userid,domain,username,domainstatus,server) VALUES (" . (100 + $i) . ",9,'" . ($i === 55 ? 'target.example.com' : "site$i.example.com") . "','user$i','Active',1)");
    }
    $first = G::candidates('target.example.com', 9)[0]['service_id'] ?? null;
    $ok = (int) $first === 155;
    echo ($ok ? 'PASS' : 'FAIL') . " r53 the exact-domain service is the first candidate among 55 (got " . var_export($first, true) . ")\n";
    $fails += $ok ? 0 : 1;

    // r58, r60, r59: DomainWatch, no registrar call (record, change and ymd only).
    $DW = \SahdevCloud\Lib\DomainWatch::class;
    DB::$db->exec('CREATE TABLE ' . $DW::TABLE . ' (id INTEGER PRIMARY KEY, domain_id INTEGER, domain TEXT, client_id INTEGER, invoice_id INTEGER, kind TEXT, reason TEXT, evidence TEXT, status TEXT, note TEXT, history TEXT,'
        . ' first_seen_at TEXT, last_seen_at TEXT, problem_now INTEGER, rev INTEGER, pushed_rev INTEGER, changed_by TEXT, changed_at TEXT, created_at TEXT, updated_at TEXT)');
    DB::$db->exec('INSERT INTO ' . $DW::TABLE . " (id, domain_id, domain, client_id, invoice_id, kind, reason, evidence, status, history, problem_now, rev, pushed_rev) VALUES (7, 10, 'example.com', 1, 5, 'renew', 'whmcs_pending', '{\"x\":1}', 'investigate', '[]', 1, 1, 1)");
    $call = static function ($name, ...$args) use ($DW) { $m = new \ReflectionMethod($DW, $name); $m->setAccessible(true); return $m->invoke(null, ...$args); };
    $call('record', ['domain_id' => 10, 'domain' => 'example.com', 'client_id' => 2, 'invoice_id' => 5, 'kind' => 'renew', 'reason' => 'whmcs_pending'], ['x' => 1], time(), time());
    $w = DB::table($DW::TABLE)->where('id', 7)->first();
    $ok = (int) $w->client_id === 2 && (int) $w->rev === 2;
    echo ($ok ? 'PASS' : 'FAIL') . " r58 a domain moved to another client follows it (client_id=" . $w->client_id . " rev=" . $w->rev . ")\n";
    $fails += $ok ? 0 : 1;
    // rev 2 is not in Cloud yet (pushed_rev 1): a portal change must not mark it pushed.
    $call('change', $w, ['status' => 'resolved'], 'x (portal)', 'Marked Resolved', false);
    $w = DB::table($DW::TABLE)->where('id', 7)->first();
    $ok = (int) $w->rev === 3 && (int) $w->pushed_rev === 1;
    $call('change', $w, ['note' => 'n'], 'staff', 'Note: n', true);
    DB::table($DW::TABLE)->where('id', 7)->update(['pushed_rev' => 4]);
    $call('change', DB::table($DW::TABLE)->where('id', 7)->first(), ['status' => 'investigate'], 'x (portal)', 'Marked Investigate', false);
    $w = DB::table($DW::TABLE)->where('id', 7)->first();
    $ok = $ok && (int) $w->rev === 5 && (int) $w->pushed_rev === 5;
    echo ($ok ? 'PASS' : 'FAIL') . " r60 a portal change marks only an already pushed entry as pushed (rev=" . $w->rev . " pushed_rev=" . $w->pushed_rev . ")\n";
    $fails += $ok ? 0 : 1;
    $got = [$call('ymd', '01/12/2027'), $call('ymd', '13/03/2027'), $call('ymd', '31/02/2027'), $call('ymd', '2027-03-01'), $call('ymd', '0000-00-00')];
    $ok = $got === ['2027-12-01', '2027-03-13', null, '2027-03-01', null];
    echo ($ok ? 'PASS' : 'FAIL') . " r59 slash dates are read day/month: " . json_encode($got) . "\n";
    $fails += $ok ? 0 : 1;

    // r55 at the gateway: switch-on tried twice, then stage "off".
    $sent = [];
    S::$curl = static function ($url, $headers, $body = null) use (&$sent) {
        parse_str((string) $body, $q);
        $sent[] = $fn = (string) ($q['cpanel_function'] ?? '?');
        $uapi = $fn === 'disable_application' ? ['status' => 1, 'errors' => null, 'data' => null] : ['status' => 0, 'errors' => ['simulated cPanel error'], 'data' => null];
        return [json_encode(['metadata' => ['result' => 1], 'data' => ['uapi' => $uapi]]), 200, ''];
    };
    $g = G::act($alice, ['kind' => 'node_restart', 'app' => 'shop']);
    $ok = $sent === ['disable_application', 'enable_application', 'enable_application'] && !$g['ok'] && $g['stage'] === 'off';
    echo ($ok ? 'PASS' : 'FAIL') . " r55 gateway: " . implode(',', $sent) . ' stage=' . $g['stage'] . "\n";
    $fails += $ok ? 0 : 1;
    S::$curl = $whm;
    exit($fails ? 1 : 0);
}
