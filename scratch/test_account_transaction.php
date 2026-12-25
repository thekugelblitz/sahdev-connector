<?php
/**
 * Account changes (lib/AccountTransaction.php and the change side of lib/AccountGateway.php), offline:
 * ServerTelemetryService::$curl plays WHM and keeps the account's files in memory, so no server is contacted.
 * Covers the closed list of changes, exact bytes, the journal line before the change, read-back, the site check,
 * undo by itself and on request, the 48 hours, interrupted changes finished by the cron, and "Test this server".
 *
 *   php scratch/test_account_transaction.php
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
    expect($row($open->id)->status === 'kept' && (int) $row($open->id)->undo_until === T::$now + 48 * 3600, 'Then the check is made up for and the change is kept');
    expect(T::undo($open->id, 'admin 1')['ok'] && $files[$ht] === $original, 'And it can still be undone');

    $world['crash'] = 'after';
    try { T::run($alice, $change); } catch (\RuntimeException $e) { }
    $world['crash'] = ''; $site = 503; T::$now += 300;
    $open = DB::table(T::TABLE)->where('status', 'open')->first();
    T::cron();
    expect($row($open->id)->status === 'undone' && $files[$ht] === $original, 'Interrupted, and the site answers worse: the cron undoes it');
    $site = 200;

    $world['crash'] = 'after';
    try { T::run($alice, $change); } catch (\RuntimeException $e) { }
    $world['crash'] = ''; T::$now += 300;
    $open = DB::table(T::TABLE)->where('status', 'open')->first();
    $files[$ht] = "something else entirely\n";
    T::cron();
    expect($row($open->id)->status === 'stuck' && $files[$ht] === "something else entirely\n" && $row($open->id)->before_state !== null, 'Neither old nor new: Sahdev does not touch the file, keeps the copy and asks a person');
    DB::table(T::TABLE)->where('id', $open->id)->update(['status' => 'closed']);
    $files[$ht] = $original;

    $world['crash'] = 'after';
    try { T::run($alice, $change); } catch (\RuntimeException $e) { }
    $world['crash'] = ''; $world['down'] = true; T::$now += T::GIVE_UP_AFTER + 300;
    $open = DB::table(T::TABLE)->where('status', 'open')->first();
    T::cron();
    expect($row($open->id)->status === 'stuck', 'A server silent for a day: a person is asked');
    DB::table(T::TABLE)->where('id', $open->id)->update(['status' => 'closed']);
    $world['down'] = false; $files[$ht] = $original;

    // An undo that was interrupted.
    $r = T::run($alice, $change);
    $world['crash'] = 'before';
    try { T::undo($r['id'], 'admin 1'); } catch (\RuntimeException $e) { }
    $world['crash'] = ''; T::$now += 300;
    expect($row($r['id'])->status === 'undoing' && $files[$ht] === $fixed, 'An undo writes its journal mark first');
    T::cron();
    expect($row($r['id'])->status === 'kept' && $row($r['id'])->before_state !== null, 'The undo never reached the server: the change counts as kept again');
    $world['crash'] = 'after';
    try { T::undo($r['id'], 'admin 1'); } catch (\RuntimeException $e) { }
    $world['crash'] = ''; T::$now += 300;
    T::cron();
    expect($row($r['id'])->status === 'undone' && $files[$ht] === $original && $row($r['id'])->before_state === null, 'The undo reached the server: the cron closes it as undone');

    // A service that ended, or moved, is not touched.
    $r = T::run($alice, $change);
    DB::$db->exec("UPDATE tblhosting SET username = 'alice9' WHERE id = 10");
    expect(!T::undo($r['id'], 'admin 1')['ok'] && $files[$ht] === $fixed, 'The account of the journal line is gone: no undo is sent anywhere else');
    DB::$db->exec("UPDATE tblhosting SET username = 'alice' WHERE id = 10");
    expect(T::undo($r['id'], 'admin 1')['ok'], 'undo with the service back');

    // 9. The site check.
    $answers = [[0, ''], [503, 'x'], [404, 'x'], [200, '<b>Fatal error</b>: Uncaught'], [200, 'Error establishing a database connection'], [200, 'hello'], [301, '']];
    $scores = [];
    foreach ($answers as $a) { T::$http = static function () use ($a) { return $a; }; $scores[] = T::probe('https://example.com/')['score']; }
    expect($scores === [0, 1, 2, 3, 3, 4, 4], 'No answer < server error < refused < a page showing an error < a page: ' . json_encode($scores));
    T::$http = static function ($url) use (&$site, &$page) { return [$site, $page]; };

    // 10. "Test this server".
    $calls = [];
    $t = T::selfTest('www.Second.example.org', 'admin 1');
    expect($t['passed'] && array_column($t['steps'], 'ok') === array_fill(0, 7, true), 'A good server passes all seven steps: ' . json_encode($t['steps']));
    expect(T::serverReady(2) && array_unique(array_column($calls, 'user')) === ['carol'] && !isset($files['/home/carol/' . G::SELFTEST_FILE]), 'Server 2 is ready; only the test account was used; the test file is gone');
    $touched = array_unique(array_map(static function ($c) { return $c['q']['dir'] . '/' . $c['q']['file']; }, array_filter($posts(), static function ($c) { return $c['fn'] === 'Fileman::save_file_content'; })));
    expect(array_values($touched) === ['/home/carol/' . G::SELFTEST_FILE], 'Only the test file was written: ' . json_encode($touched));
    expect(strpos(json_encode($t['trace']), 'fake-token-for-tests') === false && strpos(json_encode($t['trace']), 'Safe to delete') === false && strpos(json_encode($t['trace']), 'POST Fileman::save_file_content') !== false,
        'The list of calls names each change, without keys or content');
    expect(DB::table(T::TABLE)->where('source', 'selftest')->where('status', 'undone')->first() !== null && T::servers()[1]['passed'] && T::servers()[1]['server'] === 'Web 2', 'The test leaves journal lines, and the server shows as passed');

    $world['mangle'] = 99;
    $t = T::selfTest('second.example.org', 'admin 1');
    expect(!$t['passed'] && !T::serverReady(2) && strpos($t['steps'][1]['note'], 'first difference at byte') !== false && count($t['steps']) === 3, 'A server that alters bytes fails at the first write and is no longer ready: ' . json_encode($t['steps']));
    $world['mangle'] = 0; $world['ignore_charset'] = true;
    expect(!T::selfTest('second.example.org', 'admin 1')['passed'], 'A server that ignores the character set asked for fails too');
    $world['ignore_charset'] = false; $world['deny'] = 'Fileman::delete_file';
    $t = T::selfTest('second.example.org', 'admin 1');
    expect($t['passed'] && T::serverReady(2) && strpos($t['steps'][6]['note'], 'one small file stays') !== false, 'An older server that cannot delete still passes, and says which file stays');
    $world['deny'] = ''; $world['down'] = true;
    expect(!T::selfTest('second.example.org', 'admin 1')['passed'] && !T::serverReady(2), 'A server that does not answer does not pass');
    $world['down'] = false;
    expect(isset(T::selfTest('nobody.example.org', 'admin 1')['error']) && S::$trace === null, 'An unknown domain is said so, and the call list is switched off again');

    // 11. The staff page section.
    $render = new ReflectionMethod(\SahdevCloud\Lib\DiagnosticSettings::class, 'renderServerTest');
    $render->setAccessible(true);
    $escape = static function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $html = static function ($test) use ($render, $escape) { ob_start(); $render->invoke(null, $test, $escape); return ob_get_clean(); };
    $shown = $html(T::selfTest('second.example.org', 'admin 1'));
    expect(strpos($shown, 'Server web2.example.net passed') !== false && substr_count($shown, '<strong>OK</strong>') === 7 && strpos($shown, 'POST Fileman::save_file_content') !== false
        && strpos($shown, '<td>Web 2</td><td>Passed</td>') !== false && strpos($shown, 'fake-token-for-tests') === false, 'The page shows the result, each step, each call and the tested servers');
    $shown = $html(T::selfTest('"><script>alert(1)</script>', 'admin 1'));
    expect(strpos($shown, '<script>') === false && strpos($shown, 'alert-warning') !== false, 'What staff typed is escaped');
    expect(strpos($html(null), 'name="account_server_test"') !== false && strpos($html(null), 'name="account_server_test_domain"') !== false, 'Before a test: the box and its button');

    // 12. Settings: closed lists, read and set as the customer's own user.
    $ver = ['kind' => 'php_version', 'vhost' => 'example.com'];
    $mem = ['kind' => 'php_ini', 'vhost' => 'example.com', 'directive' => 'memory_limit'];
    $tls = ['kind' => 'https', 'domain' => 'example.com', 'domains' => 'example.com'];
    expect(G::settingAccepts($ver, 'ea-php81') && !G::settingAccepts($ver, 'ea-php81;x') && !G::settingAccepts($ver, '') && G::settingAccepts($mem, '256M') && G::settingAccepts($mem, '-1')
        && !G::settingAccepts($mem, '256MB') && !G::settingAccepts($mem, "256M\n") && !G::settingAccepts(['kind' => 'php_ini', 'directive' => 'disable_functions'], 'x')
        && G::settingAccepts($tls, '1') && !G::settingAccepts($tls, 'yes') && !G::settingAccepts(['kind' => 'file'], 'x'), 'Only known settings, and only values of the right form');
    expect(G::settingGet($alice, $ver)['bytes'] === 'ea-php74' && G::settingGet($alice, $mem)['bytes'] === '128M' && G::settingGet($alice, $tls)['bytes'] === '0', 'Each setting is read as text');
    expect(!G::settingGet($alice, ['kind' => 'php_ini', 'vhost' => 'example.com', 'directive' => 'max_input_vars'])['ok'] && !G::settingGet($alice, ['kind' => 'php_version', 'vhost' => 'other.example.net'])['ok']
        && G::settingGet($alice, ['kind' => 'cron'])['stage'] === 'refused', 'A setting the server does not list, another site, or an unknown kind is an error');
    $calls = [];
    expect(G::settingPut($alice, $mem, '1 gigabyte')['stage'] === 'refused' && G::settingPut($alice, ['kind' => 'php_ini', 'vhost' => 'example.com', 'directive' => 'auto_prepend_file'], '/tmp/x')['stage'] === 'refused' && $calls === [],
        'A value or a setting outside the list is refused before anything is sent');
    expect(G::settingPut($alice, $mem, '192M')['ok'] && $sites['alice']['ini']['memory_limit'] === '192M' && G::settingPut($alice, $mem, '128M')['ok'], 'A setting is set on the server');
    $p = $posts();
    expect(count($p) === 2 && $p[0]['fn'] === 'LangPHP::php_ini_set_user_basic_directives' && $p[0]['q']['directive'] === 'memory_limit:192M' && $p[0]['user'] === 'alice' && strpos($p[0]['url'], 'memory_limit') === false,
        'A setting change is a POST as the customer\'s own user');

    // 13. A setting changed as a transaction.
    $toPhp81 = ['kind' => 'php_version', 'vhost' => 'example.com', 'after' => 'ea-php81', 'label' => 'PHP version of example.com: ea-php74 to ea-php81', 'url' => 'http://example.com/', 'by' => 'admin 1'];
    $calls = []; $paused = T::$paused;
    $r = T::run($alice, $toPhp81 + ['expect' => hash('sha256', 'ea-php74')]);
    $j = $row($r['id']);
    expect($r['ok'] && $sites['alice']['version'] === 'ea-php81' && $j->kind === 'php_version' && $j->status === 'kept' && T::$paused - $paused === T::SETTLE_SECONDS,
        'A PHP version change is kept, after waiting for the web server to take it: ' . $r['message']);
    expect(array_column($calls, 'fn') === ['LangPHP::php_get_vhost_versions', 'LangPHP::php_set_vhost_versions', 'LangPHP::php_get_vhost_versions'], 'Read, one change, read back');
    expect(strpos(json_encode($r['steps']), 'ea-php74') !== false && strpos(json_encode($r['steps']), 'now ea-php81') !== false, 'The steps name the old and the new value');
    $u = T::undo($r['id'], 'admin 2');
    expect($u['ok'] && $sites['alice']['version'] === 'ea-php74' && strpos($u['message'], 'the setting is as it was') !== false, 'Undo sets the old version again: ' . $u['message']);

    $seen = 0;
    T::$http = static function () use (&$seen) { return $seen++ === 0 ? [200, 'fine'] : [500, 'Internal Server Error']; };
    $paused = T::$paused;
    $r = T::run($alice, $toPhp81);
    expect($r['status'] === 'undone' && $sites['alice']['version'] === 'ea-php74' && $seen === 3 && T::$paused - $paused === T::SETTLE_SECONDS + T::SECOND_LOOK_SECONDS,
        'The site answers worse on the new PHP version, twice: the old version is set again: ' . $r['message']);
    $seen = 0;
    T::$http = static function () use (&$seen) { return $seen++ === 1 ? [503, 'Service Unavailable'] : [200, 'fine']; };
    $r = T::run($alice, $toPhp81);
    expect($r['ok'] && $sites['alice']['version'] === 'ea-php81' && $seen === 3, 'One bad answer while the web server restarts does not undo a good change');
    T::$http = static function ($url) use (&$site, &$page) { return [$site, $page]; };
    expect(T::undo($r['id'], 'admin 1')['ok'], 'back to the old version');

    $toMemory = ['kind' => 'php_ini', 'vhost' => 'example.com', 'directive' => 'memory_limit', 'after' => '512M', 'label' => 'PHP memory_limit', 'url' => 'http://example.com/', 'by' => 'admin 1'];
    $world['memory_cap'] = '256M';
    $r = T::run($alice, $toMemory);
    expect($r['status'] === 'failed' && $sites['alice']['ini']['memory_limit'] === '128M' && strpos(json_encode($r['steps']), 'sent 512M, read back 256M') !== false,
        'The server stores another value than asked: the old value is set again, and the steps say what came back');
    $world['memory_cap'] = '';
    $sites['alice']['ini']['memory_limit'] = 'unlimited';
    $calls = [];
    $r = T::run($alice, $toMemory);
    expect($r['status'] === 'refused' && $posts() === [] && strpos($r['message'], 'could not put back') !== false, 'A value Sahdev could not set again is never replaced: ' . $r['message']);
    $sites['alice']['ini']['memory_limit'] = '128M';
    expect(T::run($alice, $toMemory + ['expect' => hash('sha256', '64M')])['status'] === 'refused' && T::run($alice, ['after' => '128M'] + $toMemory)['status'] === 'refused' && $sites['alice']['ini']['memory_limit'] === '128M',
        'A setting that changed since the look, or already has the value, is left alone');
    foreach ([['vhost' => 'exa mple.com'], ['directive' => 'disable_functions'], ['kind' => 'cron'], ['after' => '512 M']] as $bad) {
        expect(T::run($alice, $bad + $toMemory)['status'] === 'refused', 'Refused: ' . json_encode($bad));
    }
    $r = T::run($alice, $toMemory);
    DB::table(T::TABLE)->where('id', $r['id'])->update(['status' => 'stuck']);
    expect(strpos(T::run($alice, ['after' => '256M'] + $toMemory)['message'], 'needs a person first') !== false, 'A setting a person must look at is not changed again');
    $k = T::run($alice, ['directive' => 'max_execution_time', 'after' => '60'] + $toMemory);
    expect($k['ok'] && $sites['alice']['ini']['max_execution_time'] === '60', 'Another setting of the same site still can be');
    DB::table(T::TABLE)->where('id', $r['id'])->update(['status' => 'kept']);
    expect(T::undo($r['id'], 'admin 1')['ok'] && T::undo($k['id'], 'admin 1')['ok'] && $sites['alice']['ini']['memory_limit'] === '128M' && $sites['alice']['ini']['max_execution_time'] === '30', 'Both are undone');

    $toHttps = ['kind' => 'https', 'domain' => 'example.com', 'domains' => 'example.com', 'after' => '1', 'label' => 'Redirect to HTTPS', 'url' => 'http://example.com/', 'by' => 'admin 1'];
    $r = T::run($alice, $toHttps);
    expect($r['ok'] && $sites['alice']['https'] === 1 && T::undo($r['id'], 'admin 1')['ok'] && $sites['alice']['https'] === 0, 'The HTTPS redirect is switched on, and off again by undo');
    expect(T::run($alice, ['domains' => 'example.com,evil.example.net;x'] + $toHttps)['status'] === 'refused' && T::run($alice, ['domains' => 'other.example.net'] + $toHttps)['status'] === 'refused', 'A list of domains that is not the site\'s own names is refused');

    $world['crash'] = 'after';
    try { T::run($alice, $toPhp81); } catch (\RuntimeException $e) { }
    $world['crash'] = ''; T::$now += 300;
    $open = DB::table(T::TABLE)->where('status', 'open')->first();
    T::cron();
    expect($sites['alice']['version'] === 'ea-php81' && $row($open->id)->status === 'kept', 'An interrupted setting change is finished by the cron like a file change');
    expect(T::undo($open->id, 'admin 1')['ok'] && $sites['alice']['version'] === 'ea-php74', 'and it can be undone');

    // A journal line written by 6.9.27 has no kind in its target.
    $r = T::run($alice, $change);
    DB::table(T::TABLE)->where('id', $r['id'])->update(['target' => json_encode(['dir' => "$home/public_html", 'file' => '.htaccess', 'url' => 'https://example.com/'])]);
    expect(T::undo($r['id'], 'admin 1')['ok'] && $files[$ht] === $original, 'A change made by the release before can still be undone');

    // 14. The later check: the cron asks the site once more, and undoes a change the site answers worse after.
    $r = T::run($alice, $change);
    expect((int) $row($r['id'])->recheck_at === T::$now + T::RECHECK_AFTER, 'A kept change is booked for a second look');
    T::cron();
    expect((int) $row($r['id'])->recheck_at > 0, 'The second look does not come before its time');
    T::$now += T::RECHECK_AFTER + 1;
    T::cron();
    $j = $row($r['id']);
    expect($j->status === 'kept' && (int) $j->recheck_at === 0 && strpos((string) $j->steps, 'Asked the site again 5 minutes after the change') !== false, 'The site still answers fine: the change stays, and the look is in its steps');
    T::undo($r['id'], 'admin 1');

    $r = T::run($alice, $change);
    T::$now += T::RECHECK_AFTER + 1; $site = 500;
    T::cron();
    $j = $row($r['id']);
    expect($j->status === 'undone' && $files[$ht] === $original && $j->before_state === null && strpos($j->result, 'answered worse 5 minutes after the change') !== false, 'The site broke a few minutes later: the change is undone: ' . $j->result);
    $site = 200;

    $r = T::run($alice, $change);
    $files[$ht] = $fixed . "# edited by the customer since\n";
    T::$now += T::RECHECK_AFTER + 1; $site = 500;
    T::cron();
    $j = $row($r['id']);
    expect($j->status === 'kept' && (int) $j->recheck_at === 0 && $files[$ht] === $fixed . "# edited by the customer since\n", 'Worse later, but the customer changed the file since: Sahdev does not overwrite that');
    $site = 200; $files[$ht] = $original;
    DB::table(T::TABLE)->where('id', $r['id'])->update(['status' => 'closed']);
    expect(DB::table(T::TABLE)->where('source', 'selftest')->where('recheck_at', '>', 0)->first() === null, 'The server test books no second look');

    // 15. A person decides on a change that is stuck.
    $world['mangle'] = 2;
    $r = T::run($alice, ['after' => "line\r\nline\r\n"] + $change);
    expect($r['status'] === 'stuck' && !T::resolve($r['id'], 'burn', 'admin 1')['ok'] && $row($r['id'])->status === 'stuck', 'An unknown choice does nothing');
    $u = T::resolve($r['id'], 'restore', 'admin 1');
    expect($u['ok'] && $files[$ht] === $original && $row($r['id'])->status === 'undone' && $row($r['id'])->before_state === null, 'Put the saved copy back: the file is the original again: ' . $u['message']);
    $world['mangle'] = 2;
    $r = T::run($alice, ['after' => "line\r\nline\r\n"] + $change);
    $left = $files[$ht];
    $calls = [];
    $u = T::resolve($r['id'], 'leave', 'admin 1');
    expect($u['ok'] && $calls === [] && $files[$ht] === $left && $row($r['id'])->status === 'closed' && $row($r['id'])->before_state === null, 'Leave it: nothing is sent, and the saved copy is deleted');
    $files[$ht] = $original;
    $k = T::run($alice, $change);
    expect($k['ok'] && !T::resolve($k['id'], 'restore', 'admin 1')['ok'] && !T::resolve(999, 'leave', 'admin 1')['ok'], 'The file can be changed again; a change that is not stuck takes no such decision');
    T::undo($k['id'], 'admin 1');

    // 16. What staff see for one site (lib/AccountFixes.php).
    $F = '\SahdevCloud\Lib\AccountFixes';
    expect(isset($F::survey('nobody.example.org')['error']), 'An unknown domain is said so');
    $calls = [];
    $s = $F::survey('WWW.Example.com', '/shop/');
    expect($s['account'] === 'alice' && $s['ready'] && $s['url'] === 'http://example.com/shop/' && $s['php']['version'] === 'ea-php74' && $s['php']['versions'] === ['ea-php74', 'ea-php81', 'ea-php83']
        && array_keys($s['directives']) === ['max_execution_time', 'memory_limit', 'upload_max_filesize'] && $s['https'] === ['on' => false, 'can' => true, 'domains' => 'example.com', 'expect' => hash('sha256', '0')]
        && $s['offers'] === [] && $s['failed'] === [], 'The PHP version, the settings Sahdev may change, and the HTTPS redirect of the site: ' . json_encode($s));
    expect($posts() === [] && array_unique(array_column($calls, 'user')) === ['alice'] && strpos(json_encode($s), 'fake-') === false, 'Looking sends no change, reads one account, and shows no server key');
    expect($F::survey('example.com', 'javascript:alert(1)')['url'] === 'http://example.com/', 'A page to check that is no path becomes /');

    $broken = "<IfModule mod_rewrite.c>\r\nRewriteEngine On\r\n</IfModule>\nphp_value memory_limit 64M\n  PHP_FLAG display_errors \\\n    on\n# php_value in a comment\nphp_valueless 1\nlast line";
    $files[$ht] = $broken;
    $sites['alice']['errors'] = [
        ['date' => time(), 'entry' => "[core:alert] [pid 1] [client 203.0.113.9:1] /home/alice/public_html/.htaccess: Invalid command 'php_value', perhaps misspelled or defined by a module not included in the server configuration"],
        ['date' => time(), 'entry' => "[core:alert] [pid 2] /home/alice/public_html/.htaccess: Invalid command 'php_value', perhaps misspelled"],
        ['date' => time(), 'entry' => "[core:alert] [pid 3] /home/bob/public_html/.htaccess: Invalid command 'php_value', perhaps misspelled"],
        ['date' => time(), 'entry' => 'PHP Fatal error:  Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes) in /home/alice/public_html/index.php on line 3'],
        ['date' => time() - 3 * 86400, 'entry' => 'PHP Fatal error:  Maximum execution time of 30 seconds exceeded in /home/alice/public_html/old.php'],
    ];
    $calls = [];
    $s = $F::survey('example.com');
    $titles = array_column($s['offers'], 'title');
    expect($titles === ['Raise the PHP memory limit from 128M to 256M', 'Switch off 1 line in /home/alice/public_html/.htaccess'],
        'The newest error lines suggest two fixes, each once; an old line and a file of another account suggest none: ' . json_encode($titles));
    expect($s['offers'][1]['lines'] === [[4, 'php_value memory_limit 64M']] && $s['offers'][1]['expect'] === hash('sha256', $broken) && $s['offers'][0]['input'] === ['directive' => 'memory_limit', 'value' => '256M'],
        'Each offer says exactly what it would change');
    expect(!in_array('/home/bob/public_html/.htaccess', array_map(static function ($c) { return ($c['q']['dir'] ?? '') . '/' . ($c['q']['file'] ?? ''); }, $calls), true), 'A path outside the account is not even asked for');
    $sites['alice']['ini']['memory_limit'] = '512M';
    expect(array_column($F::survey('example.com')['offers'], 'fix') === ['htaccess'], 'A site that already has the largest step gets no memory offer: a person should look');
    $sites['alice']['ini']['memory_limit'] = '128M';
    $files[$ht] = $original;
    $sites['alice']['errors'][] = ['date' => time(), 'entry' => "/home/alice/public_html/.htaccess: Invalid command 'SetEnv', perhaps misspelled"];
    $hidden = $F::survey('example.com');
    expect(end($hidden['offers'])['lines'] === [[3, 'SetEnv DB_PASSWORD [hidden]']] && strpos(json_encode($hidden), 'not-a-real-secret-9') === false, 'A value that can be a secret is not shown in an offer');
    array_pop($sites['alice']['errors']);
    $files[$ht] = $broken;

    // 17. Applying a fix: worked out again from the server, never taken from the form.
    $o = $s['offers'];
    $calls = [];
    expect($F::apply('example.com', 'php_ini', ['directive' => 'memory_limit', 'value' => '256M'], 'admin 1')['status'] === 'refused' && $calls === [], 'A form that does not say which state it saw is refused before anything is read');
    $r = $F::apply('example.com', 'php_ini', $o[0]['input'] + ['expect' => $o[0]['expect']], 'admin 1');
    $j = $row($r['id']);
    expect($r['ok'] && $sites['alice']['ini']['memory_limit'] === '256M' && $j->label === 'PHP memory_limit of example.com: 128M to 256M' && $j->source === 'staff' && $j->approved_by === 'admin 1', 'The memory fix is applied and kept: ' . $r['message']);
    expect($F::apply('example.com', 'php_ini', $o[0]['input'] + ['expect' => $o[0]['expect']], 'admin 1')['status'] === 'refused', 'The same form a second time is refused: the setting is no longer what it showed');
    T::undo($r['id'], 'admin 1');

    $r = $F::apply('example.com', 'htaccess', $o[1]['input'] + ['expect' => $o[1]['expect']], 'admin 1');
    $want = str_replace("php_value memory_limit 64M\n", $F::MARK . "php_value memory_limit 64M\n", $broken);
    expect($r['ok'] && $files[$ht] === $want && $row($r['id'])->label === 'Switched off 1 line with "php_value" in /home/alice/public_html/.htaccess', 'Only the rejected line gets a # and a note; every other byte stays: ' . $r['message']);
    expect(T::undo($r['id'], 'admin 1')['ok'] && $files[$ht] === $broken, 'Undo gives the exact file back');
    $r = $F::apply('example.com', 'htaccess', ['dir' => "$home/public_html", 'command' => 'PHP_Flag', 'expect' => hash('sha256', $broken)], 'admin 1');
    expect($r['ok'] && substr_count($files[$ht], $F::MARK) === 2 && strpos($files[$ht], $F::MARK . "  PHP_FLAG display_errors \\\n" . $F::MARK . "    on\n") !== false, 'A line that goes on in the next line is switched off whole');
    T::undo($r['id'], 'admin 1');
    $calls = [];
    foreach ([['dir' => '/home/bob/public_html', 'command' => 'php_value'], ['dir' => "$home/public_html/../../bob", 'command' => 'php_value'], ['dir' => "$home/public_html", 'command' => 'php_value|.*'], ['dir' => "$home/public_html", 'command' => 'Header']] as $bad) {
        $r = $F::apply('example.com', 'htaccess', $bad + ['expect' => hash('sha256', $broken)], 'admin 1');
        expect($r['status'] === 'refused' && $files[$ht] === $broken, 'Refused: ' . json_encode($bad) . ' ' . $r['message']);
    }
    expect($posts() === [], 'None of them sent a change');
    $files[$ht] = $broken . "\n# the customer edited it\n";
    expect($F::apply('example.com', 'htaccess', $o[1]['input'] + ['expect' => $o[1]['expect']], 'admin 1')['status'] === 'refused', 'A file edited since the look is not changed');
    $files[$ht] = $original;

    $s = $F::survey('example.com');
    expect($F::apply('example.com', 'php_version', ['value' => 'ea-php56', 'expect' => $s['php']['expect']], 'admin 1')['status'] === 'refused', 'A PHP version the server does not have is refused');
    $r = $F::apply('example.com', 'php_version', ['value' => 'ea-php83', 'expect' => $s['php']['expect']], 'admin 1');
    expect($r['ok'] && $sites['alice']['version'] === 'ea-php83' && T::undo($r['id'], 'admin 1')['ok'], 'The PHP version is changed through the same steps');
    $sites['alice']['can_https'] = 0;
    $s = $F::survey('example.com');
    expect(strpos($F::apply('example.com', 'https', ['value' => '1', 'expect' => $s['https']['expect']], 'admin 1')['message'], 'no valid certificate') !== false && $sites['alice']['https'] === 0, 'No HTTPS redirect without a valid certificate');
    $sites['alice']['can_https'] = 1; $sites['alice']['type'] = 'addon_domain'; $sites['alice']['vhost'] = 'example.alice-main.test';
    $s = $F::survey('example.com');
    expect($s['https']['domains'] === 'example.com,example.alice-main.test' && $s['php']['vhost'] === 'example.alice-main.test', 'An addon domain is named together with the subdomain it is built on');
    $r = $F::apply('example.com', 'https', ['value' => '1', 'expect' => $s['https']['expect']], 'admin 1');
    expect($r['ok'] && $sites['alice']['https'] === 1 && T::undo($r['id'], 'admin 1')['ok'] && $sites['alice']['https'] === 0, 'The redirect is switched on for both names, and undo switches it off: ' . $r['message']);
    $sites['alice']['type'] = 'main_domain'; $sites['alice']['vhost'] = 'example.com';
    expect($F::apply('example.com', 'reboot', ['expect' => hash('sha256', 'x')], 'admin 1')['status'] === 'refused', 'An unknown fix is refused');
    $s = $F::survey('example.com');
    DB::table(T::SERVERS)->where('server_id', 1)->update(['passed' => 0]);
    $r = $F::apply('example.com', 'php_version', ['value' => 'ea-php83', 'expect' => $s['php']['expect']], 'admin 1');
    expect($r['status'] === 'refused' && strpos($r['message'], 'Test this server') !== false && $sites['alice']['version'] === 'ea-php74' && !$F::survey('example.com')['ready'], 'On a server that has not passed the test nothing is applied');
    DB::table(T::SERVERS)->where('server_id', 1)->update(['passed' => 1]);

    // 18. The staff pages (lib/AccountFixesPage.php, lib/ChangeHistoryPage.php).
    DB::$db->exec('CREATE TABLE tbladmins (id INTEGER PRIMARY KEY, username TEXT, firstname TEXT, lastname TEXT, disabled INTEGER)');
    DB::$db->exec("INSERT INTO tbladmins VALUES (1,'root','Ada','Admin',0),(7,'staff7','Sid','Staff',0)");
    $P = '\SahdevCloud\Lib\AccountFixesPage'; $H = '\SahdevCloud\Lib\ChangeHistoryPage';
    $draw = static function (array $state) use ($P) {
        return $P::render($state + ['action_url' => 'addonmodules.php?module=sahdevcloud&amp;action=account_fixes', 'tools_url' => 'addonmodules.php?module=sahdevcloud&amp;action=tools', 'csrf' => 'tok']);
    };
    $shown = $draw($P::handle(['af_op' => 'look', 'af_domain' => 'example.com', 'af_path' => '/'], 1));
    expect(strpos($shown, 'Raise the PHP memory limit from 128M to 256M') !== false && strpos($shown, 'name="af_fix" value="php_ini"') !== false && strpos($shown, '<option value="ea-php81">') !== false
        && strpos($shown, 'Switch on') !== false && strpos($shown, 'name="token" value="tok"') !== false && !preg_match('/name="(action|module|a)"/', $shown) && strpos($shown, 'fake-') === false && strpos($shown, ' disabled') === false,
        'The page shows the suggested fix, the other changes, and forms that carry the token and no routing field');
    $state = $P::handle(['af_op' => 'apply', 'af_domain' => 'example.com', 'af_fix' => 'php_ini', 'af_directive' => 'memory_limit', 'af_value' => '256m', 'af_expect' => hash('sha256', '128M')], 7);
    $shown = $draw($state);
    expect($state['result']['ok'] && $sites['alice']['ini']['memory_limit'] === '256M' && strpos($shown, 'Changed and checked') !== false && strpos($shown, '<strong>OK</strong> Sent the change and read it back') !== false
        && strpos($shown, 'name="af_op" value="undo"') !== false && strpos($shown, '(#7)') !== false && strpos($shown, 'undo until') !== false, 'After a fix: its result, its steps, and the change in the list with an Undo button');
    $id = (int) $state['result']['id'];
    $state = ['result' => $H::handle(['af_op' => 'undo', 'af_id' => $id], 7)];
    expect($state['result']['ok'] && $sites['alice']['ini']['memory_limit'] === '128M' && strpos($draw($state), 'Undone: the setting is as it was before the change.') !== false, 'Undo from the list');
    DB::table(T::TABLE)->where('id', $id)->update(['status' => 'stuck', 'label' => '<b>label</b>']);
    $shown = $draw([]);
    expect(strpos($shown, '1 change needs a person') !== false && strpos($shown, 'value="restore"') !== false && strpos($shown, 'value="leave"') !== false && strpos($shown, '<b>label</b>') === false,
        'A stuck change is announced, with both choices; text from the journal is escaped');
    for ($i = 0; $i < 31; $i++) {
        DB::table(T::TABLE)->insert(['server_id' => 1, 'cp_user' => 'alice', 'domain' => 'example.com', 'kind' => 'file', 'target' => '{}', 'label' => 'newer change', 'status' => 'closed', 'source' => 'staff',
            'approved_by' => 'admin 1', 'opened_at' => T::$now, 'closed_at' => T::$now, 'undo_until' => 0, 'steps' => '[]', 'result' => '']);
    }
    expect(T::entries(['state' => 'stuck'])['entries'][0]['id'] === $id && strpos($draw([]), '1 change needs a person') !== false, 'Newer changes never hide a stuck one');
    $state = ['result' => $H::handle(['af_op' => 'leave', 'af_id' => $id], 7)];
    expect(!$state['result']['ok'] && $row($id)->status === 'stuck' && strpos($shown, 'name="af_sure" value="1" required') !== false, 'Closing a stuck change needs a tick: it deletes the saved copy');
    expect($H::handle(['af_op' => 'leave', 'af_id' => $id, 'af_sure' => '1'], 7)['ok'] && $row($id)->status === 'closed', 'With the tick it is closed');
    expect(preg_match('~<div style="overflow-x:auto;position:relative;"><table[^>]*>.*class="sr-only"~s', $H::render([], 'tok')) === 1, 'The hidden heading of the list stays inside the scroll area, so a narrow window does not scroll sideways');
    DB::table(T::SERVERS)->where('server_id', 1)->update(['passed' => 0]);
    $shown = $draw($P::handle(['af_op' => 'look', 'af_domain' => 'example.com'], 1));
    expect(strpos($shown, 'has not passed') !== false && substr_count($shown, ' disabled>') >= 3 && strpos($shown, 'action=tools') !== false, 'On a server that has not passed, every change button is off and the page says where to run the test');
    DB::table(T::SERVERS)->where('server_id', 1)->update(['passed' => 1]);
    $shown = $draw($P::handle(['af_op' => 'look', 'af_domain' => '"><script>alert(1)</script>', 'af_path' => '"><i>'], 1));
    expect(strpos($shown, '<script>alert') === false && strpos($shown, '<i>') === false && strpos($shown, 'Enter a site name such as example.com') !== false, 'What staff typed is escaped');
    expect(strpos($draw([]), 'Look for fixes') !== false && strpos($draw([]), 'selftest') === false, 'The empty page, without the server test\'s own lines');

    // 19. Actions that cannot be undone (6.9.36): the same journal, lock and site check, no undo.
    $alice = G::candidates('example.com', 1)[0] + ['homedir' => $home];
    $url = 'https://example.com/';
    $acted = static function () use (&$sites) { $a = $sites['alice']['acted']; $sites['alice']['acted'] = []; return $a; };
    $site = 503;
    $turn = 0;
    T::$http = static function () use (&$turn) { return $turn++ === 0 ? [503, 'Service Unavailable'] : [200, 'fine']; };
    $paused = T::$paused;
    $r = T::act($alice, ['kind' => 'node_restart', 'app' => 'shop', 'label' => 'Restart shop', 'url' => $url, 'by' => 'admin 2']);
    $j = $row($r['id']);
    expect($r['ok'] && $r['status'] === 'done' && $acted() === ['PassengerApps::disable_application', 'PassengerApps::enable_application'] && $sites['alice']['apps']['shop']['enabled'] === 1,
        'A restart switches the app off and on again, once: ' . $r['message']);
    expect((int) $j->one_way === 1 && $j->lane === 'a' && $j->before_state === null && (int) $j->check_before === 1 && (int) $j->check_after === 4 && (int) $j->recheck_at > 0 && T::$paused > $paused
        && strpos($r['message'], 'cannot be undone') !== false, 'The journal line says it is one-way, holds no copy, and has the site before and after');
    expect(!T::undo($r['id'], 'admin 2')['ok'] && T::entries()['entries'][0]['one_way'] === true && T::entries()['entries'][0]['can_undo'] === false, 'An action has no undo, and the list says so');
    expect(T::run($alice, ['kind' => 'node_restart', 'app' => 'shop', 'after' => '1', 'url' => $url])['status'] === 'refused'
        && T::act($alice, ['dir' => "$home/public_html", 'file' => 'x.txt', 'after' => 'y', 'url' => $url])['status'] === 'refused', 'run() takes no action and act() takes no change with undo');

    $site = 200;
    T::$http = static function () use (&$turn) { return $turn++ === 0 ? [200, 'fine'] : [500, 'Internal Server Error']; };
    $turn = 0;
    $r = T::act($alice, ['kind' => 'node_restart', 'app' => 'shop', 'url' => $url]);
    expect($r['status'] === 'stuck' && strpos($r['message'], 'a person must look') !== false && $acted() === ['PassengerApps::disable_application', 'PassengerApps::enable_application'],
        'A site that answers worse after an action, twice, goes to a person: nothing can be put back');
    T::resolve($r['id'], 'leave', 'admin 2');
    T::$http = static function ($url) use (&$site, &$page) { return [$site, $page]; };

    $calls = [];
    foreach ([['kind' => 'node_deps', 'app_path' => '/home/bob/shop'], ['kind' => 'node_deps', 'app_path' => "$home/../bob"], ['kind' => 'node_deps', 'app_path' => $home],
        ['kind' => 'node_restart', 'app' => 'shop;reboot'], ['kind' => 'db_repair', 'name' => 'alice_wp`; DROP'], ['kind' => 'reboot']] as $bad) {
        expect(T::act($alice, $bad + ['url' => $url])['status'] === 'refused', 'Refused before anything is sent: ' . json_encode($bad));
    }
    expect($calls === [] && T::act($alice, ['kind' => 'autossl'])['status'] === 'refused' && $calls === [], 'Nothing was sent for them; an action without an address to check is not taken');
    $r = T::act($alice, ['kind' => 'db_repair', 'name' => 'bob_shop', 'url' => $url]);
    expect($r['status'] === 'failed' && strpos($r['message'], 'refused') !== false && $acted() === [], 'A database cPanel does not give this account is refused by cPanel itself: ' . $r['message']);
    $r = T::act($alice, ['kind' => 'db_repair', 'name' => 'alice_wp', 'url' => $url]);
    expect($r['ok'] && $acted() === ['Mysql::repair_database alice_wp'] && strpos(json_encode($r['steps']), '2 tables repaired or checked, none with an error') !== false, 'A repair reports its tables: ' . json_encode($r['steps']));

    // Started actions: no verdict at once, the cron looks later.
    $r = T::act($alice, ['kind' => 'node_deps', 'app_path' => "$home/shop/", 'url' => $url]);
    expect($r['ok'] && $acted() === ["PassengerApps::ensure_deps $home/shop"] && strpos($r['message'], 'was started') !== false && (int) $row($r['id'])->check_after === 0, 'Installing packages is started, not judged at once');
    $deps = $r['id'];
    $r = T::act($alice, ['kind' => 'autossl', 'url' => $url]);
    expect($r['ok'] && $acted() === ['SSL::start_autossl_check'], 'The free certificate check is started');
    T::$now += T::RECHECK_AFTER + 1; $site = 502;
    T::cron();
    expect($row($deps)->status === 'stuck' && $row($r['id'])->status === 'stuck' && (int) $row($deps)->recheck_at === 0, 'A site that answers worse at the later look sends the action to a person, not to an undo');
    T::resolve($deps, 'leave', 'admin 2'); T::resolve($r['id'], 'leave', 'admin 2');
    $site = 200;
    $r = T::act($alice, ['kind' => 'autossl', 'url' => $url]);
    T::$now += T::RECHECK_AFTER + 1;
    T::cron();
    expect($row($r['id'])->status === 'done' && (int) $row($r['id'])->recheck_at === 0 && strpos((string) $row($r['id'])->steps, 'minutes after the change') !== false, 'A site that answers well at the later look leaves the action done');
    $acted();

    // Interrupted: the cron asks the site, since an action leaves nothing to read back.
    $world['crash'] = 'after';
    try { T::act($alice, ['kind' => 'node_restart', 'app' => 'shop', 'url' => $url]); } catch (\RuntimeException $e) {}
    $world['crash'] = '';
    $open = DB::table(T::TABLE)->where('status', 'open')->first();
    T::$now += T::INTERRUPTED_AFTER + 1;
    T::cron();
    expect($open && (int) $open->one_way === 1 && $row($open->id)->status === 'done' && strpos($row($open->id)->result, 'whether it ran is not known') !== false, 'An interrupted action is closed from the site\'s answer');
    $acted();

    // An app switched off is a setting: switched on with an undo.
    $sites['alice']['apps']['shop']['enabled'] = 0;
    $r = T::run($alice, ['kind' => 'node_app', 'app' => 'shop', 'after' => '1', 'url' => $url, 'label' => 'Switch shop on']);
    expect($r['ok'] && $sites['alice']['apps']['shop']['enabled'] === 1 && T::undo($r['id'], 'admin 2')['ok'] && $sites['alice']['apps']['shop']['enabled'] === 0, 'The app is switched on, read back, and undo switches it off again: ' . $r['message']);
    $acted();

    // Site Fixes offers them only from what the server shows.
    $sites['alice']['errors'] = [];
    $s = $F::survey('example.com');
    expect(array_column($s['offers'], 'fix') === ['node_app'] && $s['offers'][0]['one_way'] === false && strpos(json_encode($s), 'not-a-real-env-secret') === false, 'An app switched off is offered to be switched on; its environment is never shown');
    $r = $F::apply('example.com', 'node_app', $s['offers'][0]['input'] + ['expect' => $s['offers'][0]['expect']], 'admin 2');
    expect($r['ok'] && $sites['alice']['apps']['shop']['enabled'] === 1, 'Applied from the offer: ' . $r['message']);
    T::undo($r['id'], 'admin 2'); $sites['alice']['apps']['shop']['enabled'] = 1; $acted();
    $files["$home/shop/stderr.log"] = "Error: Cannot find module 'express'\nRequire stack:\n";
    $files["$home/public_html/error_log"] = '[' . gmdate('d-M-Y H:i:s') . " UTC] WordPress database error Table './alice_wp/wp_options' is marked as crashed and should be repaired\n"
        . '[' . gmdate('d-M-Y H:i:s') . " UTC] WordPress database error Table './bob_shop/wp_posts' is marked as crashed and should be repaired\n";
    $site = 503; $sites['alice']['cert_until'] = time() - 86400;
    $s = $F::survey('example.com');
    $fixes = array_column($s['offers'], 'fix');
    expect($fixes === ['node_deps', 'node_restart', 'autossl', 'db_repair'] && array_column($s['offers'], 'one_way') === [true, true, true, true] && $s['offers'][3]['input'] === ['target' => 'alice_wp'],
        'Missing package, an app that errors, an expired certificate and a crashed table are offered; another account\'s database is not: ' . json_encode($fixes));
    $shown = $draw($P::handle(['af_op' => 'look', 'af_domain' => 'example.com', 'af_path' => '/'], 1));
    expect(substr_count($shown, '<strong>This cannot be undone.</strong>') === 4 && strpos($shown, 'name="af_target" value="alice_wp"') !== false && strpos($shown, 'Do this now') !== false, 'The page marks each action as one that cannot be undone: ' . json_encode([substr_count($shown, 'This cannot be undone.'), strpos($shown, 'name="af_target" value="alice_wp"'), strpos($shown, 'Do this now')]));
    $site = 200;
    $state = $P::handle(['af_op' => 'apply', 'af_domain' => 'example.com', 'af_fix' => 'node_deps', 'af_target' => 'shop', 'af_expect' => $s['offers'][0]['expect']], 7);
    expect($state['result']['ok'] && $acted() === ["PassengerApps::ensure_deps $home/shop"] && strpos($draw($state), 'was started') !== false, 'Applied from the page, with the folder cPanel listed, not one from the form');
    expect($F::apply('example.com', 'db_repair', ['target' => 'bob_shop', 'expect' => hash('sha256', 'x')], 'admin 2')['status'] === 'refused' && $acted() === [], 'A database the account does not list is refused');
    $sites['alice']['apps']['shop']['enabled'] = 0;
    expect(strpos($F::apply('example.com', 'node_restart', ['target' => 'shop', 'expect' => hash('sha256', 'x')], 'admin 2')['message'], 'switch it on first') !== false, 'An app that is off is not restarted');
    $sites['alice']['apps']['shop']['enabled'] = 1; $sites['alice']['cert_until'] = 1900000000;
    unset($files["$home/shop/stderr.log"], $files["$home/public_html/error_log"]);

    // 22. The customer PIN (6.9.37): an offer in a ticket or chat, the PIN by email or on the page, wrong PINs,
    //     approval, the change through the same transaction, the receipt, undo with its own PIN, who may approve.
    $X = '\SahdevCloud\Lib\AccountProposals'; $N = '\SahdevCloud\Lib\ClientPin'; $C = '\SahdevCloud\Lib\AccountProposalsPage';
    expect($N::mask('ok PIN: 123456 and pin=98765432') === 'ok PIN:****** and PIN:******' && $N::find('x PIN:012345.') === '012345' && $N::find('PIN:111111 PIN:222222') === ''
        && $N::find('PIN:1234567') === '' && preg_match('/^\d{6}$/D', $N::make()), 'A PIN is found only alone and with 6 digits, and masked in every form');
    expect(strpos(\SahdevCloud\Lib\CaseTimeline::redact('my PIN: 123456'), '123456') === false, 'Case Timeline (what goes to Cloud and the AI) masks a PIN');
    DB::$db->exec("CREATE TABLE tbltickets (id INTEGER PRIMARY KEY, tid TEXT, userid INTEGER, title TEXT DEFAULT '', status TEXT DEFAULT 'Open', lastreply TEXT DEFAULT '', did INTEGER DEFAULT 1, c TEXT DEFAULT 'key')");
    DB::$db->exec("INSERT INTO tbltickets (id, tid, userid) VALUES (501,'ABC-123',1),(502,'BOB-1',2),(503,'GUEST-1',0)");
    DB::$db->exec("CREATE TABLE tblclients (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, companyname TEXT DEFAULT '', email TEXT DEFAULT '')");
    DB::$db->exec("INSERT INTO tblclients (id, firstname, lastname) VALUES (1,'Alice','Owner'),(2,'Bob','Other')");
    DB::$db->exec('CREATE TABLE tblticketdepartments (id INTEGER PRIMARY KEY, name TEXT, "order" INTEGER DEFAULT 0)');
    DB::$db->exec("INSERT INTO tblticketdepartments (id, name) VALUES (1,'Support'),(2,'Billing')");
    DB::$db->exec('CREATE TABLE tblticketreplies (id INTEGER PRIMARY KEY AUTOINCREMENT, tid INTEGER, userid INTEGER, message TEXT)');
    DB::$db->exec("CREATE TABLE tblsahdevcli_chat_sessions (id INTEGER PRIMARY KEY, session_uuid TEXT, client_id INTEGER, session_type TEXT DEFAULT 'client_livechat', status TEXT DEFAULT 'active', title TEXT, admin_id INTEGER DEFAULT 0, source_domain TEXT, metadata_json TEXT, last_message_at TEXT, created_at TEXT, updated_at TEXT)");
    DB::$db->exec("INSERT INTO tblsahdevcli_chat_sessions (id, session_uuid, client_id) VALUES (9,'0b1c2d3e-0000-4000-8000-00000000abcd',1)");
    DB::$db->exec('CREATE TABLE tblsahdevcli_chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER, sender_type TEXT, sender_id INTEGER, sender_name TEXT, message_text TEXT, created_at TEXT, action_card_json TEXT)');
    DB::$db->exec('CREATE TABLE tblusers (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT)');
    DB::$db->exec("INSERT INTO tblusers VALUES (11,'Alice','Owner','alice@example.com'),(12,'Sam','Helper','sam@example.com'),(21,'Bob','Other','bob@example.net')");
    DB::$db->exec('CREATE TABLE tblusers_clients (auth_user_id INTEGER, client_id INTEGER, owner INTEGER, permissions TEXT)');
    DB::$db->exec('INSERT INTO tblusers_clients (auth_user_id, client_id, owner) VALUES (11,1,1),(12,1,0),(21,2,1)');
    DB::$db->exec('CREATE TABLE tblsahdevcli_rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, rate_key TEXT, action_type TEXT, hits INTEGER, reset_at INTEGER, created_at TEXT, updated_at TEXT)');
    $api = []; $mail = [];
    $X::$api = static function ($cmd, $p, $admin) use (&$api, &$mail) {
        $api[] = [$cmd, $p, $admin];
        if ($cmd === 'SendEmail') $mail[] = $p;
        if ($cmd === 'AddTicketReply' || $cmd === 'AddTicketNote') {
            DB::$db->prepare('INSERT INTO tblticketreplies (tid, userid, message) VALUES (?, 0, ?)')->execute([$p['ticketid'], ($cmd === 'AddTicketNote' ? '[note] ' : '') . $p['message']]);
        }
        if ($cmd === 'UpdateTicketReply') DB::$db->prepare('UPDATE tblticketreplies SET message = ? WHERE id = ?')->execute([$p['message'], $p['replyid']]);

        return ['result' => 'success'];
    };
    $said = static function ($tid) { $out = []; foreach (DB::table('tblticketreplies')->where('tid', $tid)->orderBy('id', 'asc')->get() as $r) $out[] = $r->message; return $out; };
    $last = static function ($tid) use ($said) { $all = $said($tid); return (string) end($all); };
    $reply = static function ($tid, $text) { DB::$db->prepare('INSERT INTO tblticketreplies (tid, userid, message) VALUES (?, 1, ?)')->execute([$tid, $text]); return (int) DB::$db->lastInsertId(); };
    $owner = ['user_id' => 11, 'client_id' => 1, 'owner' => true, 'name' => 'Alice Owner', 'masquerade' => false];
    $helper = ['user_id' => 12, 'client_id' => 1, 'owner' => false, 'name' => 'Sam Helper', 'masquerade' => false];
    $X::ensureSchema();
    $X::ensureSchema();
    expect(array_values(array_unique(array_diff_key($X::policy()['levels'], ['wp_url' => 1, 'mcp' => 1]))) === ['pin'] && $X::policy()['levels']['wp_url'] === 'staff' && $X::policy()['levels']['mcp'] === 'staff',
        'By default every change may be approved by the customer with their PIN; the WordPress address and Autopilot fixes only by staff');

    $s = $F::survey('example.com');
    $before = $sites['alice']['ini']['memory_limit'];
    $offer = static function (string $where, string $value = '512M') use ($P, $F) {
        $mem = $F::survey('example.com')['directives']['memory_limit'];

        return $P::handle(['af_op' => 'offer', 'af_domain' => 'example.com', 'af_path' => '/', 'af_for' => $where, 'af_fix' => 'php_ini', 'af_directive' => 'memory_limit',
            'af_value' => $value, 'af_expect' => $mem['expect']], 7)['result'];
    };
    expect(!$offer('NOPE-9')['ok'] && strpos($offer('BOB-1')['message'], 'not on a hosting service of this client') !== false && !$offer('GUEST-1')['ok'] && !DB::table($X::TABLE)->first(),
        'No offer in an unknown ticket, in another client\'s ticket, or in a guest\'s ticket');
    $r = $offer('#ABC-123');
    $row = DB::table($X::TABLE)->first();
    $id = (int) $row->id;
    $text = $last(501);
    expect($r['ok'] && $row->status === 'offered' && (int) $row->client_id === 1 && (int) $row->ticket_id === 501 && $api[count($api) - 1][2] === 'staff7'
        && strpos($text, 'You can undo it for 48 hours') !== false && strpos($text, 'page=approve&id=' . $id) !== false && strpos($text, 'emailed reply is not used') !== false
        && !preg_match('/PIN\s*:\s*\d/', $text) && $sites['alice']['ini']['memory_limit'] === $before, 'Offered in the ticket by the staff member, with undo, the link and the rules; nothing changed yet: ' . $r['message']);

    // The standing PIN (6.9.41): made when an allowed user first opens Hosting Access & PIN, seen only after a code.
    $A = '\SahdevCloud\Lib\ClientAccess';
    $A::$session = [];
    $A::ensureSchema(); $A::ensureSchema();
    $codeOf = static function () use (&$mail) { $m = []; preg_match('~Code: <strong>(\d{6})</strong>~', (string) end($mail)['custommessage'], $m); return $m[1] ?? ''; };
    $pinRow = static function ($u) use ($A) { return DB::table($A::PINS)->where('user_id', $u)->first(); };
    $C::$token = 'tok';
    $X::$who = ['masquerade' => true] + $owner;
    $html = $C::render('access', [], false, 0);
    expect(strpos($html, 'admin area') !== false && !$pinRow(11), 'An admin logged in as the client gets no PIN and sees none');
    $X::$who = $helper;
    $html = $C::render('access', [], false, 0);
    expect(strpos($html, 'has not allowed you') !== false && !$pinRow(12) && strpos($html, 'Who may approve changes') === false, 'A user the owner did not allow gets no PIN, and no owner settings');
    $X::$who = $owner;
    $html = $C::render('access', [], false, 0);
    $row = $pinRow(11);
    expect($row && strlen($row->pin_lookup) === 64 && $row->show_mode === 'code' && !$row->seen && strpos($html, '&bull; &bull;') !== false && strpos($html, 'Email me a code') !== false
        && strpos($html, 'card panel panel-default') !== false && strpos($html, 'name="sp_ai" value="1" checked disabled') !== false && !$mail,
        'The owner\'s PIN is made on the first visit, hidden; the settings are locked until a code; the AI consent is on');
    $pin = $A::pin($owner);
    expect(preg_match('/^\d{6}$/D', $pin) && strpos($html, $pin) === false && $A::check(1, 11, $pin) && !$A::check(1, 12, $pin) && !$A::check(2, 21, $pin) && $A::pin($owner) === $pin,
        'The PIN stays the same, works only for its user, and is not on the page before a code');
    $dup = false;
    try { DB::table($A::PINS)->insert(['client_id' => 2, 'user_id' => 21, 'pin_enc' => 'x', 'pin_lookup' => $row->pin_lookup]); } catch (\Throwable $e) { $dup = true; }
    expect($dup, 'No two users of any clients can hold the same PIN (unique index on its keyed hash)');
    $bob = ['user_id' => 21, 'client_id' => 2, 'owner' => true, 'name' => 'Bob Other', 'masquerade' => false];
    expect($A::pin($bob) !== $pin, 'Another client\'s owner gets another PIN');

    // Codes: emailed to the client account, three tries, once; a right code opens the page for 15 minutes.
    $html = $C::render('access', ['token' => 'tok', 'sp_op' => 'code_send'], true, 0);
    $code = $codeOf();
    expect(preg_match('/^\d{6}$/D', $code) && (int) end($mail)['id'] === 1 && end($mail)['customsubject'] === 'Your code for Hosting Access & PIN' && strpos($html, 'We emailed a code') !== false
        && strpos(json_encode(DB::table($A::CODES)->get()), $code) === false, 'A code goes to the email of the client account; only its HMAC is kept');
    $bad = $code === '000000' ? '000001' : '000000';
    $html = $C::render('access', ['token' => 'tok', 'sp_op' => 'code_check', 'sp_code' => $bad], true, 0);
    expect(strpos($html, '2 tries left') !== false && !$A::isOpen($owner), 'A wrong code opens nothing');
    $html = $C::render('access', ['token' => 'tok', 'sp_op' => 'code_check', 'sp_code' => $code], true, 0);
    expect($A::isOpen($owner) && strpos($html, implode(' ', str_split($pin))) !== false && strpos($html, 'name="sp_mode" value="code" checked') !== false && $pinRow(11)->seen
        && strpos($html, 'name="sp_ai" value="1" checked>') !== false, 'The right code shows the PIN and asks how to show it from now on');
    expect(!$A::verify($owner, $code)['ok'], 'A code works once');
    T::$now += $A::OPEN_SECONDS + 1;
    expect(!$A::isOpen($owner) && !$A::mayShow($owner) && strpos($C::render('access', [], false, 0), '&bull; &bull;') !== false, 'After 15 minutes the page is locked again');
    expect(strpos($C::render('access', ['token' => 'tok', 'sp_op' => 'mode', 'sp_mode' => 'always'], true, 0), 'Enter a code first') !== false && $A::mode($owner) === 'code', 'The choice needs a code');
    $C::render('access', ['token' => 'tok', 'sp_op' => 'code_send'], true, 0);
    $C::render('access', ['token' => 'tok', 'sp_op' => 'code_check', 'sp_code' => $codeOf()], true, 0);
    $C::render('access', ['token' => 'tok', 'sp_op' => 'mode', 'sp_mode' => 'always'], true, 0);
    $C::render('access', ['token' => 'tok', 'sp_op' => 'lock'], true, 0);
    expect($A::mode($owner) === 'always' && !$A::isOpen($owner) && strpos($C::render('access', [], false, 0), implode(' ', str_split($pin))) !== false,
        'With "show it without a code" the PIN is shown after the page is locked; settings still need a code');
    $C::render('access', ['token' => 'tok', 'sp_op' => 'code_send'], true, 0);
    $old = $pin;
    $C::render('access', ['token' => 'tok', 'sp_op' => 'code_check', 'sp_code' => $codeOf()], true, 0);
    $html = $C::render('access', ['token' => 'tok', 'sp_op' => 'pin_reset'], true, 0);
    $pin = $A::pin($owner);
    expect($pin !== $old && !$A::check(1, 11, $old) && $A::check(1, 11, $pin) && strpos($html, 'new PIN') !== false, 'A new PIN replaces the old one at once');
    $C::render('access', ['token' => 'tok', 'sp_op' => 'lock'], true, 0);

    // Staff typed the client's PIN: hidden in replies, notes and the text sent on; other numbers and tickets stay.
    DB::$db->exec('CREATE TABLE IF NOT EXISTS tblticketnotes (id INTEGER PRIMARY KEY AUTOINCREMENT, ticketid INTEGER, message TEXT)');
    $other = $pin === '123456' ? '123457' : '123456';
    $staff = $reply(501, "Use pin $pin, KVM PIN: $other, order 9$pin");
    DB::table('tblticketnotes')->insert(['ticketid' => 501, 'message' => "Client says $pin"]);
    DB::table('tblticketnotes')->insert(['ticketid' => 999, 'message' => "Else $pin"]);
    $sent = $X::hidePins(501, "PIN: $pin");
    $notes = [];
    foreach (DB::table('tblticketnotes')->orderBy('id', 'asc')->get() as $n) $notes[] = $n->message;
    expect($sent === 'PIN: ******' && $notes === ['Client says ******', "Else $pin"]
        && DB::table('tblticketreplies')->where('id', $staff)->first()->message === "Use pin ******, KVM PIN: $other, order 9$pin"
        && DB::table($X::TABLE)->where('id', $id)->first()->status === 'offered' && $A::check(1, 11, $pin), 'A PIN typed by staff is hidden, approves nothing and keeps working');

    // An emailed reply (no client-area login): masked in WHMCS at once, not used, and that PIN is replaced.
    $X::$who = [];
    $rid = $reply(501, "Here it is PIN: $pin thanks");
    $X::ticketReply(501, $rid, 1);
    expect(DB::table('tblticketreplies')->where('id', $rid)->first()->message === 'Here it is PIN:****** thanks' && strpos($last(501), 'did not use the PIN') !== false
        && strpos($last(501), 'no longer works') !== false && DB::table($X::TABLE)->where('id', $id)->first()->status === 'offered' && !$A::check(1, 11, $pin),
        'A PIN in an emailed reply is masked, refused and replaced');
    $X::$who = $owner;
    $pin = $A::pin($owner);

    // A wrong PIN counts; the right one from the client area approves the one change open in the ticket.
    $wrong = $pin === '000000' ? '000001' : '000000';
    $r = $X::approve($owner, $wrong, 'page', $id);
    expect(!$r['ok'] && strpos($r['message'], '2 tries left') !== false && strpos($r['message'], 'Hosting Access & PIN') !== false, 'A wrong PIN says how many tries are left and where the PIN is: ' . $r['message']);
    foreach (["PIN:$pin", "Yes, but use 1 GB. PIN:$pin", "No, please do not. PIN:$pin", "Is it safe? PIN:$pin", "> reply with YES\nPIN:$pin"] as $unclear) {
        $rid = $reply(501, $unclear);
        $X::ticketReply(501, 0, 1);
        expect(DB::table($X::TABLE)->where('id', $id)->first()->status === 'offered' && strpos($last(501), 'not a clear yes') !== false && strpos($last(501), $pin) === false
            && strpos(DB::table('tblticketreplies')->where('id', $rid)->first()->message, $pin) === false, 'A right PIN without a clear yes approves nothing: ' . str_replace($pin, '******', $unclear));
    }
    foreach (['YES, PIN:******' => true, 'Yes please go ahead. PIN:******' => true, 'haan kar do PIN:******' => true, 'हाँ, PIN:******' => true, 'Don&#039;t do it, ok? PIN:******' => false, 'yes, if it is free PIN:******' => false,
        'नहीं, ok PIN:******' => false, 'yesterday it broke PIN:******' => false] as $t => $want) {
        expect($X::affirms($t) === $want, 'A clear yes or not: ' . $t);
    }
    $rid = $reply(501, "YES, PIN:$pin");
    $X::ticketReply(501, 0, 1);
    $row = DB::table($X::TABLE)->where('id', $id)->first();
    expect(DB::table('tblticketreplies')->where('id', $rid)->first()->message === 'YES, PIN:******' && $row->status === 'approved' && $row->approved_via === 'ticket' && $row->approved_by === 'Alice Owner'
        && strpos($last(501), 'Approved') !== false && $sites['alice']['ini']['memory_limit'] === $before, 'The PIN from the client area approves; the reply is masked; the change waits to run: ' . $last(501));
    expect(strpos($X::approve($owner, $pin, 'page', $id)['message'], 'no longer waiting') !== false && $N::lockedUntil(1) === 0 && $A::check(1, 11, $pin),
        'An approved change is not approved twice; the PIN stays; the right PIN cleared the count of wrong ones');
    $X::cron();
    expect(DB::table($X::TABLE)->where('id', $id)->first()->status === 'approved', 'The cron leaves a change that was just approved to the request that approved it');
    T::$now += $X::START_AFTER;
    $X::cron();
    $row = DB::table($X::TABLE)->where('id', $id)->first();
    $op = DB::table(T::TABLE)->where('id', (int) $row->op_id)->first();
    $all = implode("\n", $said(501));
    expect($row->status === 'done' && $sites['alice']['ini']['memory_limit'] === '512M' && $op->status === 'kept' && $op->source === 'customer' && (int) $op->source_id === $id
        && (int) $op->client_id === 1 && strpos($op->approved_by, 'customer Alice Owner (PIN, ticket)') !== false, 'Started by the cron when it did not start at once; journal names the customer: ' . json_encode([$row->status, $row->result]));
    expect(strpos($all, 'Done: PHP memory_limit of example.com') !== false && strpos($all, 'You can undo this change until') !== false && strpos($all, '[note] Sahdev: customer change #' . $id) !== false,
        'The customer gets the receipt with the undo deadline; staff get a note with the steps');
    expect(!$X::run($id)['ok'], 'A change runs once');

    // Undo from the client area: its own proposal, approved with the PIN; the form needs the client-area token.
    $html = $C::render('changes', [], false, 0);
    expect(strpos($html, 'Undo</button>') !== false && strpos($html, 'Hosting Access &amp; PIN') !== false, 'The owner sees the change with Undo');
    $html = $C::render('changes', ['token' => 'bad', 'sp_op' => 'undo', 'sp_op_id' => $op->id], true, 0);
    expect(strpos($html, 'expired') !== false && !DB::table($X::TABLE)->where('fix', 'undo')->first(), 'A form without the right token does nothing');
    $html = $C::render('changes', ['token' => 'tok', 'sp_op' => 'undo', 'sp_op_id' => $op->id], true, 0);
    $undo = DB::table($X::TABLE)->where('fix', 'undo')->first();
    expect($undo && (int) $undo->undo_of === (int) $op->id && strpos($html, 'Undo the change</button>') !== false && strpos($html, 'puts back the saved copy') !== false, 'Undo becomes a proposal approved with the PIN');
    $html = $C::render('approve', ['token' => 'tok', 'sp_op' => 'approve', 'sp_pin' => $pin], true, (int) $undo->id);
    T::$now += $X::START_AFTER;
    $X::cron();
    expect(strpos($html, 'Approved') !== false && $sites['alice']['ini']['memory_limit'] === $before && DB::table($X::TABLE)->where('id', $undo->id)->first()->status === 'done'
        && DB::table(T::TABLE)->where('id', $op->id)->first()->status === 'undone', 'Undone with the PIN');

    // The owner allows another user (after a code); that user gets an own PIN, codes reach the owner naming them.
    $html = $C::render('access', ['token' => 'tok', 'sp_op' => 'acl', 'sp_acl' => [12 => ['approve' => '1']]], true, 0);
    expect(strpos($html, 'Enter a code first') !== false && !$X::may($helper, 'approve') && strpos($html, 'Sam Helper (sam@example.com)') !== false && strpos($html, 'Bob') === false,
        'Who may approve needs a code; the owner sees only the users of this account');
    $C::render('access', ['token' => 'tok', 'sp_op' => 'code_send'], true, 0);
    $C::render('access', ['token' => 'tok', 'sp_op' => 'code_check', 'sp_code' => $codeOf()], true, 0);
    $C::render('access', ['token' => 'tok', 'sp_op' => 'acl', 'sp_acl' => [12 => ['approve' => '1']]], true, 0);
    $X::$who = $helper;
    $html = $C::render('access', ['token' => 'tok', 'sp_op' => 'code_send'], true, 0);
    $helperPin = $A::pin($helper);
    expect($X::may($helper, 'approve') && !$X::may($helper, 'undo') && $pinRow(12) && $helperPin !== $pin && strpos($html, 'Ask them for it') !== false
        && (int) end($mail)['id'] === 1 && strpos(end($mail)['customsubject'], 'Sam Helper') !== false && strpos(end($mail)['custommessage'], 'Sam Helper') !== false,
        'An allowed user gets an own PIN; their code goes to the owner, naming them');
    $C::render('access', ['token' => 'tok', 'sp_op' => 'code_check', 'sp_code' => $codeOf()], true, 0);
    $html = $C::render('access', ['token' => 'tok', 'sp_op' => 'acl', 'sp_acl' => [12 => ['approve' => '1', 'undo' => '1']]], true, 0);
    expect(!$X::may($helper, 'undo') && strpos($html, 'Only the owner') !== false && strpos($html, 'Who may approve changes') === false
        && strpos($C::render('access', ['token' => 'tok', 'sp_op' => 'ai', 'sp_ai' => ''], true, 0), 'Only the owner') !== false && $A::aiAllowed(1),
        'Only the owner decides who may approve or undo, and about the AI');
    $X::$who = $owner;

    // Wrong PINs three times: paused, the owner emailed, staff told in the ticket.
    $offer('ABC-123', '256M');
    $id2 = (int) DB::table($X::TABLE)->where('status', 'offered')->first()->id;
    $bad = array_values(array_diff(['000000', '000001', '000002', '000003', '000004'], [$pin, $helperPin]));
    $X::approve($owner, $bad[0], 'page', $id2);
    $X::approve($helper, $bad[1], 'chat', $id2);
    $mails = count($mail);
    $r = $X::approve($owner, $bad[2], 'page', $id2);
    expect(!$r['ok'] && strpos($r['message'], 'paused for 15 minutes') !== false && count($mail) === $mails + 1 && end($mail)['customsubject'] === 'Wrong PINs for a change on your hosting account'
        && strpos($last(501), 'Approvals paused') !== false, 'The third wrong PIN of the account pauses approvals, emails the owner and tells staff');
    expect(strpos($X::approve($owner, $pin, 'page', $id2)['message'], 'paused until') !== false, 'While paused even the right PIN is refused');
    T::$now += $N::COOLDOWN_SECONDS;
    expect($N::lockedUntil(1) === 0, 'After 15 minutes approvals work again');
    DB::table('tblsahdevcli_rate_limits')->where('action_type', 'account_pin_issue')->delete();
    for ($i = 0; $i < $A::CODE_LIMIT; $i++) $A::sendCode($owner);
    expect(strpos($A::sendCode($owner)['message'], 'Many codes') !== false, 'At most ' . $A::CODE_LIMIT . ' codes an hour, so the email cannot be used to flood the owner');
    DB::table('tblsahdevcli_rate_limits')->where('action_type', 'account_pin_issue')->delete();

    // The owner takes the other user off: their PIN goes.
    $C::render('access', ['token' => 'tok', 'sp_op' => 'code_send'], true, 0);
    $C::render('access', ['token' => 'tok', 'sp_op' => 'code_check', 'sp_code' => $codeOf()], true, 0);
    $C::render('access', ['token' => 'tok', 'sp_op' => 'acl', 'sp_acl' => []], true, 0);
    expect(!$pinRow(12) && !$A::check(1, 12, $helperPin) && !$A::eligible($helper), 'A user the owner switches off loses their PIN at once');
    $C::render('access', ['token' => 'tok', 'sp_op' => 'acl', 'sp_acl' => [12 => ['approve' => '1']]], true, 0);
    $helperPin = $A::pin($helper);

    // AI consent: the owner switches it off (with a code); the ticket looks then leave the hosting alone.
    $C::render('access', ['token' => 'tok', 'sp_op' => 'ai', 'sp_ai' => ''], true, 0);
    $calls = [];
    $b = \SahdevCloud\Lib\AccountOps::bundle('example.com', 1, 'web', microtime(true) + 5);
    expect(!$A::aiAllowed(1) && $A::aiAllowed(2) && !$calls && strpos($b['note'], 'switched off') !== false, 'With the consent off, Sahdev\'s AI sends nothing to that client\'s hosting; other clients are unchanged');
    $C::render('access', ['token' => 'tok', 'sp_op' => 'ai', 'sp_ai' => '1'], true, 0);
    expect($A::aiAllowed(1), 'And on again');
    $C::render('access', ['token' => 'tok', 'sp_op' => 'lock'], true, 0);

    // Approved in the chat by the other user; "customer, then staff".
    $X::savePolicy(['levels' => ['php_ini' => 'pin_staff']]);
    $X::$who = $helper;
    expect(strpos($X::chatPin(9, 2, 'PIN:' . $helperPin), 'log in') !== false, 'A chat of another client does not approve');
    DB::table($X::TABLE)->where('id', $id2)->update(['chat_uuid' => '0b1c2d3e-0000-4000-8000-00000000abcd']);
    $r = $X::chatPin(9, 1, 'PIN: ' . $helperPin);
    $X::$who = $owner;
    expect(strpos($r, 'member of our staff') !== false && DB::table($X::TABLE)->where('id', $id2)->first()->status === 'waiting' && DB::table($X::TABLE)->where('id', $id2)->first()->approved_by === 'Sam Helper',
        'With "customer, then staff" the approval waits for staff; the record names the user who approved: ' . $r);
    T::$now += $X::START_AFTER;
    $X::cron();
    $shown = $draw($P::handle(['af_op' => 'look', 'af_domain' => 'example.com', 'af_path' => '/', 'af_for' => 'ABC-123'], 7));
    expect(DB::table($X::TABLE)->where('id', $id2)->first()->status === 'waiting' && strpos($H::render(['tab' => 'offers'], 'tok'), 'Start it now') !== false && strpos($shown, 'is approved by the client and waits') !== false && strpos($shown, 'Ask the customer') !== false
        && strpos($shown, 'Who may make each change') !== false && strpos($shown, 'value="pin_staff" selected') !== false && strpos($shown, 'af_pin_delivery') === false,
        'The cron does not start it; staff see Start it now, Ask the customer and the settings (no PIN delivery choice any more)');
    $state = ['result' => $H::handle(['af_op' => 'run_proposal', 'af_id' => $id2], 7)];
    expect($state['result']['ok'] && $sites['alice']['ini']['memory_limit'] === '256M' && strpos(DB::table(T::TABLE)->orderBy('id', 'desc')->first()->approved_by, 'started by admin 7') !== false,
        'Staff start it; the journal names both: ' . $state['result']['message']);

    // Offers in a chat; offers end; a kind that is off is neither offered nor applied; a change left running is closed.
    $X::savePolicy(['levels' => ['https' => 'off']]);
    $r = $offer('https://whmcs.example/admin/addonmodules.php?module=sahdevcloud&action=live_chat&session=0b1c2d3e-0000-4000-8000-00000000abcd', '384M');
    $chat = DB::table('tblsahdevcli_chat_messages')->orderBy('id', 'desc')->first();
    expect($r['ok'] && $chat && $chat->sender_type === 'assistant' && strpos($chat->message_text, 'send it in this chat') !== false && strpos($chat->message_text, 'Hosting Access & PIN') !== false,
        'Offered in the chat as a Sahdev message that says where the PIN is');
    $id3 = (int) DB::table($X::TABLE)->orderBy('id', 'desc')->first()->id;
    T::$now += $X::OFFER_HOURS * 3600;
    $X::cron();
    expect(DB::table($X::TABLE)->where('id', $id3)->first()->status === 'expired' && strpos($X::approve($owner, $pin, 'page', $id3)['message'], 'no longer waiting for approval') !== false, 'An offer ends after 24 hours');
    $https = $F::survey('example.com')['https'];
    $r = $P::handle(['af_op' => 'apply', 'af_domain' => 'example.com', 'af_fix' => 'https', 'af_value' => '1', 'af_expect' => $https['expect']], 7)['result'];
    $o = $P::handle(['af_op' => 'offer', 'af_domain' => 'example.com', 'af_fix' => 'https', 'af_value' => '1', 'af_expect' => $https['expect'], 'af_for' => 'ABC-123'], 7)['result'];
    expect(!$r['ok'] && strpos($r['message'], 'switched off') !== false && !$o['ok'], 'A kind switched off is neither applied by staff nor offered');
    DB::table($X::TABLE)->where('id', $id3)->update(['status' => 'running', 'touched_at' => T::$now - $X::STALE_AFTER]);
    $X::cron();
    expect(DB::table($X::TABLE)->where('id', $id3)->first()->status === 'failed', 'A change left running with no journal line is closed as not done');
    $X::savePolicy([]);

    // 22b. 6.10.39: the history of changes: what a client sees, what only staff see, Undo and Redo, search, the ticket panel.
    $CH = '\SahdevCloud\Lib\ChangeHistory';
    foreach (DB::table($X::TABLE)->where('status', 'offered')->get() as $o) DB::table($X::TABLE)->where('id', $o->id)->update(['status' => 'expired']);
    $X::$who = $owner;
    $was = $sites['alice']['ini']['memory_limit'];
    $offer('ABC-123', '768M');
    $hid = (int) DB::table($X::TABLE)->orderBy('id', 'desc')->first()->id;
    $CH::said($hid, 'said_before', "The site needs **more memory**.\n<img src=x onerror=alert(1)>");
    $made = 'made' . bin2hex(random_bytes(6)); // stands for a password; never a value in the code
    $CH::keep('look', $hid, 0, ['findings' => 'STAFF NOTE: other site looks hacked', 'model' => 'model-x', 'credits' => 0.0123, 'tokens' => 1200, 'seconds' => 9, 'reply_problems' => [],
        'rounds' => [['said' => 'I look at the file first', 'calls' => [['tool' => 'read_file', 'input' => ['path' => 'wp-config.php', 'password' => $made . '-raw'], 'answer' => "define('DB_PASSWORD', '" . $made . "-file'); fine"]]]]]);
    $C::render('approve', ['token' => 'tok', 'sp_op' => 'approve', 'sp_pin' => $A::pin($owner)], true, $hid);
    T::$now += $X::START_AFTER;
    $X::cron();
    $hop = (int) DB::table(T::TABLE)->where('source', 'customer')->where('source_id', $hid)->first()->id;
    $CH::said($hid, 'said_after', 'The site answers again.');
    expect($hop && $sites['alice']['ini']['memory_limit'] === '768M' && strpos(implode("\n", $said(501)), 'page=access&id=' . $hop . '#change-' . $hop) !== false, 'The receipt in the ticket links to this change: ' . implode("\n", $said(501)));
    expect(strpos($X::historyText($hid), 'See what was changed, or undo it') !== false && strpos($X::historyText($hid), $X::changeLink($hop)) !== false && $X::historyText(999999) === '', 'So does the text under a reply');

    $mine = $CH::forClient($owner, 1, $hop);
    $e = array_values(array_filter($mine['entries'], static function ($x) use ($hop) { return $x['id'] === $hop; }))[0];
    expect(array_keys($e) === ['id', 'domain', 'label', 'at', 'state', 'tone', 'result', 'by', 'why', 'after', 'ticket', 'events', 'redone_as', 'redo_of', 'until', 'can_undo', 'can_redo', 'ask_staff', 'over', 'final', 'steps'],
        'A client gets these fields and no other: ' . implode(', ', array_keys($e)));
    expect($e['can_undo'] && $e['by'] === 'Alice Owner' && $e['ticket'] === ['tid' => 'ABC-123', 'url' => 'viewticket.php?tid=ABC-123&c=key'] && $e['after'] === 'The site answers again.', 'What, who, the ticket and the words of the reply');
    $page = $C::render('access', [], false, $hop);
    $all = json_encode($mine) . $page . $C::render('changes', [], false, 0);
    foreach (['STAFF NOTE', 'model-x', $made, 'read_file', 'wp-config', 'I look at the file', '0.0123', 'admin ', 'Sid', 'Ada', 'staff7', 'cp_user', '>alice<', 'before_state', 'self-test'] as $never) {
        expect(strpos($all, $never) === false, 'A client never gets: ' . $never);
    }
    expect(strpos($page, 'id="change-' . $hop . '"') !== false && strpos($page, 'sahdev-change is-ok is-here') !== false && strpos($page, '<article') < strpos($page, 'Your PIN') && strpos($page, '2 days left (until ') !== false
        && strpos($page, '<strong>more memory</strong>') !== false && strpos($page, '<img') === false && strpos($page, 'Approved with the PIN by Alice Owner') !== false, 'The link opens the page on this change, with the time left; ticket words are escaped');

    // Another client, by the list, the link, Undo and Redo; another user of the account without the right to tickets.
    expect(!in_array($hop, array_column($CH::forClient($bob, 1, $hop)['entries'], 'id'), true) && !$X::askUndo($hop, $bob)['ok'] && !$X::askRedo($hop, $bob)['ok'] && $CH::forClient(['client_id' => 0], 1, $hop)['entries'] === [], 'Another client never gets this change');
    $X::$who = $bob;
    $theirs = $C::render('access', [], false, $hop) . $C::render('changes', [], false, $hop) . $C::render('approve', [], false, $hid);
    expect(strpos($theirs, '768M') === false && strpos($theirs, 'change-' . $hop) === false && strpos($theirs, 'more memory') === false && strpos($theirs, 'There is no such change for this account') !== false, 'Nor through any page or number in the address');
    $e = $CH::forClient($helper, 1, $hop)['entries'][0];
    expect($e['ticket'] === null && $e['why'] === '' && $e['after'] === '' && $CH::forClient(['tickets' => true] + $helper, 1, $hop)['entries'][0]['ticket']['tid'] === 'ABC-123', 'A user without the right to tickets sees the change, not the ticket or its words');
    $X::$who = ['masquerade' => true] + $owner;
    $page = $C::render('access', [], false, $hop);
    expect(strpos($page, 'id="change-' . $hop . '"') !== false && strpos($page, 'value="undo"') === false && strpos($page, 'Can be undone: 2 days left') !== false && !$X::askUndo($hop, $X::$who)['ok'], 'An admin logged in as the client sees the history and cannot undo there');
    $X::$who = $owner;

    // Undo with the PIN, then Redo with the PIN; the undo hours start again.
    $ask = static function (string $op, int $id) use ($C, $X, $A, $owner) {
        $C::render('access', ['token' => 'tok', 'sp_op' => $op, 'sp_op_id' => $id], true, $id);
        $p = DB::table($X::TABLE)->where('fix', $op)->where('undo_of', $id)->orderBy('id', 'desc')->first();
        if (!$p) return 0;
        $C::render('approve', ['token' => 'tok', 'sp_op' => 'approve', 'sp_pin' => $A::pin($owner)], true, (int) $p->id);
        T::$now += $X::START_AFTER;
        $X::cron();

        return (int) $p->id;
    };
    $ask('undo', $hop);
    $e = $CH::forClient($owner, 1, $hop)['entries'][0];
    expect($sites['alice']['ini']['memory_limit'] === $was && $e['state'] === 'Undone' && $e['can_redo'] && !$e['can_undo'] && end($e['events'])['what'] === 'Undone by Alice Owner', 'Undone with the PIN: ' . json_encode($e['events']));
    expect(strpos($C::render('access', [], false, $hop), '>Redo</button>') !== false && $CH::forClient($helper, 1, $hop)['entries'][0]['can_redo'], 'The client who undid it may make it again');
    $rp = $ask('redo', $hop);
    $again = (int) DB::table(T::TABLE)->where('redo_of', $hop)->first()->id;
    $list = $CH::forClient($owner);
    $page = $C::render('approve', [], false, $rp);
    expect($sites['alice']['ini']['memory_limit'] === '768M' && $list['entries'][0]['id'] === $again && $list['entries'][0]['can_undo'] && $list['entries'][0]['why'] !== '' && $list['entries'][1]['redone_as'] === $again && !$list['entries'][1]['can_redo'],
        'Made again as a change of its own, with its own undo, from the same ticket');
    expect(strpos($page, '<strong>Done</strong>') !== false && strpos($page, '#change-' . $again) !== false && strpos(implode("\n", $said(501)), 'Made again by Alice Owner: ') !== false && !$X::askRedo($hop, $owner)['ok'], 'The page and the ticket say so; it is not made twice: ' . implode("\n", $said(501)));

    // 6.10.52: undo and redo stand in the ticket as the client's own message, and the status stays.
    $own = array_values(array_filter($api, static function ($c) { return $c[0] === 'AddTicketReply' && isset($c[1]['clientid']); }));
    $status = array_values(array_filter($api, static function ($c) { return $c[0] === 'UpdateTicket'; }));
    $own = array_slice($own, -2);
    $status = array_slice($status, -2);
    expect(count($own) === 2 && strpos($own[0][1]['message'], 'Undone by Alice Owner: ') === 0 && $own[1][1]['clientid'] === 1 && !isset($own[1][1]['adminusername']) && count($status) === 2 && $status[1][1]['status'] === 'Open',
        'Undo and redo come from the client: ' . json_encode([$own, $status]));

    // Staff undo: the client reads "our support team", and does not redo what staff took back.
    $r = $H::handle(['af_op' => 'undo', 'af_id' => $again], 7);
    $by = array_values(array_filter($api, static function ($c) { return $c[0] === 'AddTicketReply' && strpos($c[1]['message'], 'Our staff undid') === 0; }));
    expect($by && end($by)[1]['adminusername'] === 'Sid Staff' && end($by)[2] === 'staff7', 'A staff undo comes from the staff member who did it: ' . json_encode($by));
    $e = $CH::forClient($owner)['entries'][0];
    expect($r['ok'] && $sites['alice']['ini']['memory_limit'] === $was && !$e['can_redo'] && !$X::askRedo($again, $owner)['ok'] && end($e['events'])['what'] === 'Undone by our support team'
        && strpos(json_encode($e), 'Sid') === false, 'Staff undo is shown without a name and stays with staff: ' . json_encode($e['events']));
    $r = $H::handle(['af_op' => 'redo', 'af_id' => $again], 7);
    $third = (int) $r['id'];
    expect($r['ok'] && $third && $sites['alice']['ini']['memory_limit'] === '768M', 'Staff redo from the staff page: ' . $r['message']);

    // The staff page: search, filters, the record; passwords masked.
    $ids = static function (array $f) { return array_column(T::entries($f + ['per_page' => 50])['entries'], 'id'); };
    expect(in_array($hop, $ids(['q' => 'ABC-123']), true) && in_array($third, $ids(['q' => 'ABC-123']), true) && !in_array($id, $ids(['ticket_id' => 501]), true) && $ids(['q' => '#' . $hop]) === [$hop]
        && in_array($hop, $ids(['q' => '768M']), true) && in_array($hop, $ids(['q' => 'Alice Own']), true) && $ids(['q' => 'nothing like this']) === [] && $ids(['ticket_id' => 502]) === [], 'Search by ticket, number, words and client');
    expect(in_array($hop, $ids(['who' => 'customer']), true) && !in_array($hop, $ids(['who' => 'staff']), true) && in_array($hop, $ids(['state' => 'undone']), true) && !in_array($hop, $ids(['state' => 'kept']), true) && in_array($hop, $ids(['days' => 7]), true), 'Filters');
    $page = $H::render(['change' => (string) $hop], 'tok');
    foreach (['STAFF NOTE: other site looks hacked', 'model-x', 'read_file', 'I look at the file first', 'The site answers again.', 'Alice Owner', 'ABC-123', '[hidden]'] as $has) {
        expect(strpos($page, $has) !== false, 'The staff record has: ' . $has);
    }
    expect(strpos($page, $made) === false && strpos($page, '<img src=x') === false, 'Passwords are hidden in the record, and its text is escaped');
    expect(strpos($H::render(['q' => '"><script>x'], 'tok'), '<script>x') === false && strpos($H::render(['tab' => 'offers', 'offer' => (string) $hid], 'tok'), 'STAFF NOTE') !== false, 'The search box is escaped; an offer has the record too');
    $stored = DB::table($CH::TABLE)->where('proposal_id', $hid)->first();
    expect(strpos($stored->data, 'STAFF') === false, 'The record is stored packed and encrypted');
    $panel = $H::ticketPanel(501, true);
    expect(strpos($panel, 'change=' . $third) !== false && strpos($panel, 'Hosting changes of this ticket') !== false && strpos($H::ticketPanel(501, false), 'href') === false && $H::ticketPanel(502, true) === '', 'The ticket panel lists the changes of its ticket only');

    // 6.10.40: the page shows the stored step itself, not only the words of the AI about it.
    $S = '\SahdevCloud\Lib\ChangeSteps';
    $save = static function (array $args, $edit = null, string $summary = 'Change X to Y') {
        return json_encode([['service_id' => 1, 'cp_user' => 'alice', 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => $args + ['dir' => '/home/alice/public_html/', 'file' => 'index.php'], 'summary' => $summary] + ($edit === null ? [] : ['edit' => $edit])]);
    };
    $st = $S::of('mcp', $save([], ['find' => "one\r\nold line\r\nthree", 'replace' => "one\nnew line\nadded\nthree"]))[0];
    expect($st['file'] === 'public_html/index.php' && $st['lines'] === [[' ', 'one'], ['-', 'old line'], ['+', 'new line'], ['+', 'added'], [' ', 'three']] && !$st['bad'] && $st['warn'] === '', 'An edit is shown as the file, what goes and what comes');
    expect($S::of('mcp', $save([], ['find' => "a\nb", 'replace' => '']))[0]['lines'] === [['-', 'a'], ['-', 'b']] && $S::of('mcp', $save([], ['find' => 'a', 'replace' => "a\na"]))[0]['lines'] === [[' ', 'a'], ['+', 'a']], 'Text taken out, and a line added beside the same line');
    $whole = $S::of('mcp', $save(['content' => "<?php\necho 1;"]))[0];
    expect($whole['lines'] === [['+', '<?php'], ['+', 'echo 1;']] && strpos($whole['note'], 'Everything') === 0 && $S::of('mcp', $save(['content' => '']))[0]['warn'] === 'This leaves the file empty.', 'A whole new text says that it replaces everything; an empty one says so');
    $hidden = $S::of('mcp', $save([], ['find' => "define('DB_PASSWORD', '" . $made . "-old');", 'replace' => "define('DB_PASSWORD', '" . $made . "-new');"]))[0];
    expect(strpos(json_encode($hidden), $made) === false && strpos($hidden['warn'], 'hidden value') !== false, 'A password is hidden, and the page says that only a hidden value changes');
    $long = $S::of('mcp', $save(['content' => str_repeat("x\n", 999) . 'x']))[0];
    expect(count($long['lines']) === $S::MAX_LINES && $long['more'] === 1000 - $S::MAX_LINES && strpos($S::html([$long]), $long['more'] . ' more lines are not shown') !== false, 'A long text is cut, and the page says how much');
    $op = $S::of('mcp', json_encode([['tool' => 'cpanel_fileman_fileop', 'arguments' => ['op' => 'chmod', 'sourcefiles' => 'public_html/a.php', 'metadata' => '0644', 'db_password' => $made, 'force' => true], 'summary' => 'Set it right']]))[0];
    expect($op['fields'] === [['Action', 'chmod'], ['File', 'public_html/a.php'], ['Value', '0644'], ['Db password', '[hidden]'], ['Force', 'yes']] && $S::of('php_ini', '{"value":"768M"}') === [] && $S::of('mcp', 'not json') === [] && $S::of('mcp', '["x"]') === [], 'Any other tool shows the values it sets');

    $gone = $S::of('mcp', $save([], ['find' => "throw x;\n", 'replace' => '']))[0];
    expect($gone['lines'] === [['-', 'throw x;']] && strpos($S::html([$gone]), 'New text') === false && strpos($S::html([$st]), 'New text') !== false, 'A line taken out is one line, and nothing is said about a new text');
    expect($S::of('mcp', $save([], ['find' => "a\n", 'replace' => "b\n"]))[0]['lines'] === [['-', 'a'], ['+', 'b']] && $S::of('mcp', $save([], ['find' => "a\n", 'replace' => 'a']))[0]['lines'] === [[' ', 'a'], ['-', '']]
        && $S::of('mcp', $save(['content' => "a\n"]))[0]['lines'] === [['+', 'a']], 'The line end that closes a text is no line of its own, unless it is what changes');
    $at = static function (string $path) use ($S) { return $S::of('mcp', json_encode([['cp_user' => 'alice', 'tool' => 'cpanel_x_rename', 'arguments' => ['source' => $path], 'summary' => 'x']]))[0]['fields'][0][1]; };
    expect($at('/home/alice/public_html/a.html') === 'public_html/a.html' && $at('/home2/alice/a, /home2/alice/b') === 'a, b' && $at('/home/alice') === '/home/alice', 'The client reads paths from the own home folder on');
    expect($at('/home/bob/public_html/a') === '/home/bob/public_html/a' && $at('/home/alice2/a') === '/home/alice2/a' && $at('/backup/home/alice/a') === '/backup/home/alice/a'
        && $S::of('mcp', $save(['dir' => '/home/bob/public_html', 'content' => 'x']))[0]['file'] === '/home/bob/public_html/index.php', 'A path into another account or place stays whole');

    $offer = static function (array $r) use ($X) { return (int) DB::table($X::TABLE)->insertGetId($r + ['client_id' => 1, 'service_id' => 1, 'domain' => 'alice.example', 'path' => '/', 'fix' => 'mcp', 'input' => '[]', 'label' => 'Change X to Y', 'one_way' => 0, 'undo_of' => 0, 'op_id' => 0,
        'status' => 'offered', 'ticket_id' => 501, 'chat_uuid' => '', 'created_by' => 'Autopilot', 'created_at' => T::$now, 'expires_at' => T::$now + 3600, 'touched_at' => T::$now, 'approved_by' => '', 'approved_via' => '', 'approved_at' => 0, 'events' => '[]', 'result' => '', 'said_before' => 'The page is broken <b>x</b>', 'said_after' => '']); };
    $see = static function (int $id) use ($C) { return $C::render('approve', [], false, $id); };
    DB::table($X::TABLE)->where('fix', 'mcp')->where('status', 'offered')->update(['status' => 'withdrawn']);
    $levels = $X::policy()['levels'];
    $X::savePolicy(['levels' => ['mcp' => 'pin'] + $levels]);
    $o1 = $offer(['input' => $save([], ['find' => 'old <i>', 'replace' => 'new <i>'])]);
    $page = $see($o1);
    expect(strpos($page, '<del class="cs-line">old &lt;i&gt;</del><ins class="cs-line">new &lt;i&gt;</ins>') !== false && strpos($page, 'The page is broken &lt;b&gt;') !== false && strpos($page, 'After you approve') !== false && strpos($page, 'value="approve"') !== false, 'The approval page shows what is wrong, the old and the new text, and what follows, all escaped');
    $page = $C::render('approve', ['token' => 'tok', 'sp_op' => 'approve', 'sp_pin' => '000 00'], true, $o1);
    expect(strpos($page, 'Wrong PIN. 2 tries left') > strpos($page, 'id="approve"') && substr_count($page, 'Wrong PIN.') === 1, 'A wrong PIN is said where the PIN is typed');
    \SahdevCloud\Lib\ClientPin::clear(1);
    $o2 = $offer(['input' => $save([])]);
    $page = $see($o2);
    expect(strpos($page, 'does not say what to write') !== false && strpos($page, 'cannot be approved') !== false && strpos($page, 'value="approve"') === false, 'An offer without its text says so and has no approve button');
    $X::$who = $helper;
    DB::table($X::ACL)->where('client_id', 1)->where('user_id', 12)->update(['can_approve' => 0, 'can_undo' => 0]);
    $page = $see($o1);
    expect(strpos($page, 'old &lt;i&gt;') === false && strpos($page, 'The page is broken') === false && strpos($page, 'has not allowed you') !== false, 'A user who may not approve sees neither the text of a file nor the ticket');
    $X::$who = $owner;
    foreach (['waiting' => 'Our support team starts the change', 'running' => 'http-equiv="refresh"', 'declined' => 'Nothing was changed.', 'withdrawn' => 'No longer offered', 'failed' => 'This was not done.'] as $status => $words) {
        $page = $see($offer(['status' => $status, 'approved_by' => 'Alice Owner', 'approved_at' => T::$now, 'result' => 'raw panel error']));
        expect(strpos($page, $words) !== false && strpos($page, 'value="approve"') === false && strpos($page, 'raw panel error') === false, 'The page of an offer that is ' . $status);
    }
    $page = $see($offer(['expires_at' => T::$now - 1]));
    expect(strpos($page, 'The offer has ended') !== false && strpos($page, 'value="approve"') === false && strpos($page, 'Look and decide') !== false, 'An offer past its time is over, and one that still waits is shown under it');
    $two = json_decode($save(['content' => 'a']), true);
    $page = $see($offer(['input' => json_encode([$two[0], $two[0]]), 'status' => 'done', 'op_id' => $hop, 'events' => json_encode([['at' => 1, 'what' => 'Ran: failed']])]));
    expect(strpos($page, 'Not finished') !== false && strpos($page, 'Not every step worked') !== false, 'Two steps of which one failed are not called done');
    $page = $H::render(['offer' => (string) $o1], 'tok');
    expect(strpos($page, 'What will change, as the client sees it') !== false && strpos($page, '<ins class="cs-line">new &lt;i&gt;</ins>') !== false, 'Staff see the same text');
    DB::table($X::TABLE)->where('id', '>=', $o1)->delete();
    $X::savePolicy(['levels' => $levels]);

    // Size, age, the end of the undo hours.
    $CH::keep('look', 777, 0, ['findings' => str_repeat('é', 9000), 'rounds' => array_fill(0, 60, ['said' => str_repeat('x', 5000), 'calls' => []])]);
    $big = $CH::details(777, 0)[0]['data'];
    expect(strlen(json_encode($big, JSON_UNESCAPED_UNICODE)) <= $CH::MAX_BYTES && strpos($big['findings'], '(9000 characters)') !== false && count($big['rounds']) === 60, 'A long record is cut to size and stays readable');
    $clock = T::$now;
    T::$now += T::UNDO_HOURS * 3600 + 60;
    $e = $CH::forClient($owner, 1, $hop);
    $page = $C::render('access', [], false, $third);
    expect(count($e['entries']) >= 3 && strpos($page, 'Can no longer be undone.') !== false && strpos($page, 'value="undo"') === false && strpos($page, 'value="redo"') === false && !$X::askUndo($third, $owner)['ok'], 'After 48 hours the change stays in the list, without Undo');
    T::$now = $clock + $CH::KEEP_DAYS * 86400 + 60;
    $CH::prune();
    expect($CH::details($hid, $hop) === [] && in_array($hop, array_column($CH::forClient($owner, 1, $hop)['entries'], 'id'), true) && strpos($H::render(['change' => (string) $hop], 'tok'), 'There is no detailed record') !== false, 'After 90 days the record goes and the change stays');
    T::$now = $clock;
    DB::table(T::TABLE)->where('id', $third)->update(['kind' => 'mcp', 'via' => 'fix_chat']);
    $e = $CH::forClient($owner, 1, $third)['entries'][0];
    expect($e['ask_staff'] && !$e['can_undo'] && strpos($X::askUndo($third, $owner)['message'], 'Only our support team can undo') === 0, 'What only staff can take back says so');
    DB::table(T::TABLE)->where('id', $third)->update(['kind' => 'php_ini', 'via' => 'site_fixes']);
    $H::handle(['af_op' => 'undo', 'af_id' => $third], 7);
    for ($i = 0; $i < 12; $i++) {
        DB::table(T::TABLE)->insert(['server_id' => 1, 'client_id' => 2, 'cp_user' => 'bob', 'domain' => 'example.net', 'kind' => 'file', 'target' => '{}', 'label' => 'enable_dark_mode', 'status' => 'closed', 'source' => 'staff',
            'approved_by' => 'Sid Staff (#7)', 'opened_at' => T::$now, 'closed_at' => T::$now, 'undo_until' => 0, 'steps' => '[]', 'result' => 'raw panel error']);
    }
    $X::$who = $bob;
    $page = $C::render('changes', [], false, 0, 2);
    expect(strpos($page, 'Page 2 of 2') !== false && strpos($page, 'Newer') !== false && strpos($page, 'Enable dark mode') !== false && strpos($page, 'our support team') !== false && strpos($page, 'raw panel error') === false && strpos($page, 'Sid') === false,
        'Pages; a bare tool name reads as words; staff names and raw results stay with staff');
    DB::table(T::TABLE)->where('label', 'enable_dark_mode')->delete();

    $X::$api = null; $X::$who = null; $C::$token = null; $A::$session = null;

    // 23. Lane B (6.9.38): SSH as the customer's own user, with a key that lives for one request.
    $Sh = '\SahdevCloud\Lib\AccountShell';
    DB::table(T::SERVERS)->where('server_id', 1)->update(['passed' => 1]);
    $Sh::ensureSchema(); $Sh::ensureSchema();
    expect(DB::schema()->hasTable($Sh::KEYS) && DB::schema()->hasColumn(T::SERVERS, 'ssh_hostkey') && DB::schema()->hasColumn(T::SERVERS, 'ssh_from'), 'The key table and the shell columns are made');
    // The customer's own lines: another key, a comment, CRLF, options, and no last newline. Not real keys.
    $own = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFakeCustomerKeyNotRealNotRealNotRealNotReal alice@laptop\r\n# my backup key\ncommand=\"/bin/true\" ssh-rsa AAAAB3NzaFakeNotReal backup";
    $keys = "$home/.ssh/authorized_keys";
    $files[$keys] = $own;
    $hostKey = static function ($fill) { return 'ssh-ed25519 ' . base64_encode("\0\0\0\x0bssh-ed25519\0\0\0\x20" . str_repeat($fill, 32)); };
    $sshw = ['down' => false, 'ip' => '198.51.100.7', 'hostkey' => $hostKey("\x11"), 'modes' => [], 'isdir' => [], 'links' => [], 'chmod_fails' => false, 'slow' => '',
        'commands' => [], 'programs' => [], 'logins' => [], 'connects' => [], 'wp' => true, 'du_lines' => 3];
    $Sh::$connect = static function ($host, $port, $seconds) use (&$files, &$sshw) { return new FakeSsh($host, $port, $files, $sshw); };
    $cleanKeys = static function () use ($Sh) { return DB::table($Sh::KEYS)->whereIn('status', ['adding', 'added', 'left'])->first() === null; };

    expect(!$Sh::ready(1) && strpos($Sh::looks('example.com')['error'], 'Test the customer') !== false && $sshw['connects'] === [], 'Before the shell test: no login, and the page says why');
    DB::table(T::SERVERS)->where('server_id', 2)->update(['passed' => 0]);
    expect(isset($Sh::selfTest('nobody.example.org', 22, false, 'admin 1')['error']) && isset($Sh::selfTest('example.com', 0, false, 'admin 1')['error'])
        && strpos($Sh::selfTest('second.example.org', 22, false, 'admin 1')['error'] ?? '', 'Test this server') !== false, 'An unknown domain, a wrong port, and a server without the panel test are refused');
    DB::table(T::SERVERS)->where('server_id', 2)->update(['passed' => 1]);

    // An account without a shell: nothing is written, nothing connects.
    $world['shells']['alice'] = '/usr/local/cpanel/bin/noshell';
    $t = $Sh::selfTest('example.com', 22, false, 'admin 1');
    expect(!$t['passed'] && strpos(end($t['steps'])['note'], 'never switches that on') !== false && $files[$keys] === $own && $sshw['connects'] === [] && !$Sh::ready(1),
        'No shell: Sahdev never switches it on, adds no key, and does not connect');
    $world['shells']['alice'] = '/bin/bash';

    // The test passes, and leaves the customer's file exactly as it was.
    $t = $Sh::selfTest('www.example.com', 2222, false, 'admin 1');
    $srv = DB::table(T::SERVERS)->where('server_id', 1)->first();
    $names = array_column($t['steps'], 'name');
    expect($t['passed'] && $t['lane'] === 'b' && count($t['steps']) === 16 && $Sh::ready(1), 'The shell test passes: ' . implode(' / ', array_map(static function ($s) { return ($s['ok'] ? 'OK ' : 'FAILED ') . $s['name'] . ': ' . $s['note']; }, $t['steps'])));
    expect($srv->ssh_from === '198.51.100.7' && $srv->ssh_hostkey === $sshw['hostkey'] && (int) $srv->ssh_port === 2222 && $sshw['connects'][0] === 'web1.example.net:2222',
        'It keeps the address WHMCS connects from, the server\'s SSH key and the port');
    expect($sshw['logins'][0] === 'alice open' && count(array_unique(array_slice($sshw['logins'], 1))) === 1 && $sshw['logins'][1] === 'alice from', 'Only the first login is not limited to an address; every later key has from=');
    expect($files[$keys] === $own && $cleanKeys(), 'The customer\'s allowed keys file is byte for byte as before, and every key of Sahdev\'s is taken out');
    expect(!isset($files["$home/.sahdev-server-test"]) && DB::table(T::TABLE)->where('kind', 'mode')->where('source', 'selftest')->where('lane', 'b')->where('status', 'undone')->first() !== null,
        'The permission change was a journaled lane B change, undone, and the test file removed');
    expect(in_array(['chmod', '600', '--', '.sahdev-server-test'], $sshw['programs'], true) && in_array(['chmod', '644', '--', '.sahdev-server-test'], $sshw['programs'], true), 'chmod ran to 600 and back to 644');
    expect(strpos(json_encode($t['trace']), 'ssh id -un') !== false && strpos(json_encode($t), 'BEGIN OPENSSH PRIVATE') === false, 'Each SSH command is in the call list; no private key anywhere');
    $tools = new ReflectionMethod(\SahdevCloud\Lib\DiagnosticSettings::class, 'renderServerTest');
    $tools->setAccessible(true);
    ob_start();
    $tools->invoke(null, $t, static function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); });
    $shown = ob_get_clean();
    expect(strpos($shown, 'passed the shell test') !== false && strpos($shown, 'from 198.51.100.7') !== false && strpos($shown, 'SHA256:') !== false && strpos($shown, 'name="account_shell_test"') !== false,
        'Diagnostic Tools shows the shell result and the server\'s key');

    // Another server key: no login; with the box ticked the test takes the new one.
    $first = $sshw['hostkey'];
    $sshw['hostkey'] = $hostKey("\x22");
    $acctA = G::byDomain('example.com');
    $o = $Sh::open($acctA, microtime(true) + 30);
    expect(!$o['ok'] && strpos($o['error'], 'is not the one seen') !== false && $files[$keys] === $own && $cleanKeys(), 'A server showing another SSH key gets no login, and the key line is taken out');
    $t = $Sh::selfTest('example.com', 2222, false, 'admin 1');
    expect(!$t['passed'] && !$Sh::ready(1) && $files[$keys] === $own, 'The test fails too, unless the change is confirmed');
    $t = $Sh::selfTest('example.com', 2222, true, 'admin 1');
    expect($t['passed'] && DB::table(T::SERVERS)->where('server_id', 1)->first()->ssh_hostkey === $sshw['hostkey'] && strpos($t['steps'][5]['note'], 'accepted because the box was ticked') !== false, 'With the box ticked the new key is kept');

    // From another address the limited key does not work.
    $sshw['ip'] = '203.0.113.9';
    $o = $Sh::open($acctA, microtime(true) + 30);
    expect(!$o['ok'] && strpos($o['error'], 'did not let Sahdev') !== false && $files[$keys] === $own && $cleanKeys(), 'From another address the key is refused, and taken out');
    $sshw['ip'] = '198.51.100.7';

    // The shell look: versions, WordPress, the app, and files and folders others may write to.
    $pub = "$home/public_html";
    $sshw['modes'] = [$pub => '777', "$pub/index.php" => '666', "$pub/run.cgi" => '775', "$pub/ok.php" => '644', "$pub/wp-content" => '755', "$pub/evil" => '777'];
    $sshw['isdir'] = [$pub => 1, "$pub/wp-content" => 1];
    $sshw['links'] = ["$pub/evil" => 1];
    $look = $Sh::looks('example.com');
    $found = array_map(static function ($w) { return $w['path'] . ' ' . $w['mode'] . '>' . $w['to']; }, $look['writable']);
    sort($found);
    expect(empty($look['error']) && $found === ['public_html 777>755', 'public_html/index.php 666>644', 'public_html/run.cgi 775>755'], 'Writable files and folders are found, links are not: ' . json_encode($found));
    $titles = implode(' | ', array_column($look['items'], 'title'));
    expect(strpos($titles, 'WordPress plugins') !== false && strpos($titles, 'Packages of the app "shop"') !== false && strpos($titles, 'Sizes in the home folder') !== false, 'The look reads versions, WordPress and the Node app');
    expect(strpos(json_encode($look), 'not-a-real-shell-secret') === false && strpos(json_encode($look), 'Cannot find module') !== false, 'A secret in the output is removed; the error stays');
    expect($files[$keys] === $own && $cleanKeys(), 'After the look the key is out again');

    // A permissions fix from Site Fixes: worked out again on the server, journaled, undone on request.
    $fix = ['af_op' => 'apply', 'af_domain' => 'example.com', 'af_fix' => 'mode', 'af_target' => 'public_html/index.php', 'af_value' => '644', 'af_expect' => hash('sha256', '666')];
    $r = $P::handle(array_merge($fix, ['af_value' => '600']), 1)['result'];
    expect(!$r['ok'] && strpos($r['message'], 'only takes write access away') !== false && $sshw['modes']["$pub/index.php"] === '666', 'Only the permissions Sahdev offers are set');
    foreach (['../etc/passwd', 'public_html/../../bob', ''] as $bad) {
        expect(!$P::handle(array_merge($fix, ['af_target' => $bad]), 1)['result']['ok'], 'A path outside the account is refused: ' . $bad);
    }
    $r = $P::handle(array_merge($fix, ['af_expect' => hash('sha256', '777')]), 1)['result'];
    expect(!$r['ok'] && strpos($r['message'], 'changed since Sahdev looked') !== false, 'Permissions that changed since the look are not overwritten');
    $r = $P::handle($fix, 1)['result'];
    $op = DB::table(T::TABLE)->where('id', $r['id'])->first();
    expect($r['ok'] && $r['status'] === 'kept' && $sshw['modes']["$pub/index.php"] === '644' && $op->kind === 'mode' && $op->lane === 'b' && $files[$keys] === $own && $cleanKeys(),
        'The fix is made, read back, kept with undo, and the key is out again: ' . $r['message']);
    $u = T::undo((int) $r['id'], 'admin 1');
    expect($u['ok'] && $sshw['modes']["$pub/index.php"] === '666' && $files[$keys] === $own, 'Undo puts the old permissions back');
    $sshw['chmod_fails'] = true;
    $r = $P::handle($fix, 1)['result'];
    expect(!$r['ok'] && $r['status'] === 'failed' && $sshw['modes']["$pub/index.php"] === '666' && $cleanKeys(), 'A refused chmod is a failed change, nothing changed');
    $sshw['chmod_fails'] = false;
    $acctA['homedir'] = $home;
    $r = $Sh::modePut($acctA, $home, 'public_html', '644', microtime(true) + 30);
    expect(!$r['ok'] && $r['stage'] === 'refused' && $sshw['modes'][$pub] === '777', 'A folder is never set so its owner cannot open it');
    $Sh::closeAll();
    $plan = $F::plan('example.com', 'mode', ['target' => 'public_html/run.cgi', 'value' => '755', 'expect' => hash('sha256', '775')], '/', 1);
    $Sh::closeAll();
    expect($plan['ok'] && !$plan['one_way'] && $plan['change']['after'] === '755' && isset($X::KINDS['mode']), 'The fix can be offered to the customer like any other change, with undo');
    $shown = $draw(['shell' => $look, 'domain' => 'example.com', 'for' => 'ABC-123']);
    expect(strpos($shown, 'name="af_fix" value="mode"') !== false && strpos($shown, 'value="public_html/run.cgi"') !== false && strpos($shown, 'Ask the customer') !== false
        && strpos($shown, 'value="shell"') !== false && strpos($shown, 'through the customer\'s shell') !== false, 'Site Fixes shows each fix with Apply and Ask the customer');

    // Only the closed list runs, each word quoted; time and size limits.
    $q = $Sh::look($acctA, 'log', $home, "x'; touch /tmp/pwned; echo '", microtime(true) + 30);
    expect(end($sshw['programs']) === ['tail', '-n', '200', '--', "x'; touch /tmp/pwned; echo '"], 'A quote in a name stays one word: ' . end($sshw['commands']));
    $n = count($sshw['programs']);
    foreach ([['rm', $home, ''], ['log', '/etc', 'passwd'], ['log', $home, '../../etc/passwd'], ['log', $home, '-rf'], ['log', $home, "a\nb"], ['log', $home, '/etc/passwd']] as $c) {
        expect(!$Sh::look($acctA, $c[0], $c[1], $c[2], microtime(true) + 30)['ok'], 'Refused before it runs: ' . json_encode($c));
    }
    expect(count($sshw['programs']) === $n, 'Nothing refused reached the server');
    $sshw['du_lines'] = 20000;
    $big = $Sh::look($acctA, 'sizes', $home, '', microtime(true) + 30);
    expect($big['ok'] && $big['cut'] && strlen($big['out']) <= $Sh::MAX_OUTPUT, 'A long answer is cut at ' . $Sh::MAX_OUTPUT . ' bytes');
    $sshw['slow'] = 'du';
    $slow = $Sh::look($acctA, 'sizes', $home, '', microtime(true) + 30);
    expect(!$slow['ok'] && strpos($slow['error'], 'longer than') !== false, 'A command that runs too long is stopped');
    $sshw['slow'] = ''; $sshw['du_lines'] = 3;
    $Sh::closeAll();
    expect($files[$keys] === $own && $cleanKeys(), 'Closing takes the key out');

    // An account without a .ssh folder: the panel makes it, and only an empty file stays.
    $files['/home/bob/public_html/index.html'] = 'hello';
    $world['no_mkdir'] = true;
    $b = $Sh::looks('other.example.net');
    expect(strpos($b['error'] ?? '', 'no .ssh folder') !== false && !isset($files['/home/bob/.ssh/authorized_keys']), 'A server that cannot make the folder: said so, nothing left');
    $world['no_mkdir'] = false;
    $b = $Sh::looks('other.example.net');
    expect(empty($b['error']) && ($files['/home/bob/.ssh/authorized_keys'] ?? null) === '' && $cleanKeys(), 'With the folder made, only an empty allowed keys file stays');

    // The cron takes out a line a request could not.
    $now = T::$now;
    $left = (int) DB::table($Sh::KEYS)->insertGetId(['server_id' => 1, 'service_id' => 10, 'cp_user' => 'alice', 'status' => 'added', 'opened_at' => $now, 'expires_at' => $now + 900, 'removed_at' => 0, 'note' => '']);
    $files[$keys] = $own . "\nfrom=\"198.51.100.7\"," . $Sh::OPTIONS . " ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFakeLeftNotReal sahdev-$left-" . ($now + 900) . "\n";
    T::cron();
    expect(strpos($files[$keys], "sahdev-$left-") !== false, 'A key line still in its 15 minutes is left alone');
    T::$now += 1000;
    T::cron();
    expect($files[$keys] === $own . "\n" && DB::table($Sh::KEYS)->where('id', $left)->first()->status === 'removed', 'After its 15 minutes the cron takes it out, and only it');
    $gone = (int) DB::table($Sh::KEYS)->insertGetId(['server_id' => 1, 'service_id' => 999, 'cp_user' => 'zed', 'status' => 'added', 'opened_at' => T::$now, 'expires_at' => T::$now + 900, 'removed_at' => 0, 'note' => '']);
    T::$now += 1000; T::cron();
    expect(DB::table($Sh::KEYS)->where('id', $gone)->first()->status === 'left', 'A line of a service that is gone is tried again');
    T::$now += $Sh::GIVE_UP_AFTER; T::cron();
    expect(DB::table($Sh::KEYS)->where('id', $gone)->first()->status === 'gave_up', 'After a day the cron gives up and tells staff');
    $files[$keys] = $own;
    $Sh::$connect = null;

    // 24. Lane C (6.9.39): the root helper, reached as the account's own user through WHM.
    $Hl = '\SahdevCloud\Lib\AccountHelper';
    $Fx = '\SahdevCloud\Lib\AccountFixes';
    $hw = &$world['helper'];
    $row = static function ($id) { return DB::table(T::TABLE)->where('id', $id)->first(); };
    $Hl::ensureSchema(); $Hl::ensureSchema();
    expect(DB::schema()->hasColumn(T::SERVERS, 'helper_passed') && DB::schema()->hasColumn(T::SERVERS, 'helper_version') && DB::schema()->hasColumn(T::SERVERS, 'helper_detail'),
        'Lane C: the server table gets the root helper columns');
    $site = 200;
    $acctA = G::byDomain('example.com');
    $hw['owners'] = ['public_html/index.php' => ['type' => 'file', 'owner' => 'alice:alice', 'mode' => '644'], 'public_html/cache' => ['type' => 'dir', 'owner' => 'nobody:nobody', 'mode' => '755'],
        'public_html/suid' => ['type' => 'file', 'owner' => 'root:root', 'mode' => '4755', 'special' => 1]];
    // Fake values, put together at run time so secret scanners do not read them as real ones.
    $fakePass = implode('-', ['not', 'a', 'real', 'pass', '7']);
    $fakeBearer = implode('-', ['not', 'a', 'real', 'bearer', '1']);
    $hw['procs'] = ['4242:999' => ['pid' => 4242, 'start' => '999', 'state' => 'R', 'cpu_seconds' => 900, 'rss_kb' => 204800, 'seconds' => 7200, 'command' => 'php /home/alice/public_html/cron.php --pass' . 'word=' . $fakePass]];
    $hw['logs'] = ['[php:error] PHP Fatal error: x in /home/alice/public_html/index.php', '[security2:error] ModSecurity: Access denied [hostname "example.com"] Authorization: Bearer ' . $fakeBearer];
    $hw['mail'] = ['<= info@example.com U=alice P=local'];
    expect(!$Hl::ready(1), 'Lane C: a server that has not passed "Test the root helper" is not ready');
    $calls = [];
    $r = G::helper($acctA, 'rm', ['path' => 'x']);
    expect(!$r['ok'] && $r['stage'] === 'refused' && !$calls, 'Lane C: a helper function not on the list is refused before anything is sent');
    // A server without the root helper (a reseller-only one, say): everyone reads only that the host disabled it here.
    DB::$db->exec("CREATE TABLE tblconfiguration (setting TEXT, value TEXT)");
    DB::$db->exec("INSERT INTO tblconfiguration VALUES ('CompanyName', 'Example Hosting')");
    $off = 'The Example Hosting team has disabled this feature on this server.';
    expect($Hl::disabled() === $off, 'Lane C: the refusal names the host, not the reason');
    $p = $Fx::plan('example.com', 'owner', ['target' => 'public_html/cache', 'value' => 'alice:alice', 'expect' => hash('sha256', 'nobody:nobody')]);
    expect(!$p['ok'] && $p['message'] === $off, 'Lane C: Site Fixes refuses a give-back before the server passed the test');
    $r = T::run($acctA + ['homedir' => $home], ['kind' => 'owner', 'dir' => "$home/public_html", 'file' => 'cache', 'after' => 'alice:alice', 'url' => 'https://example.com/']);
    expect(!$r['ok'] && strpos($r['message'], $off) === 0 && stripos($r['message'], 'reseller') === false && $hw['owners']['public_html/cache']['owner'] === 'nobody:nobody', 'Lane C: the engine refuses an owner change before the test');
    $r = T::act($acctA + ['homedir' => $home], ['kind' => 'proc_stop', 'pid' => '4242', 'start' => '999', 'url' => 'https://example.com/']);
    expect(!$r['ok'] && strpos($r['message'], $off) === 0 && stripos($r['message'], 'reseller') === false && isset($hw['procs']['4242:999']), 'Lane C: the engine refuses to stop a process before the test');
    $calls = [];
    $shown = $draw($P::handle(['af_op' => 'helper', 'af_domain' => 'example.com', 'af_path' => '/'], 1));
    expect(strpos($shown, $off . ' Sahdev looked in its other ways instead.') !== false && strpos($shown, 'name="af_fix" value="php_ini"') !== false
        && !array_filter($calls, static function ($c) { return strpos($c['fn'], 'SahdevHelper::') === 0; }),
        'Lane C: "Look with the root helper" on such a server says only that, sends nothing to the helper, and shows the other looks');

    $hw['installed'] = false;
    $t = $Hl::selfTest('example.com', 'admin 1');
    expect(!$t['passed'] && $t['lane'] === 'c' && strpos($t['steps'][1]['note'], 'not installed') !== false && count($t['steps']) === 2 && !$Hl::ready(1),
        'Lane C: without the helper installed the test says so and stops');
    $hw['installed'] = true; $hw['old'] = true;
    $t = $Hl::selfTest('example.com', 'admin 1');
    expect(!$t['passed'] && strpos($t['steps'][1]['note'], 'run install.sh') !== false, 'Lane C: an older install is named, with what to do');
    $hw['old'] = false;
    $calls = [];
    $t = $Hl::selfTest('example.com', 'admin 1');
    $names = array_column($t['steps'], 'name');
    expect($t['passed'] && count($t['steps']) === 10 && $Hl::ready(1) && DB::table(T::SERVERS)->where('server_id', 1)->value('helper_version') === $Hl::VERSION,
        'Lane C: "Test the root helper" passes in 10 steps and the server is ready (' . implode(' / ', $names) . ')');
    $hcalls = array_values(array_filter($calls, static function ($c) { return strpos($c['fn'], 'SahdevHelper::') === 0; }));
    $asRoot = array_values(array_filter($hcalls, static function ($c) { return ($c['q']['user'] ?? '') === 'root'; }));
    expect(count($asRoot) === 1 && !array_filter($hcalls, static function ($c) { return !in_array($c['q']['user'] ?? '', ['alice', 'root'], true) || $c['user'] !== 'alice'; }),
        'Lane C: every helper call runs as alice and names alice; only the fence check names root');
    expect(!isset($hw['owners']['public_html/.sahdev-helper-test']) && !$hw['journal']
        && DB::table(T::TABLE)->where('kind', 'owner')->where('source', 'selftest')->where('lane', 'c')->where('status', 'undone')->first() !== null,
        'Lane C: the give-back was a journaled lane C change, undone, and the test file removed');
    $tools = new ReflectionMethod(\SahdevCloud\Lib\DiagnosticSettings::class, 'renderServerTest');
    $tools->setAccessible(true);
    ob_start();
    $tools->invoke(null, $t, static function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); });
    $shown = ob_get_clean();
    expect(strpos($shown, 'passed the root helper test') !== false && strpos($shown, 'name="account_helper_test"') !== false && strpos($shown, 'install.sh') !== false
        && strpos($shown, '<th>Root helper</th>') !== false && strpos($shown, 'version ' . $Hl::VERSION) !== false, 'Lane C: Diagnostic Tools shows the result, the install steps and the helper column');

    // Looks: logs, mail, limits, processes, owners; secrets in them are hidden.
    $l = $Hl::looks('example.com');
    $text = json_encode($l);
    expect(empty($l['error']) && count($l['items']) === 4 && count($l['owners']) === 2 && count($l['procs']) === 1 && strpos($text, 'from ModSecurity') !== false
        && strpos($text, $fakePass) === false && strpos($text, $fakeBearer) === false && strpos($text, 'CloudLinux is not on this server') !== false,
        'Lane C: the root helper look lists owners and processes, and hides secrets');
    $own = array_column($l['owners'], null, 'path');
    expect($own['public_html/cache']['to'] === 'alice:alice' && $own['public_html/suid']['to'] === '' && !isset($own['public_html/index.php']), 'Lane C: only root or nobody files are offered; the user\'s own are not listed');

    // A give-back from Site Fixes, with undo.
    $p = $Fx::plan('example.com', 'owner', ['target' => 'public_html/cache', 'value' => 'root:root', 'expect' => hash('sha256', 'nobody:nobody')]);
    expect(!$p['ok'] && strpos($p['message'], 'only gives files and folders of root or nobody back') !== false, 'Lane C: no other owner than the account\'s is offered');
    $p = $Fx::plan('example.com', 'owner', ['target' => 'public_html/suid', 'value' => 'alice:alice', 'expect' => hash('sha256', 'root:root')]);
    expect(!$p['ok'], 'Lane C: a setuid file is not given back');
    $p = $Fx::plan('example.com', 'owner', ['target' => 'public_html/../etc/passwd', 'value' => 'alice:alice', 'expect' => hash('sha256', 'root:root')]);
    expect(!$p['ok'] && strpos($p['message'], 'not inside') !== false, 'Lane C: a path with .. is refused');
    $r = $Fx::apply('example.com', 'owner', ['target' => 'public_html/cache', 'value' => 'alice:alice', 'expect' => hash('sha256', 'root:root')], 'admin 1');
    expect(!$r['ok'] && strpos($r['message'], 'changed since') !== false && $hw['owners']['public_html/cache']['owner'] === 'nobody:nobody', 'Lane C: a stale page changes nothing');
    $r = $Fx::apply('example.com', 'owner', ['target' => 'public_html/cache', 'value' => 'alice:alice', 'expect' => hash('sha256', 'nobody:nobody')], 'admin 1');
    $op = $r['id'] ? $row($r['id']) : null;
    expect($r['ok'] && $hw['owners']['public_html/cache']['owner'] === 'alice:alice' && $op && $op->lane === 'c' && $op->kind === 'owner' && empty($op->one_way),
        'Lane C: the give-back is made, read back and written in the journal as lane C with undo (' . $r['message'] . ')');
    $u = T::undo((int) $r['id'], 'admin 1');
    expect($u['ok'] && $hw['owners']['public_html/cache']['owner'] === 'nobody:nobody' && !$hw['journal'], 'Lane C: Undo gives it back to nobody through the helper\'s own record');
    $hw['journal'] = [];
    $hw['owners']['public_html/cache']['owner'] = 'alice:alice';
    $r = T::run($acctA + ['homedir' => $home], ['kind' => 'owner', 'dir' => "$home/public_html", 'file' => 'cache', 'after' => 'nobody:nobody', 'url' => 'https://example.com/', 'by' => 'admin 1']);
    expect(!$r['ok'] && $hw['owners']['public_html/cache']['owner'] === 'alice:alice', 'Lane C: a file is never given to root or nobody without the helper\'s record of a give-back');
    $hw['owners']['public_html/cache']['owner'] = 'nobody:nobody';

    // Stopping a process: one-way, checked against the listed start time.
    $p = $Fx::plan('example.com', 'proc_stop', ['target' => '4242', 'value' => '998', 'expect' => hash('sha256', '4242:998')]);
    expect(!$p['ok'] && strpos($p['message'], 'no longer running') !== false, 'Lane C: a process with another start time is not stopped');
    $r = $Fx::apply('example.com', 'proc_stop', ['target' => '4242', 'value' => '999', 'expect' => hash('sha256', '4242:999')], 'admin 1');
    $op = $r['id'] ? $row($r['id']) : null;
    expect($r['ok'] && !isset($hw['procs']['4242:999']) && $op && $op->lane === 'c' && !empty($op->one_way) && strpos($op->label, $fakePass) === false,
        'Lane C: the process is stopped, as a one-way lane C line, with no secret in its label (' . $r['message'] . ')');

    // The page and the customer's approval.
    $hw['procs']['77:1'] = ['pid' => 77, 'start' => '1', 'state' => 'S', 'cpu_seconds' => 1, 'rss_kb' => 1024, 'seconds' => 30, 'command' => 'node app.js'];
    $shown = $draw($P::handle(['af_op' => 'helper', 'af_domain' => 'example.com', 'af_for' => '501'], 1));
    expect(strpos($shown, 'through the root helper') !== false && strpos($shown, 'name="af_fix" value="owner"') !== false && strpos($shown, 'name="af_fix" value="proc_stop"') !== false
        && strpos($shown, 'value="helper"') !== false && strpos($shown, 'for a person') !== false && strpos($shown, 'value="offer"') !== false, 'Lane C: Site Fixes shows the root helper look with Apply, Stop and Ask the customer');
    expect(isset(\SahdevCloud\Lib\AccountProposals::KINDS['owner'], \SahdevCloud\Lib\AccountProposals::KINDS['proc_stop']), 'Lane C: both lane C fixes can be offered to the customer for a PIN');
    $hw['installed'] = false;
    $l = $Hl::looks('example.com');
    expect(!empty($l['error']) && strpos($l['error'], 'did not answer') !== false, 'Lane C: a helper taken off the server is reported on the next look');
    $hw['installed'] = true;
    unset($hw);

    // 25. Root helpers on Diagnostic Tools (6.9.43): installed as root over SSH once, updated through the helper, removed with an order.
    $Hi = '\SahdevCloud\Lib\HelperInstaller';
    $hw = &$world['helper'];
    expect(DB::schema()->hasColumn(T::SERVERS, 'helper_owner_key') && DB::schema()->hasColumn(T::SERVERS, 'helper_auto') && DB::schema()->hasColumn(T::SERVERS, 'helper_domain'),
        'Root helpers: the install and update columns are made');
    expect(DB::table(T::SERVERS)->where('server_id', 1)->value('helper_domain') === 'example.com', 'Root helpers: "Test the root helper" keeps the account updates and removals go through');
    // A release folder signed with a key made for this run: the real release key is only in CI.
    $fallback = new ReflectionMethod(\SahdevCloud\Lib\Cloud\Signature::class, 'loadFallback'); // the vendored sodium_compat, which uses PHP's sodium when there is one
    $fallback->setAccessible(true);
    $fallback->invoke(null);
    $Ed = '\ParagonIE_Sodium_Core_Ed25519';
    $Ed::seed_keypair($pk, $sk, random_bytes(32));
    $Ed::seed_keypair($otherPk, $otherSk, random_bytes(32));
    define('SAHDEV_RELEASE_PUBLIC_KEY', base64_encode($pk));
    $b64u = static function ($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); };
    $signWith = static function (array $payload, $key) use ($b64u, $Ed) { $p = $b64u(json_encode($payload)); return $p . '.' . $b64u($Ed::sign_detached($p, $key)); };
    $rel = sys_get_temp_dir() . '/sahdev-helper-release-' . bin2hex(random_bytes(4));
    mkdir($rel);
    $real = dirname(__DIR__) . '/server-helper';
    foreach (['Helper', 'Helper.conf', 'SahdevHelper.pm', 'install.sh', 'uninstall.sh'] as $f) copy("$real/$f", "$rel/$f");
    $shas = [];
    foreach (['Helper', 'Helper.conf', 'SahdevHelper.pm'] as $f) $shas[$f] = hash('sha256', (string) file_get_contents("$rel/$f"));
    $Hi::$folder = $rel;
    expect(strpos($Hi::manifest()['error'], 'no signed root helper') !== false, 'Root helpers: a copy made from the source code says it has no signed helper');
    file_put_contents("$rel/helper-manifest.txt", $signWith(['kind' => 'helper', 'version' => $Hl::VERSION, 'files' => $shas], $otherSk));
    expect(strpos($Hi::manifest()['error'], 'not signed with the Sahdev release key') !== false, 'Root helpers: a manifest signed with another key is refused');
    file_put_contents("$rel/helper-manifest.txt", $signWith(['version' => $Hl::VERSION, 'sha256' => str_repeat('a', 64), 'size' => 1], $sk));
    expect(!$Hi::manifest()['ok'], 'Root helpers: a connector release manifest is not a helper manifest');
    file_put_contents("$rel/helper-manifest.txt", $signWith(['kind' => 'helper', 'version' => '0.0.1', 'files' => $shas], $sk));
    expect(strpos($Hi::manifest()['error'], 'version 0.0.1') !== false, 'Root helpers: a manifest for another helper version is refused');
    file_put_contents("$rel/helper-manifest.txt", $signWith(['kind' => 'helper', 'version' => $Hl::VERSION, 'files' => $shas], $sk) . "\n");
    file_put_contents("$rel/Helper.conf", "mode=full\nmore=1\n");
    expect(strpos($Hi::manifest()['error'], 'Helper.conf is not the file the release signed') !== false, 'Root helpers: a changed file is refused');
    copy("$real/Helper.conf", "$rel/Helper.conf");
    $m = $Hi::manifest();
    expect($m['ok'] && $m['version'] === $Hl::VERSION && array_keys($m['files']) === ['Helper', 'Helper.conf', 'SahdevHelper.pm'], 'Root helpers: this release\'s signed helper is accepted (' . $m['error'] . ')');
    $one = array_column($Hi::servers(), null, 'id')[1] ?? null;
    expect($one && $one['name'] === 'Web 1' && $one['host'] === 'web1.example.net' && $one['version'] === $Hl::VERSION && !$one['owner'] && $one['auto'] && !$one['behind'],
        'Root helpers: the table lists the cPanel servers with what Sahdev knows of each helper');

    // Install as root: the SSH key first, the password or key for one request, nothing kept.
    \SahdevCloud\Lib\AccountShell::load();
    $pinned = $hostKey("\x22");
    DB::table(T::SERVERS)->where('server_id', 1)->update(['ssh_hostkey' => $pinned]);
    $rootPw = implode('-', ['root', 'pass', 'for', 'tests', bin2hex(random_bytes(3))]);
    $rootKey = \phpseclib3\Crypt\EC::createKey('Ed25519');
    $rw = ['down' => false, 'hostkey' => $hostKey("\x33"), 'password' => $rootPw, 'key' => implode(' ', array_slice(explode(' ', $rootKey->getPublicKey()->toString('OpenSSH')), 0, 2)),
        'logins' => [], 'dirs' => [], 'puts' => [], 'sent' => [], 'modes' => [], 'execs' => [], 'connects' => []];
    $Hi::$connect = static function ($host, $port, $seconds) use (&$rw, &$world) { $rw['connects'][] = "$host:$port"; return new FakeRootSsh($rw, $world['helper']); };
    expect(!$Hi::check(99, 22)['ok'] && strpos($Hi::check(1, 0)['error'], 'from 1 to 65535') !== false, 'Root helpers: an unknown server or a wrong port is refused');
    $c = $Hi::check(1, 2222);
    expect(!$c['ok'] && strpos($c['error'], 'not the one Sahdev saw before') !== false && !$rw['logins'] && $rw['connects'] === ['web1.example.net:2222'],
        'Root helpers: a server showing another SSH key than the one Sahdev knows is refused before any login');
    $rw['hostkey'] = $pinned;
    $c = $Hi::check(1, 2222);
    expect($c['ok'] && $c['fingerprint'] === \SahdevCloud\Lib\AccountShell::fingerprint($pinned) && $c['key_sha'] === hash('sha256', $pinned) && strpos($c['known'], 'same key') !== false,
        'Root helpers: Check shows the server\'s SSH key and that Sahdev saw it before');
    $r = $Hi::install(1, 2222, hash('sha256', $hostKey("\x44")), $rootPw, '', 'admin 1');
    expect(!$r['ok'] && strpos($r['message'], 'not the one you checked') !== false && !$rw['logins'], 'Root helpers: a key that changed after Check gets no password');
    $r = $Hi::install(1, 2222, $c['key_sha'], 'wrong-' . $rootPw, '', 'admin 1');
    expect(!$r['ok'] && strpos($r['message'], 'did not let root log in') !== false && !$rw['sent'], 'Root helpers: a wrong password stops before anything is copied');
    $r = $Hi::install(1, 2222, $c['key_sha'], "-----BEGIN OPENSSH PRIVATE KEY-----\nnot a key\n-----END OPENSSH PRIVATE KEY-----", '', 'admin 1');
    expect(!$r['ok'] && strpos($r['message'], 'could not be read') !== false, 'Root helpers: a key that cannot be read is said so');
    $calls = [];
    $r = $Hi::install(1, 2222, $c['key_sha'], $rootPw, '', 'admin 1');
    $s1 = DB::table(T::SERVERS)->where('server_id', 1)->first();
    $sent = $rw['sent'];
    sort($sent);
    expect($r['ok'] && strpos($r['message'], 'Installed helper version ' . $Hl::VERSION) !== false && $sent === ['Helper', 'Helper.conf', 'SahdevHelper.pm', 'install.sh', 'owner.key']
        && !$rw['puts'] && !$rw['dirs'] && count($rw['execs']) === 2 && preg_match("~^bash '/root/[.]sahdev-helper-[0-9a-f]{12}/install[.]sh' 2>&1$~", $rw['execs'][0]) && strpos($rw['execs'][1], 'rm -rf -- ') === 0,
        'Root helpers: the signed files, install.sh and an owner key go to a new folder under /root; install.sh runs; the folder is removed (' . $r['message'] . ')');
    expect(preg_match('/^[0-9a-f]{64}$/', (string) $hw['owner_key']) && $s1->helper_owner_key === 'plain:' . $hw['owner_key'] && $s1->helper_installed_by === 'admin 1'
        && $s1->helper_hostkey === $pinned && (int) $s1->helper_passed === 0 && $s1->helper_version === $Hl::VERSION,
        'Root helpers: the owner key is kept (encrypted in WHMCS), with who installed it; the test must pass again');
    $rw['sent'] = []; $rw['execs'] = [];
    $keyText = $rootKey->toString('OpenSSH');
    $r = $Hi::install(1, 2222, $c['key_sha'], $keyText, '', 'admin 1');
    expect($r['ok'] && count($rw['sent']) === 5, 'Root helpers: root\'s private key works too');
    $dump = '';
    foreach (DB::$db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $tbl) {
        foreach (DB::$db->query('SELECT * FROM ' . $tbl)->fetchAll(PDO::FETCH_ASSOC) as $x) $dump .= var_export($x, true);
    }
    $keyBody = substr(preg_replace('/\s+/', '', preg_replace('/-----[^-]+-----/', '', $keyText)), 20, 40);
    expect(strpos($dump, $rootPw) === false && strpos($dump, $keyBody) === false && strpos(var_export([$r, $calls], true), $rootPw) === false,
        'Root helpers: the root password and key are not kept in any table, result or call');
    if (PHP_VERSION_ID >= 80000) {
        $hidden = 0;
        foreach ([['manage', 'post'], ['install', 'credential'], ['install', 'passphrase'], ['removeAsRoot', 'credential'], ['asRoot', 'credential'], ['asRoot', 'passphrase']] as [$fn, $arg]) {
            $hidden += count((new ReflectionParameter([\SahdevCloud\Lib\HelperInstaller::class, $fn], $arg))->getAttributes('SensitiveParameter'));
        }
        expect($hidden === 6, 'Root helpers: PHP leaves the password and key out of stack traces (SensitiveParameter)');
    }

    // Update through the helper: no password, only this release's files, and only when it shows them after.
    $hw['v'] = '1.0.5';
    $calls = [];
    $u = $Hi::update(1, 'admin 1');
    $up = array_values(array_filter($calls, static function ($x) { return $x['fn'] === 'SahdevHelper::update'; }));
    expect($u['ok'] && strpos($u['message'], 'from version 1.0.5 to ' . $Hl::VERSION) !== false && count($up) === 1 && $up[0]['post'] && $up[0]['user'] === 'alice' && $up[0]['q']['user'] === 'alice'
        && $up[0]['q']['manifest'] === trim((string) file_get_contents("$rel/helper-manifest.txt")), 'Root helpers: Update now sends the signed manifest and files once, as POST, as the test account (' . $u['message'] . ')');
    expect(DB::table(T::SERVERS)->where('server_id', 1)->value('helper_version') === $Hl::VERSION && strpos((string) DB::table(T::SERVERS)->where('server_id', 1)->value('helper_update_note'), 'Updated') === 0,
        'Root helpers: the new version and the note are kept');
    $calls = [];
    $u = $Hi::update(1, 'admin 1');
    expect($u['ok'] && strpos($u['message'], 'up to date') !== false && !array_filter($calls, static function ($x) { return $x['fn'] === 'SahdevHelper::update'; }), 'Root helpers: nothing is sent to an up-to-date helper');
    $hw['v'] = '1.0.5';
    $hw['ignore_update'] = true;
    $u = $Hi::update(1, 'cron');
    expect(!$u['ok'] && strpos($u['message'], 'does not show this release') !== false, 'Root helpers: a helper that says it updated but still runs the old version is not taken at its word');
    unset($hw['ignore_update']);
    $hw['v'] = null;
    $hw['old'] = true;
    $calls = [];
    $u = $Hi::update(1, 'admin 1');
    expect(!$u['ok'] && strpos($u['message'], 'cannot update itself') !== false && !array_filter($calls, static function ($x) { return $x['fn'] === 'SahdevHelper::update'; }),
        'Root helpers: a helper from before UPDATE is told to be installed once more');
    $hw['old'] = false;
    $hw['v'] = '1.0.5';
    // The cron: once a day per server, only behind, only with Updates by itself on.
    DB::table(T::SERVERS)->where('server_id', 1)->update(['helper_version' => '1.0.5', 'helper_update_at' => T::$now - 100]);
    $calls = [];
    $Hi::cron();
    expect(!$calls, 'Root helpers: the cron waits a day after the last try');
    DB::table(T::SERVERS)->where('server_id', 1)->update(['helper_update_at' => T::$now - 90000]);
    $Hi::manage(['helper_manage' => 'auto_off:1'], 'admin 1');
    $Hi::cron();
    expect(!$calls && (int) DB::table(T::SERVERS)->where('server_id', 1)->value('helper_auto') === 0, 'Root helpers: with Updates by itself off the cron leaves it');
    $Hi::manage(['helper_manage' => 'auto_on:1'], 'admin 1');
    $Hi::cron();
    expect(count(array_filter($calls, static function ($x) { return $x['fn'] === 'SahdevHelper::update'; })) === 1 && $hw['v'] === $Hl::VERSION
        && DB::table(T::SERVERS)->where('server_id', 1)->value('helper_version') === $Hl::VERSION, 'Root helpers: the cron updates a helper behind this release');

    // The page: Check shows the key and the password field; a failed install never shows the password back.
    $tools = new ReflectionMethod(\SahdevCloud\Lib\DiagnosticSettings::class, 'renderHelpers');
    $tools->setAccessible(true);
    $page = static function ($res) use ($tools) { ob_start(); $tools->invoke(null, $res, static function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }); return ob_get_clean(); };
    $res = $Hi::manage(['helper_manage' => 'check:1', 'helper_port' => [1 => '2222']], 'admin 1');
    $shown = $page($res);
    expect($res['ok'] && strpos($shown, 'name="helper_root_password"') !== false && strpos($shown, 'autocomplete="new-password"') !== false && strpos($shown, 'value="' . $c['key_sha'] . '"') !== false
        && strpos($shown, 'value="install:1"') !== false && strpos($shown, htmlspecialchars($c['fingerprint'])) !== false && strpos($shown, 'value="remove:1"') !== false && strpos($shown, 'value="update:1"') !== false,
        'Root helpers: Diagnostic Tools shows the key, the password field and the buttons');
    $res = $Hi::manage(['helper_manage' => 'install:1', 'helper_port' => [1 => '22'], 'helper_port_checked' => '2222', 'helper_key_sha' => $c['key_sha'], 'helper_root_password' => 'wrong-' . $rootPw], 'admin 1');
    $shown = $page($res);
    expect(!$res['ok'] && end($rw['connects']) === 'web1.example.net:2222' && strpos($shown, 'did not let root log in') !== false && strpos($shown, $rootPw) === false && strpos(var_export($res, true), $rootPw) === false,
        'Root helpers: install uses the checked port, and a failed install does not show the password back');
    expect(strpos($Hi::manage(['helper_manage' => 'rm:1'], 'admin 1')['message'], 'Unknown') !== false, 'Root helpers: an unknown button does nothing');

    // Remove: an order made with the owner key, through the helper; the key itself never leaves WHMCS.
    $owner = $hw['owner_key'];
    $calls = [];
    $x = $Hi::remove(1, 'admin 1');
    $un = array_values(array_filter($calls, static function ($y) { return $y['fn'] === 'SahdevHelper::uninstall'; }));
    $s1 = DB::table(T::SERVERS)->where('server_id', 1)->first();
    expect($x['ok'] && count($un) === 1 && $un[0]['post'] && !$hw['installed'] && strpos(var_export($calls, true), $owner) === false
        && $s1->helper_owner_key === null && $s1->helper_version === '' && (int) $s1->helper_passed === 0, 'Root helpers: Remove sends one signed order and forgets the helper (' . $x['message'] . ')');
    $x = $Hi::remove(1, 'admin 1');
    expect(!$x['ok'] && strpos($x['message'], 'root password') !== false, 'Root helpers: without an owner key Sahdev asks for the root password');
    $hw['installed'] = true;
    $rw['execs'] = [];
    $x = $Hi::removeAsRoot(1, 2222, $c['key_sha'], $rootPw, '', 'admin 1');
    expect($x['ok'] && preg_match("~/uninstall[.]sh' 2>&1$~", $rw['execs'][0]) && !$hw['installed'], 'Root helpers: Remove with the root password runs uninstall.sh');
    $hw['installed'] = true;
    $hw['v'] = null;
    unset($hw);
    $Hi::$folder = null;
    $Hi::$connect = null;
    array_map('unlink', glob("$rel/*"));
    rmdir($rel);

    // 26. Fix chat (6.9.44): the right account, one change record for the admin chat, the app, Cloud and the client chat.
    $FC = '\SahdevCloud\Lib\FixChat';
    $FC::ensureSchema();
    T::$http = static function () { return [200, 'fine']; };
    $api = [];
    $X::$api = static function ($cmd, $p, $admin) use (&$api) { $api[] = [$cmd, $p, $admin]; return ['result' => 'success']; };
    DB::$db->exec("INSERT INTO tblhosting (id,userid,domain,username,domainstatus,server) VALUES (40,1,'moved.example.net','oldcopy','Active',1),(41,1,'lost.example.net','oldcopy','Active',1),(50,4,'thedeva.example.org','newhome','Active',2)");
    $world['domain_owners'] = ['web2.example.net' => ['moved.example.net' => 'newhome', 'lost.example.net' => 'elsewhere']];
    G::$dns = static function ($h) { return in_array($h, ['moved.example.net', 'lost.example.net'], true) ? '192.0.2.20' : ''; };
    $calls = [];
    $r = G::resolve('moved.example.net', 0, microtime(true) + 15);
    expect(($r['acct']['cp_user'] ?? '') === 'newhome' && !empty($r['acct']['on_dns']) && strpos(G::othersText($r['acct']), 'oldcopy on web1.example.net') !== false
        && in_array('WHM::getdomainowner', array_column($calls, 'fn'), true) && !array_filter($calls, static function ($c) { return !empty($c['post']); }),
        'A site moved to another client\'s account: WHM of the server the DNS points to names it, the old copy is named, nothing is changed: ' . json_encode([$r['acct']['cp_user'] ?? '', $r['error'] ?? '']));
    $calls = [];
    $r = G::resolve('moved.example.net', 1, microtime(true) + 15);
    expect(($r['acct']['cp_user'] ?? '') === 'oldcopy' && !in_array('WHM::getdomainowner', array_column($calls, 'fn'), true) && strpos(G::othersText($r['acct']), 'somewhere else') !== false,
        'For a customer only their own accounts are asked, and the reply says the DNS points elsewhere');
    $r = G::resolve('lost.example.net', 0, microtime(true) + 15);
    expect(($r['acct']['cp_user'] ?? '') === 'oldcopy' && strpos(G::othersText($r['acct']), 'somewhere else') !== false, 'An owner on the DNS server that WHMCS does not bill: the known copy, with a warning');
    G::$dns = static function ($h) { return ''; };
    expect(G::hostOf('https://WWW.Example.com:8443/shop/?a=1#x') === 'example.com' && G::hostOf('example.com.') === 'example.com' && G::hostOf('user@example.com') === 'example.com'
        && G::resolve('https://example.com/', 0, microtime(true) + 15)['acct']['cp_user'] === 'alice', 'A pasted address works like the bare site name');

    // A site that cannot reach its database: what wp-config.php asks for, against the account's databases. The password is never shown.
    // Fake value, put together at run time so secret scanners do not read it as a real one.
    $fakeDbPass = implode('-', ['not', 'a', 'real', 'db', 'pass', '3']);
    $files["$home/public_html/wp-config.php"] = "<?php\ndefine( 'DB_NAME', 'alice_wp' );\ndefine('DB_USER', 'alice_wpuser');\ndefine('DB_" . "PASSWORD', '" . $fakeDbPass . "');\ndefine('DB_HOST', 'localhost');\n";
    T::$http = static function () { return [500, 'Error establishing a database connection']; };
    $dbLook = static function () { foreach (\SahdevCloud\Lib\AccountOps::bundle('example.com', 1, 'web', microtime(true) + 20)['checks'] ?? [] as $c) if ($c['tool'] === 'account_db_config') return (string) $c['evidence']; return ''; };
    $said = $dbLook();
    expect(strpos($said, 'user alice_wpuser has no rights') !== false && strpos($said, 'not-a-real-db-pass') === false, 'A database user without rights on the database is named; the password is not: ' . $said);
    $sites['alice']['db_users'] = ['alice_wp' => ['alice_wpuser']];
    expect(strpos($dbLook(), 'password in wp-config.php most likely differs') !== false, 'Database and rights in order: the password is the likely cause');
    $sites['alice']['dbs'] = [];
    expect(strpos($dbLook(), 'no database named alice_wp') !== false, 'A database left behind in a move is named');
    $sites['alice']['dbs'] = ['alice_wp']; unset($sites['alice']['db_users'], $files["$home/public_html/wp-config.php"]);
    T::$http = static function () { return [200, 'fine']; };

    // The admin chat: a look, a fix card, Apply logs the admin's name, the app and Cloud see the same entry and can undo it.
    $files[$ht] = $original;
    $sites['alice']['ini']['memory_limit'] = '128M';
    $sites['alice']['errors'] = [['date' => time(), 'entry' => 'PHP Fatal error:  Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes) in /home/alice/public_html/index.php on line 3']];
    DB::table(T::SERVERS)->where('server_id', 1)->update(['passed' => 1]);
    $X::savePolicy(['levels' => ['php_ini' => 'pin']]);
    $sent = $FC::send(['admin_id' => 1, 'via' => 'fix_chat'], '', 'example.com is out of memory', 'ABC-123');
    $cards = [];
    foreach ($sent['messages'] ?? [] as $m) foreach ((array) ($m['cards'] ?? []) as $c) $cards[] = $c;
    $mem = array_values(array_filter($cards, static function ($c) { return strpos((string) ($c['title'] ?? ''), 'PHP memory limit') !== false; }))[0] ?? null;
    expect(!empty($sent['ok']) && $mem && strpos(json_encode($sent), 'alice') !== false && strpos(json_encode($sent), '"do"') === false && strpos(json_encode($sent), 'fake-') === false,
        'The chat looks at the site, names the account and offers the memory fix, without its stored details: ' . json_encode($sent));
    $uuid = (string) $sent['chat_uuid'];
    $pushed = [];
    $done = $FC::apply(['admin_id' => 1, 'via' => 'fix_chat'], $uuid, (string) $mem['key']);
    $e = T::entries(['site' => 'example.com'])['entries'][0] ?? [];
    expect(!empty($done['ok']) && $sites['alice']['ini']['memory_limit'] === '256M' && strpos((string) ($e['by'] ?? ''), 'Ada Admin (#1)') !== false && ($e['via'] ?? '') === 'fix_chat'
        && !empty($e['can_undo']) && (int) ($e['fix_chat'] ?? 0) === (int) DB::table($FC::CHATS)->where('uuid', $uuid)->value('id') && in_array('AddTicketNote', array_column($api, 0), true),
        'Apply needs no PIN for staff, logs the admin\'s name and the chat, and notes the ticket: ' . json_encode([$done['message'] ?? '', $e]));
    expect(empty($FC::apply(['admin_id' => 1, 'via' => 'fix_chat'], $uuid, (string) $mem['key'])['ok']), 'A card is applied once');
    $list = $FC::mobile('mobile_changes', 7, ['site' => 'example.com']);
    expect($list['status'] === 'success' && (int) $list['entries'][0]['id'] === (int) $e['id'] && $list['total'] >= 1, 'The app lists the same entry');
    DB::$db->exec('ALTER TABLE tbladmins ADD COLUMN email TEXT');
    DB::$db->exec("UPDATE tbladmins SET email = 'ada@example.com' WHERE id = 1");
    $gw = new ReflectionMethod('\SahdevCloud\Lib\Cloud\ConsoleGateway', 'dispatch');
    $gw->setAccessible(true);
    $no = $gw->invoke(null, 'change_undo', ['actor' => ['email' => 'someone@example.org'], 'op_id' => $e['id']], 1, 'Someone');
    expect(($no[1]['code'] ?? '') === 'no_admin' && $sites['alice']['ini']['memory_limit'] === '256M', 'Cloud undo from a login with no WHMCS admin of the same email is refused');
    $listed = $gw->invoke(null, 'changes_list', ['filter' => ['site' => 'example.com']], 1, 'Ada');
    expect((int) ($listed[1]['entries'][0]['id'] ?? 0) === (int) $e['id'], 'Cloud lists the same entry');
    $yes = $gw->invoke(null, 'change_undo', ['actor' => ['email' => 'ADA@example.com'], 'op_id' => $e['id']], 1, 'Ada Cloud');
    $e2 = T::entry((int) $e['id']);
    expect(!empty($yes[1]['ok']) && $sites['alice']['ini']['memory_limit'] === '128M' && strpos((string) $e2['undone_by'], 'Cloud') !== false && empty($e2['can_undo']),
        'Cloud undo as the admin with the same email: the site is back and the entry says who: ' . json_encode([$yes[1]['message'] ?? '', $e2['undone_by'] ?? '']));
    $back = $FC::messages($uuid);
    expect(strpos(json_encode($back), 'Undone') !== false && count($pushed) >= 1, 'The admin chat says it was undone elsewhere, and the staff app gets an alert');
    $rules = (new ReflectionClass('\SahdevCloud\Lib\MobileAccess'))->getConstant('RULES');
    $writes = ['mobile_fix_chat_send', 'mobile_fix_apply', 'mobile_fix_offer', 'mobile_change_undo'];
    $ok = true;
    foreach (['mobile_fix_chat_send', 'mobile_fix_chat_get', 'mobile_fix_apply', 'mobile_fix_offer', 'mobile_changes', 'mobile_change_undo'] as $a) {
        $ok = $ok && isset($rules[$a]) && $rules[$a][1] === \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE && $rules[$a][2] === in_array($a, $writes, true);
    }
    expect($ok, 'Every app action needs the Site fixes right, and the ones that change something need POST');

    // The client chat: a fix card, approved only with the card's nonce and the customer's PIN; the PIN is never kept.
    $owner =['user_id' => 11, 'client_id' => 1, 'owner' => true, 'name' => 'Alice Owner', 'masquerade' => false]; // the helper section reused the name
    $X::$who = $owner;
    $chatUuid = '0b1c2d3e-0000-4000-8000-00000000abcd';
    expect($FC::clientCards(9, $chatUuid, 2, 'example.com', '/') === 0, 'Another client\'s site gets no card');
    expect($FC::clientCards(9, $chatUuid, 1, 'example.com', '/') === 1 && $FC::clientCards(9, $chatUuid, 1, 'example.com', '/') === 0, 'The customer\'s own site gets the fix as a card, once');
    $row = DB::table('tblsahdevcli_chat_messages')->where('session_id', 9)->orderBy('id', 'desc')->first();
    $card = json_decode((string) $row->action_card_json, true);
    expect(($card['type'] ?? '') === 'fix' && !empty($card['nonce']) && !empty($card['proposal_id']), 'The card carries its offer and a nonce');
    $pin = $A::pin($owner);
    $wrongPin = $pin === '000000' ? '111111' : '000000';
    expect(empty($FC::clientAction($chatUuid, 1, (int) $row->id, 'not-the-nonce', 'approve', $pin)['success']) && $sites['alice']['ini']['memory_limit'] === '128M', 'A wrong nonce changes nothing');
    expect(empty($FC::clientAction($chatUuid, 2, (int) $row->id, (string) $card['nonce'], 'approve', $pin)['success']), 'Another client cannot approve it');
    expect(empty($FC::clientAction($chatUuid, 1, (int) $row->id, (string) $card['nonce'], 'approve', $wrongPin)['success']) && $sites['alice']['ini']['memory_limit'] === '128M', 'A wrong PIN changes nothing');
    $okay = $FC::clientAction($chatUuid, 1, (int) $row->id, (string) $card['nonce'], 'approve', $pin);
    $X::run((int) $card['proposal_id']);
    $dump = '';
    foreach (DB::$db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $t) $dump .= json_encode(DB::$db->query("SELECT * FROM $t")->fetchAll(PDO::FETCH_ASSOC));
    $ce = T::entries(['site' => 'example.com'])['entries'][0] ?? [];
    expect(!empty($okay['success']) && $sites['alice']['ini']['memory_limit'] === '256M' && ($ce['via'] ?? '') === 'client_chat' && ($ce['chat_uuid'] ?? '') === $chatUuid,
        'The right PIN applies it, recorded as the client chat: ' . json_encode([$sites['alice']['ini']['memory_limit'], $ce]));
    expect(strpos($dump, '"' . $pin . '"') === false && strpos($dump, 'PIN:' . $pin) === false, 'The PIN as typed is stored nowhere');
    $X::$who = null; $X::$api = null;
    $sites['alice']['errors'] = [];

    // 6.9.48: a site moved into another account still names its old database; the AI reads the account and offers the fix.
    $O = '\SahdevCloud\Lib\AccountOps'; $F = '\SahdevCloud\Lib\AccountFixes'; $AG = '\SahdevCloud\Lib\FixAgent';
    $wpc = "$home/public_html/wp-config.php";
    $movedCfg = "<?php\ndefine( 'DB_NAME', 'kwik_wp189' );\ndefine( 'DB_USER', 'kwik_wpuser' );\ndefine( 'DB_" . "PASSWORD', '" . $fakeDbPass . "' );\ndefine( 'DB_HOST', 'localhost' );\n\$table_prefix = 'wp_';\n";
    $files[$wpc] = $movedCfg;
    $sites['alice']['dbs'] = ['alice_wp189', 'alice_shop'];
    $sites['alice']['db_users'] = ['alice_wp189' => ['alice_wpuser'], 'alice_shop' => ['alice_shopuser']];
    // The site connects only with the right names and the password wp-config.php holds (a real moved site, 2026-12-09: both were wrong).
    T::$http = static function () use (&$files, $wpc, &$sites, $fakeDbPass) { return strpos($files[$wpc] ?? '', "'alice_wp189'") !== false && ($sites['alice']['db_pass']['alice_wpuser'] ?? '') === $fakeDbPass
        ? [200, 'fine'] : [500, '<title>Database Error</title><h1>Error establishing a database connection</h1>']; };
    $w = $O::wpDb($movedCfg, [['database' => 'alice_wp189', 'users' => ['alice_wpuser']], ['database' => 'alice_shop', 'users' => ['alice_shopuser']]], 'alice');
    expect(($w['candidate'] ?? null) === ['db' => 'alice_wp189', 'user' => 'alice_wpuser'] && strpos(implode("\n", $w['lines']), 'alice_shop (users with rights: alice_shopuser)') !== false
        && strpos(json_encode($w), 'not-a-real-db-pass') === false, 'The copy after cPanel\'s prefix is found, every database is listed with its users, the password is not: ' . json_encode($w));
    expect($O::wpDb($movedCfg, [['database' => 'alice_wp189', 'users' => []], ['database' => 'other_wp189', 'users' => []]], 'alice')['candidate'] === null, 'Two databases with the same name after the prefix: no guess');
    $after = $F::wpDbAfter($movedCfg, 'alice_wp189', 'alice_wpuser');
    expect(strpos($after, "'DB_NAME', 'alice_wp189'") !== false && strpos($after, "'DB_USER', 'alice_wpuser'") !== false && strpos($after, $fakeDbPass) !== false
        && $F::wpDbAfter($movedCfg . "define('DB_NAME', 'x');\n", 'a_b', 'a_c') === null && $F::wpDbAfter($movedCfg, 'a;b', 'a_c') === null,
        'Only the two names change, each exactly once, and only to plain names');
    $seen = [];
    $AG::$model = static function (array $messages, array $tools) use (&$seen) {
        $seen[] = $messages;
        $results = array_values(array_filter($messages, static function ($m) { return $m['role'] === 'tool'; }));
        $call = static function ($name, $args = []) { return ['content' => '', 'tool_calls' => [['id' => 'c' . $name, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($args)]]]]; };
        $asked = (string) $messages[count($messages) - 1 - count($results) * 2]['content'];
        if (strpos($asked, 'which users') !== false) {
            return ['content' => 'Database alice_wp189 has one user with rights: alice_wpuser.', 'tool_calls' => []];
        }
        if (count($results) === 0) return $call('databases');
        if (count($results) === 1) return $call('read_file', ['file' => 'wp-config.php']);
        if (count($results) === 2) return $call('list_files', ['dir' => '/etc']);
        if (count($results) === 3) return $call('find_fixes');

        return ['content' => 'wp-config.php still names kwik_wp189; the copy here is **alice_wp189**. Apply the card below.', 'tool_calls' => []];
    };
    $X::savePolicy(['levels' => ['wp_db' => 'pin']]);
    // A question ("why") goes to the AI; 6.9.60: a plain report is answered from Sahdev's checks (tested further down).
    $sent = $FC::send(['admin_id' => 1, 'via' => 'fix_chat'], '', 'Why does example.com say it cannot connect to the database?');
    $uuid = (string) $sent['chat_uuid'];
    $toolText = json_encode(array_slice($seen[count($seen) - 1], -8));
    $cards = [];
    foreach ($sent['messages'] ?? [] as $m) foreach ((array) ($m['cards'] ?? []) as $c) $cards[] = $c;
    $wpCard = array_values(array_filter($cards, static function ($c) { return strpos((string) ($c['title'] ?? ''), 'Point WordPress to database alice_wp189') === 0; }))[0] ?? null;
    $reply = (string) ($sent['messages'][1]['text'] ?? '');
    expect(!empty($sent['ok']) && strpos($reply, 'the copy here is **alice_wp189**') !== false && strpos($reply, 'Read on the server: the site now, databases, read file, list files, find fixes.') !== false && $wpCard,
        'The AI reads the account step by step, answers, and its fix is a card: ' . json_encode([$reply, array_column($cards, 'title')]));
    expect(strpos($toolText, 'alice_wp189 with user alice_wpuser') !== false && strpos($toolText, 'Sahdev reads only') !== false && strpos($toolText, 'not inside the account') !== false
        && strpos(json_encode($seen), 'not-a-real-db-pass') === false, 'The tools read the databases, refuse wp-config.php whole and folders outside the account, and never pass the password: ' . $toolText);
    $done = $FC::apply(['admin_id' => 1, 'via' => 'fix_chat'], $uuid, (string) $wpCard['key']);
    expect(!empty($done['ok']) && strpos($files[$wpc], "'alice_wp189'") !== false && strpos($files[$wpc], "'alice_wpuser'") !== false && strpos($files[$wpc], $fakeDbPass) !== false,
        'Apply points wp-config.php to the copy and keeps the password: ' . json_encode($done['message'] ?? ''));
    $pwCard = null;
    $texts = implode("\n", array_column($done['messages'] ?? [], 'text'));
    foreach ($done['messages'] ?? [] as $m) foreach ((array) ($m['cards'] ?? []) as $c) if (strpos((string) ($c['title'] ?? ''), 'Set the password of database user alice_wpuser') === 0) $pwCard = $c;
    expect($pwCard && !empty($pwCard['one_way']) && strpos($texts, 'still answers with error 500 ("Error establishing a database connection")') !== false,
        'The site still cannot connect: Sahdev looks again by itself and offers the next fix, the password: ' . $texts);
    $sites['alice']['acted'] = [];
    $pwDone = $FC::apply(['admin_id' => 1, 'via' => 'fix_chat'], $uuid, (string) $pwCard['key']);
    $dump = '';
    foreach (DB::$db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $t) $dump .= json_encode(DB::$db->query("SELECT * FROM $t")->fetchAll(PDO::FETCH_ASSOC));
    $texts = implode("\n", array_column($pwDone['messages'] ?? [], 'text'));
    expect(!empty($pwDone['ok']) && ($sites['alice']['db_pass']['alice_wpuser'] ?? '') === $fakeDbPass && $sites['alice']['acted'] === ['Mysql::set_password alice_wpuser']
        && strpos($texts, 'answers with a page (200) now') !== false && strpos($dump, $fakeDbPass) === false,
        'The password fix sets the user\'s password from wp-config.php, the site works, and the password is stored nowhere: ' . $texts);
    $sites['alice']['db_users']['alice_shop'][] = 'alice_wpuser';
    $sites['alice']['db_pass'] = [];
    $again = $F::survey('example.com', '/');
    expect(!in_array('db_password', array_column($again['offers'], 'fix'), true), 'A user with rights on another database too: no password fix (something else may log in with it)');
    array_pop($sites['alice']['db_users']['alice_shop']);
    $sites['alice']['db_pass']['alice_wpuser'] = $fakeDbPass;
    $seen = [];
    $follow = $FC::send(['admin_id' => 1, 'via' => 'fix_chat'], $uuid, 'which users does that database have?');
    $first = $seen[0] ?? [];
    $n = count($first);
    expect(strpos((string) ($follow['messages'][1]['text'] ?? ''), 'one user with rights') !== false && count($seen) === 1 && $n >= 3
        && strpos((string) ($first[$n - 3]['content'] ?? ''), 'cannot connect to the database') !== false && strpos((string) ($first[$n - 2]['content'] ?? ''), 'copy here is') !== false
        && strpos((string) $first[$n - 1]['content'], 'Staff message:' . "\n" . 'which users') !== false,
        'A follow-up gets an answer to the question, with the chat so far, not the same look again: ' . json_encode($follow['messages'] ?? []));
    $opId = (int) (array_values(array_filter(T::entries(['site' => 'example.com'])['entries'], static function ($e) { return strpos((string) $e['label'], 'WordPress database') === 0; }))[0]['id'] ?? 0);
    $FC::undo(['admin_id' => 1, 'via' => 'fix_chat'], $uuid, $opId);
    expect($files[$wpc] === $movedCfg, 'Undo puts wp-config.php back byte for byte');
    $AG::$model = static function () { throw new \RuntimeException('provider down'); };
    $down = $FC::send(['admin_id' => 1, 'via' => 'fix_chat'], $uuid, 'Ask the AI to look again');
    expect(strpos((string) ($down['messages'][1]['text'] ?? ''), 'Sahdev\'s AI could not answer (provider down), so this is the standard look') !== false
        && strpos((string) ($down['messages'][1]['text'] ?? ''), 'alice_wp189 with user alice_wpuser') !== false, 'Without the AI the standard look answers, and it names the copy too');
    $dbq = $FC::send(['admin_id' => 1, 'via' => 'fix_chat'], $uuid, 'which users does it have, maybe the cPanel prefix?');
    $dbText = (string) ($dbq['messages'][1]['text'] ?? '');
    expect(strpos($dbText, 'The database facts, read just now') !== false && strpos($dbText, 'alice_shop (users with rights: alice_shopuser)') !== false
        && strpos($dbText, 'What Sahdev found') === false && in_array('Point WordPress to database alice_wp189 (user alice_wpuser)', array_column((array) ($dbq['messages'][1]['cards'] ?? []), 'title'), true),
        'Without the AI, a database question gets the database facts and the fix, not the whole look again: ' . $dbText);
    $mine = $dbq['messages'][0] ?? [];
    expect(($mine['who'] ?? '') === 'Ada Admin' && ($mine['avatar'] ?? '') === 'https://www.gravatar.com/avatar/' . md5('ada@example.com') . '?s=64&d=404'
        && !isset($dbq['messages'][1]['who']), 'An admin message carries the admin\'s name and Gravatar picture; Sahdev\'s does not');
    $tm = new ReflectionMethod($AG, 'tools');
    $tm->setAccessible(true);
    $round = json_encode(json_decode(json_encode($tm->invoke(null)), true));
    expect(strpos($round, '"properties":[]') === false && strpos($round, '"required":[]') === false && strpos($round, '"name":"look","description"') !== false,
        'The tool list survives Cloud\'s JSON round trip: no empty properties that a model refuses');
    $red = $AG::redact("define('AUTH_KEY', 'abc');\nDB_PASS=xyz password: \"p w\" SetEnv HOME /x");
    expect(strpos($red, 'abc') === false && strpos($red, 'xyz') === false && strpos($red, 'p w') === false && strpos($red, 'AUTH_KEY') !== false && strpos($red, 'SetEnv HOME /x') !== false,
        'Secrets are hidden before text leaves, the rest stays: ' . $red);
    $AG::$model = null;
    unset($files[$wpc]);
    $sites['alice']['dbs'] = ['alice_wp']; unset($sites['alice']['db_users'], $sites['alice']['db_pass']);
    T::$http = static function () { return [200, 'fine']; };

    // 6.9.56: the start page was renamed (a staff test on a live site, 2026-12-09); Sahdev finds it and offers it back.
    $pub = "$home/public_html";
    $savedIndex = [];
    foreach (['index.php', 'index.html', 'index.htm'] as $n) {
        if (isset($files["$pub/$n"])) { $savedIndex[$n] = $files["$pub/$n"]; unset($files["$pub/$n"]); }
    }
    $files["$pub/index.php.bak"] = "<?php echo 'home page';\n";
    $files["$pub/wp-blog-header.php"] = "<?php // WordPress\n";
    T::$http = static function () use (&$files, $pub) { return isset($files["$pub/index.php"]) ? [200, 'fine'] : [403, 'Forbidden']; };
    $sv = $F::survey('example.com');
    $card = array_values(array_filter($sv['offers'], static function ($o) { return $o['fix'] === 'index'; }))[0] ?? null;
    expect($card && $card['title'] === 'Put the start page back: copy index.php.bak to index.php' && $card['input'] === ['file' => 'index.php', 'from' => 'index.php.bak'] && !$card['one_way'],
        'A site that answers 403 with its index.php renamed gets the fix to put it back: ' . json_encode($sv['offers']));
    $ix = $F::apply('example.com', 'index', $card['input'] + ['expect' => $card['expect']], 'admin 1');
    expect($ix['status'] === 'kept' && ($files["$pub/index.php"] ?? '') === "<?php echo 'home page';\n" && isset($files["$pub/index.php.bak"]),
        'Apply copies the renamed file to index.php, leaves the copy, and the site answers: ' . json_encode([$ix['status'], $ix['message']]));
    expect(!array_filter($F::survey('example.com')['offers'], static function ($o) { return $o['fix'] === 'index'; }), 'With the start page back, no start page fix is offered');
    $again = $F::apply('example.com', 'index', $card['input'] + ['expect' => $card['expect']], 'admin 1');
    expect($again['status'] === 'refused' && ($files["$pub/index.php"] ?? '') === "<?php echo 'home page';\n", 'The same card a second time changes nothing: ' . $again['message']);
    $u = T::undo($ix['id'], 'admin 2');
    expect($u['ok'] && !isset($files["$pub/index.php"]) && isset($files["$pub/index.php.bak"]), 'Undo deletes the added index.php and nothing else: ' . $u['message']);
    expect(G::change($alice, 'Fileman', 'delete_file', ['path' => "$pub/index.php.bak"])['stage'] === 'refused', 'Outside an undo of its own added page, Sahdev still deletes nothing');
    $files["$pub/index_old.php"] = "<?php echo 'older';\n";
    $two = $F::survey('example.com');
    expect(!array_filter($two['offers'], static function ($o) { return $o['fix'] === 'index'; }), 'Two renamed copies: Sahdev does not guess which one is the start page');
    unset($files["$pub/index_old.php"], $files["$pub/index.php.bak"]);
    $wpCard = array_values(array_filter($F::survey('example.com')['offers'], static function ($o) { return $o['fix'] === 'index'; }))[0] ?? null;
    $wpIx = $wpCard ? $F::apply('example.com', 'index', $wpCard['input'] + ['expect' => $wpCard['expect']], 'admin 1') : ['status' => 'none'];
    expect($wpCard && $wpCard['input']['from'] === '' && $wpIx['status'] === 'kept' && strpos($files["$pub/index.php"] ?? '', "require __DIR__ . '/wp-blog-header.php';") !== false,
        'A WordPress folder with no copy gets WordPress\'s own start page: ' . json_encode($wpIx['status']));
    T::undo($wpIx['id'] ?? 0, 'admin 2');
    $files["$pub/index.php.bak"] = 'x';
    T::$http = static function () { return [500, 'Internal Server Error']; };
    expect(!array_filter($F::survey('example.com')['offers'], static function ($o) { return $o['fix'] === 'index'; }), 'Only a 403 or 404 gets the start page fix: a 500 has another cause');

    // 6.9.56: "Ask the customer" lists the client's open tickets and live chats; a ticket is found as staff type it; with
    // nothing chosen a new ticket opens, and the offer is also posted in the client's live chat.
    T::$http = static function () use (&$files, $pub) { return isset($files["$pub/index.php"]) ? [200, 'fine'] : [403, 'Forbidden']; };
    $files["$pub/index.php.bak"] = "<?php echo 'home page';\n";
    DB::$db->exec("INSERT INTO tbltickets (id, tid, userid, title, status) VALUES (777,'NEW-777',1,'A fix','Open'),(504,'OLD-9',1,'Old','Closed')");
    $liveCode = 'chat_' . str_repeat('ab12', 8);
    DB::$db->exec("INSERT INTO tblsahdevcli_chat_sessions (id, session_uuid, client_id, status, title) VALUES (31,'$liveCode',1,'closed','Old chat')");
    $X::$api = static function ($cmd, $p, $admin) use (&$api) { $api[] = [$cmd, $p, $admin]; return $cmd === 'OpenTicket' ? ['result' => 'success', 'id' => 777, 'tid' => 'NEW-777'] : ['result' => 'success']; };
    $XP = '\SahdevCloud\Lib\AccountProposals';
    $forms = [];
    foreach (['#ABC-123', 'ABC-123', '501', 'https://billing.example/viewticket.php?tid=ABC-123&c=Xy', 'https://billing.example/admin/supporttickets.php?action=view&id=501'] as $f) {
        $forms[$f] = (int) (($XP::findTicket($f)->id ?? 0));
    }
    expect(array_unique(array_values($forms)) === [501], 'A ticket is found with or without #, by its number alone, or by a link to it: ' . json_encode($forms));
    expect(($XP::findChat('https://billing.example/admin/addonmodules.php?module=sahdevcloud&action=live_chat&session=' . $liveCode)->id ?? 0) == 31,
        'A live chat is found by its real code (chat_ and 32 digits) or any link that holds it');
    $AG::$model = static function () { throw new \RuntimeException('provider down'); };
    $askCard = static function (array $r) {
        foreach ((array) ($r['messages'] ?? []) as $m) {
            foreach ((array) ($m['cards'] ?? []) as $c) {
                if (strpos((string) ($c['title'] ?? ''), 'Put the start page back') === 0 && ($c['state'] ?? '') === 'new') return $c;
            }
        }
        return null;
    };
    $actor = ['admin_id' => 1, 'via' => 'fix_chat'];
    $t1 = $FC::send($actor, '', 'example.com shows 403');
    $c1 = $askCard($t1);
    $fcUuid = (string) $t1['chat_uuid'];
    $pl = $FC::places(1, $fcUuid);
    expect($c1 && $pl['ok'] && $pl['client']['id'] === 1 && array_column($pl['tickets'], 'tid') === ['ABC-123', 'NEW-777', 'OLD-9'] && empty($pl['tickets'][1]['closed']) && !empty($pl['tickets'][2]['closed'])
        && array_column($pl['chats'], 'uuid') === ['0b1c2d3e-0000-4000-8000-00000000abcd'],
        'The window lists the client\'s open tickets, then the newest closed ones (6.9.58), and open live chats: ' . json_encode([$c1 ? 'card' : 'no card', $pl]));
    expect(!$FC::offer($actor, $fcUuid, (string) $c1['key'], '#BOB-1')['ok'], 'A ticket of another client is refused');
    $api = [];
    $before = (int) DB::table('tblsahdevcli_chat_messages')->orderBy('id', 'desc')->value('id');
    $o1 = $FC::offer($actor, $fcUuid, (string) $c1['key'], '#ABC-123', ['chat' => 'client']);
    $p1 = DB::table($X::TABLE)->orderBy('id', 'desc')->first();
    $said = DB::table('tblsahdevcli_chat_messages')->where('id', '>', $before)->get();
    expect($o1['ok'] && (int) $p1->ticket_id === 501 && $p1->chat_uuid === '0b1c2d3e-0000-4000-8000-00000000abcd' && $p1->input === json_encode(['file' => 'index.php', 'from' => 'index.php.bak', 'expect' => hash('sha256', T::ABSENT)])
        && count($said) === 1 && strpos($said[0]->message_text, 'send it in this chat') !== false && strpos(json_encode($api), 'reply to this ticket') !== false,
        'Offered in the ticket (#ABC-123 typed with #) and in the client\'s live chat, each with its own way to send the PIN: ' . $o1['message']);
    $t2 = $FC::send($actor, $fcUuid, 'example.com shows 403');
    $c2 = $askCard($t2);
    $api = [];
    $o2 = $FC::offer($actor, $fcUuid, (string) $c2['key'], '', ['new_ticket' => true, 'chat' => 'client']);
    $p2 = DB::table($X::TABLE)->orderBy('id', 'desc')->first();
    $opened = array_values(array_filter($api, static function ($a) { return $a[0] === 'OpenTicket'; }));
    expect($o2['ok'] && $opened && (int) $opened[0][1]['clientid'] === 1 && (int) $p2->ticket_id === 777 && $p2->chat_uuid !== ''
        && strpos(json_encode($FC::messages($fcUuid, 0)), 'Opened ticket #NEW-777 for the client') !== false
        && DB::table('tblsahdevcli_fix_chats')->where('uuid', $fcUuid)->value('ticket_tid') === 'NEW-777',
        'With nothing chosen, a ticket is opened for the site\'s client, the offer goes there and to their live chat, and the chat is bound to it');
    $page = \SahdevCloud\Lib\FixChatPage::render('addonmodules.php?module=sahdevcloud&amp;action=account_fixes', 'tok', 1);
    $placesJson = \SahdevCloud\Lib\FixChatPage::json(['fc_op' => 'places', 'fc_chat' => $fcUuid], 1);
    expect(strpos($page, '<dialog class="sdv-fc-modal"') !== false && !preg_match('/[^A-Za-z]prompt\(|[^A-Za-z]confirm\(/', $page)
        && $placesJson['ok'] && $placesJson['ticket'] === 'NEW-777' && count($placesJson['departments']) === 2,
        'The page asks in its own windows (no browser prompt or confirm), and its "places" answer names the bound ticket and the departments');
    $FC::send($actor, $fcUuid, 'and now?', 'https://billing.example/viewticket.php?tid=ABC-123');
    expect(DB::table('tblsahdevcli_fix_chats')->where('uuid', $fcUuid)->value('ticket_tid') === 'ABC-123' && $FC::send($actor, $fcUuid, 'x', '#NOPE-1')['ok'] === false,
        'The ticket box takes a link to the ticket too, and an unknown ticket is refused');
    $AG::$model = null;
    $X::$api = static function ($cmd, $p, $admin) use (&$api) { $api[] = [$cmd, $p, $admin]; return ['result' => 'success']; };
    T::$http = static function () { return [500, 'Internal Server Error']; };
    unset($files["$pub/index.php.bak"], $files["$pub/wp-blog-header.php"], $files["$pub/index.php"]);
    foreach ($savedIndex as $n => $b) { $files["$pub/$n"] = $b; }
    T::$http = static function () { return [200, 'fine']; };
    $slow = 0;
    G::$dns = static function () use (&$slow) { $slow = microtime(true); usleep(2500000); return ''; };
    $late = G::resolve('example.com', 0, microtime(true) + 2);
    G::$dns = null;
    expect($late['acct'] !== null && ($late['acct']['cp_user'] ?? '') === 'alice', 'A slow DNS answer no longer leaves no time to ask cPanel: ' . $late['error']);

    // 27. 6.9.58: Redo for the undo hours, the account kept per chat, where the site is hosted, one request at a time, steps.
    $opRow = static function ($id) { return DB::table(T::TABLE)->where('id', $id)->first(); };
    $al = G::byDomain('example.com') + ['homedir' => $home];
    T::$http = static function () { return [200, 'fine']; };
    $files[$ht] = $original;
    $r5 = T::run($al, ['expect' => hash('sha256', $original)] + $change);
    $u5 = T::undo((int) $r5['id'], 'admin 2');
    $e5 = T::entry((int) $r5['id']);
    expect($r5['status'] === 'kept' && $u5['ok'] && $files[$ht] === $original && !empty($e5['can_redo']) && empty($e5['can_undo']) && empty($e5['record_only']),
        'An undone change offers Redo while its undo hours last: ' . json_encode([$r5['status'], $u5['message']]));
    $d5 = T::redo((int) $r5['id'], 'admin 3');
    $e5b = T::entry((int) $r5['id']);
    expect(!empty($d5['ok']) && $d5['status'] === 'kept' && $files[$ht] === $fixed && (int) $opRow($d5['id'])->redo_of === (int) $r5['id'] && empty($e5b['can_redo'])
        && (int) $e5b['redone_as'] === (int) $d5['id'] && strpos((string) $opRow($d5['id'])->label, 'Again: ') === 0 && !empty(T::entry((int) $d5['id'])['can_undo']),
        'Redo makes the change again as a new change with its own undo, and the undone line names it: ' . json_encode($d5['message'] ?? ''));
    expect(!T::redo((int) $r5['id'], 'admin 3')['ok'] && !T::redo((int) $d5['id'], 'admin 3')['ok'], 'A change is made again once, and a kept change has nothing to redo');
    $files[$ht] = $fixed . "# edited later\n";
    $u6 = T::undo((int) $d5['id'], 'admin 2');
    expect(!$u6['ok'], 'Undo of a redo still does not overwrite newer work');
    $files[$ht] = $fixed;
    $u6 = T::undo((int) $d5['id'], 'admin 2');
    $files[$ht] = $fixed . "# edited later\n";
    $blocked = T::redo((int) $d5['id'], 'admin 3');
    expect($u6['ok'] && !$blocked['ok'] && $files[$ht] === $fixed . "# edited later\n", 'Redo does not overwrite work done after the undo: ' . $blocked['message']);
    $files[$ht] = $original;
    T::$now += 49 * 3600;
    T::cron();
    $e6 = T::entry((int) $d5['id']);
    expect(!T::redo((int) $d5['id'], 'admin 3')['ok'] && empty($e6['can_redo']) && !empty($e6['record_only']) && $opRow($d5['id'])->after_state === null && $opRow($r5['id'])->after_state === null,
        'After the hours an undone change is only a record: no Redo, and the changed version is deleted');
    expect(strpos((string) $opRow($r5['id'])->after_state, 'fixed by Sahdev') === false, 'The changed version is never stored as plain text');

    // The fix chat keeps the account it found for the site; each answer shows where the site is hosted.
    G::$dns = static function ($h) { return $h === 'moved.example.net' ? '192.0.2.20' : ''; };
    G::$ns = static function ($h) { return $h === 'moved.example.net' ? ['ns1.host.example', 'ns2.host.example'] : []; };
    $siteOf = static function (array $r) {
        $out = null;
        foreach ($r['messages'] ?? [] as $m) foreach ((array) ($m['cards'] ?? []) as $c) if (($c['type'] ?? '') === 'site') $out = $c;
        return $out;
    };
    $fns = static function () use (&$calls) { return array_column($calls, 'fn'); };
    $calls = [];
    $m1 = $FC::send($actor, '', 'moved.example.net shows an old page');
    $mu = (string) $m1['chat_uuid'];
    $st1 = $siteOf($m1);
    expect(!empty($m1['ok']) && $st1 && $st1['a'] === ['192.0.2.20'] && $st1['ns'] === ['ns1.host.example', 'ns2.host.example'] && $st1['copies'][0]['account'] === 'newhome'
        && !empty($st1['copies'][0]['used']) && !empty($st1['copies'][0]['on_dns']) && ($st1['copies'][1]['account'] ?? '') === 'oldcopy' && empty($st1['copies'][1]['on_dns'])
        && (int) $st1['copies'][1]['service_id'] === 40 && empty($st1['cached']) && in_array('WHM::getdomainowner', $fns(), true),
        'An answer shows where the site is hosted: DNS, name servers, the account in use and the other copy: ' . json_encode($st1));
    $chatRow = DB::table('tblsahdevcli_fix_chats')->where('uuid', $mu)->first();
    expect((int) $chatRow->busy_until === 0 && strpos((string) $chatRow->acct_json, 'newhome') !== false && strpos((string) $chatRow->acct_json, 'fake-token') === false
        && strpos((string) $chatRow->acct_json, 'whm_pass') === false && strpos((string) $chatRow->acct_json, 'accesshash') === false,
        'The chat keeps the account it found, without the server\'s password or key, and is free again after the answer');
    $calls = [];
    $m2 = $FC::send($actor, $mu, 'what about the error log?');
    $st2 = $siteOf($m2);
    expect(!empty($m2['ok']) && $st2 && !empty($st2['cached']) && $st2['copies'][0]['account'] === 'newhome' && !in_array('WHM::getdomainowner', $fns(), true),
        'The next message uses the account found before: Sahdev does not search for it again');
    DB::table('tblsahdevcli_fix_chats')->where('uuid', $mu)->update(['acct_at' => $X::now() - $FC::ACCOUNT_SECONDS - 1]);
    $calls = [];
    $FC::send($actor, $mu, 'and now?');
    expect(in_array('WHM::getdomainowner', $fns(), true), 'After ' . ($FC::ACCOUNT_SECONDS / 3600) . ' hours the account is searched for again');
    $calls = [];
    $FC::send($actor, $mu, 'Find the account again');
    expect(in_array('WHM::getdomainowner', $fns(), true), '"Find the account again" searches anew');
    $use = $FC::useAccount($actor, $mu, 40);
    $m3 = $FC::send($actor, $mu, 'check it');
    $st3 = $siteOf($m3);
    expect(!empty($use['ok']) && (int) DB::table('tblsahdevcli_fix_chats')->where('uuid', $mu)->value('service_id') === 40 && strpos(json_encode($use['messages']), 'oldcopy') !== false
        && $st3 && $st3['copies'][0]['account'] === 'oldcopy' && !empty($st3['chosen']) && empty($st3['copies'][0]['on_dns']),
        'Use this account: the chat now works on the copy staff chose: ' . json_encode([$use['message'] ?? '', $st3]));
    expect(!$FC::useAccount($actor, $mu, 41)['ok'] && !$FC::useAccount($actor, $mu, 999)['ok'], 'Only an account the site card names can be chosen');
    $back = $FC::useAccount($actor, $mu, 0);
    expect(!empty($back['ok']) && (int) DB::table('tblsahdevcli_fix_chats')->where('uuid', $mu)->value('service_id') === 0, 'And back to the account the DNS points to');
    $chipsOf = static function (array $r) {
        $out = [];
        foreach ($r['messages'] ?? [] as $m) foreach ((array) ($m['cards'] ?? []) as $c) if (($c['type'] ?? '') === 'chips') $out = $c['items'];
        return $out;
    };
    expect(in_array('Find the account again', $chipsOf($m3), true) && in_array('Check moved.example.net again', $chipsOf($m3), true), 'Each answer brings suggestions: ' . json_encode($chipsOf($m3)));
    $nl = \SahdevCloud\Lib\FixAgent::nextLine("The cause is the database.\n\n**Next:** Show the error lines | Check the database user");
    expect($nl['reply'] === 'The cause is the database.' && $nl['chips'] === ['Show the error lines', 'Check the database user'], 'The AI\'s "Next:" line becomes suggestions: ' . json_encode($nl));

    // One request at a time.
    $cid = (int) DB::table('tblsahdevcli_fix_chats')->where('uuid', $mu)->value('id');
    DB::table('tblsahdevcli_fix_chats')->where('id', $cid)->update(['busy_until' => $X::now() + 100, 'busy_what' => 'Looking at: x']);
    $busy = $FC::send($actor, $mu, 'second request');
    $lite = \SahdevCloud\Lib\FixChatPage::json(['fc_op' => 'get', 'fc_chat' => $mu, 'fc_lite' => '1'], 1);
    $full = \SahdevCloud\Lib\FixChatPage::json(['fc_op' => 'get', 'fc_chat' => $mu], 1);
    expect(empty($busy['ok']) && !empty($busy['busy']) && strpos($busy['message'], 'still working') !== false && $lite['busy'] && $lite['busy_what'] === 'Looking at: x' && !isset($lite['messages'])
        && $full['busy'] && isset($full['changes']) && DB::table('tblsahdevcli_fix_chat_messages')->where('chat_id', $cid)->where('text', 'second request')->count() === 0,
        'While a request runs, another one is refused (and not stored), and the page can ask what it is doing');
    expect(empty($FC::useAccount($actor, $mu, 0)['ok']) && empty($FC::undo($actor, $mu, (int) $d5['id'])['ok']), 'Switching the account and Undo wait too');
    DB::table('tblsahdevcli_fix_chats')->where('id', $cid)->update(['busy_until' => $X::now() - 1]);
    expect(!empty($FC::send($actor, $mu, 'free again?')['ok']), 'A request left behind by a stopped page does not hold the chat after its time');

    // Several fixes in one answer are steps, made in order.
    $stepCard = static function ($n, $key, $title) {
        return ['type' => 'fix', 'fix' => 'php_ini', 'key' => $key, 'title' => $title, 'state' => 'new', 'ready' => true, 'step' => $n, 'steps' => 2,
            'do' => ['domain' => 'example.com', 'path' => '/', 'fix' => 'php_ini', 'input' => ['directive' => 'memory_limit', 'value' => '256M', 'expect' => 'x'], 'service_id' => 0]];
    };
    DB::table('tblsahdevcli_fix_chat_messages')->insert(['chat_id' => $cid, 'role' => 'sahdev', 'name' => 'Sahdev', 'text' => 'Two steps',
        'cards_json' => json_encode([$stepCard(1, 'aaaaaaaaaaaaaaa1', 'First'), $stepCard(2, 'aaaaaaaaaaaaaaa2', 'Second')]), 'created_at' => $X::now()]);
    $early = $FC::apply($actor, $mu, 'aaaaaaaaaaaaaaa2');
    expect(empty($early['ok']) && strpos($early['message'], 'Do step 1 first') !== false, 'A later step waits for the earlier one: ' . $early['message']);
    $sk = $FC::skip($actor, $mu, 'aaaaaaaaaaaaaaa1');
    $later = $FC::apply($actor, $mu, 'aaaaaaaaaaaaaaa2');
    expect(!empty($sk['ok']) && strpos(json_encode($sk['messages']), 'skipped step 1') !== false && strpos((string) $later['message'], 'Do step') === false && empty($FC::skip($actor, $mu, 'aaaaaaaaaaaaaaa1')['ok']),
        'A skipped step lets the next one go ahead');
    // 6.9.93: a step that did not work holds the next one (a backup before an overwrite) until staff skip it.
    $failed = $stepCard(1, 'aaaaaaaaaaaaaaa3', 'Backup');
    $failed['state'] = 'refused';
    DB::table('tblsahdevcli_fix_chat_messages')->insert(['chat_id' => $cid, 'role' => 'sahdev', 'name' => 'Sahdev', 'text' => 'Backup, then overwrite',
        'cards_json' => json_encode([$failed, $stepCard(2, 'aaaaaaaaaaaaaaa4', 'Overwrite')]), 'created_at' => $X::now()]);
    $held = $FC::apply($actor, $mu, 'aaaaaaaaaaaaaaa4');
    expect(empty($held['ok']) && strpos($held['message'], 'Step 1 did not work (Backup)') !== false, 'A step after one that did not work waits: ' . $held['message']);
    $sk2 = $FC::skip($actor, $mu, 'aaaaaaaaaaaaaaa3');
    $go = $FC::apply($actor, $mu, 'aaaaaaaaaaaaaaa4');
    expect(!empty($sk2['ok']) && strpos((string) $go['message'], 'did not work') === false, 'Skipping the step that did not work lets the next one go ahead');
    expect((int) DB::table('tblsahdevcli_fix_chats')->where('id', $cid)->value('busy_until') === 0, 'The chat is free after an apply');

    // A reseller's sub-account (WHMCS bills only the reseller): found through WHM, the relationship named, undo re-checks it.
    $world['domain_owners']['web2.example.net']['resold.example.net'] = 'subuser';
    $world['owners']['subuser'] = 'newhome';
    $world['acct_domains']['subuser'] = 'resold.example.net';
    G::$dns = static function ($h) { return in_array($h, ['moved.example.net', 'resold.example.net'], true) ? '192.0.2.20' : ''; };
    $rs = G::resolve('resold.example.net', 0, microtime(true) + 15);
    expect(($rs['acct']['cp_user'] ?? '') === 'subuser' && ($rs['acct']['reseller'] ?? '') === 'newhome' && (int) $rs['acct']['service_id'] === 50 && !empty($rs['acct']['on_dns']),
        'A reseller\'s sub-account with no WHMCS service is found through WHM and named under its reseller: ' . json_encode([$rs['acct']['cp_user'] ?? '', $rs['error']]));
    expect(G::resolve('resold.example.net', 4, microtime(true) + 15)['acct'] === null, 'A customer is not given a sub-account this way');
    $mr = $FC::send($actor, '', 'resold.example.net is down');
    $sr = $siteOf($mr);
    expect($sr && $sr['copies'][0]['account'] === 'subuser' && $sr['copies'][0]['reseller'] === 'newhome', 'The hosting card names the reseller: ' . json_encode($sr));
    $subOp = (int) DB::table(T::TABLE)->insertGetId(['server_id' => 2, 'cp_user' => 'subuser', 'service_id' => 50, 'status' => 'kept', 'domain' => 'resold.example.net']);
    $ref = new \ReflectionMethod(T::class, 'account');
    $ref->setAccessible(true);
    $back = $ref->invoke(null, DB::table(T::TABLE)->where('id', $subOp)->first());
    $world['owners']['subuser'] = 'root';
    $gone = $ref->invoke(null, DB::table(T::TABLE)->where('id', $subOp)->first());
    expect(($back['cp_user'] ?? '') === 'subuser' && $gone === null, 'Undo finds the sub-account again only while WHM says the reseller still owns it');
    DB::table(T::TABLE)->where('id', $subOp)->delete();
    unset($world['owners']['subuser'], $world['domain_owners']['web2.example.net']['resold.example.net']);

    // 6.9.59, live: one machine listed twice in WHMCS (same address), the reseller billed on the second row.
    DB::$db->exec("INSERT INTO tblservers VALUES (3,'Web 2 again','cpanel','web2b.example.net','192.0.2.20','on',NULL,'root','fake-password-for-tests','fake-token-for-tests',0)");
    DB::$db->exec("INSERT INTO tblhosting (id,userid,domain,username,domainstatus,server) VALUES (60,7,'resellerhome.example.net','resell2','Active',3)");
    $world['domain_owners']['web2.example.net']['resold2.example.net'] = 'sub2';
    $world['owners']['sub2'] = 'resell2';
    $world['acct_domains']['sub2'] = 'resold2.example.net';
    $world['domain_owners']['web2.example.net']['orphan.example.net'] = 'lonely';
    $world['domain_owners']['web2.example.net']['unbilled.example.net'] = 'sub3';
    $world['owners']['sub3'] = 'nobodybilled';
    G::$dns = static function ($h) { return in_array($h, ['resold2.example.net', 'orphan.example.net', 'unbilled.example.net', 'nowhere.example.net'], true) ? '192.0.2.20' : ''; };
    $r2 = G::resolve('resold2.example.net', 0, microtime(true) + 15);
    expect(($r2['acct']['cp_user'] ?? '') === 'sub2' && ($r2['acct']['reseller'] ?? '') === 'resell2' && (int) ($r2['acct']['service_id'] ?? 0) === 60,
        'A sub-account is found when its reseller is billed on another WHMCS server row of the same machine: ' . json_encode([$r2['acct']['cp_user'] ?? '', $r2['error']]));
    $why = [];
    foreach (['orphan.example.net' => 'not a reseller\'s sub-account', 'unbilled.example.net' => 'created by reseller nobodybilled', 'nowhere.example.net' => 'none of its accounts holds'] as $d => $want) {
        $e = G::resolve($d, 0, microtime(true) + 15)['error'];
        $why[$d] = strpos($e, $want) !== false && strpos($e, 'Web 2, Web 2 again') !== false ? 'ok' : $e;
    }
    expect(array_unique(array_values($why)) === ['ok'], 'When no account is found, the message says which step found nothing: ' . json_encode($why));
    G::$dns = static function ($h) { return ''; };
    DB::$db->exec('DELETE FROM tblservers WHERE id = 3');
    DB::$db->exec('DELETE FROM tblhosting WHERE id = 60');
    unset($world['owners']['sub2'], $world['owners']['sub3'], $world['domain_owners']['web2.example.net']['resold2.example.net'],
        $world['domain_owners']['web2.example.net']['orphan.example.net'], $world['domain_owners']['web2.example.net']['unbilled.example.net']);

    // A start page renamed to "index" with no extension (a staff test on a live site): found by what the file holds.
    $keepIx = [];
    foreach (['index.php', 'index.html', 'index.htm'] as $n) {
        if (isset($files["$pub/$n"])) { $keepIx[$n] = $files["$pub/$n"]; unset($files["$pub/$n"]); }
    }
    $files["$pub/index"] = "<?php echo 'home page';\n";
    T::$http = static function () { return [403, 'Forbidden']; };
    $ixOf = static function () use ($F) { return array_values(array_filter($F::survey('example.com')['offers'], static function ($o) { return $o['fix'] === 'index'; }))[0] ?? null; };
    $cx = $ixOf();
    expect($cx && $cx['input'] === ['file' => 'index.php', 'from' => 'index'], 'A start page renamed to "index" with no extension is found by what it holds: ' . json_encode($cx));
    $files["$pub/index"] = "plain notes, not a page\n";
    expect($ixOf() === null || ($ixOf()['input']['from'] ?? '') !== 'index', 'A file with no extension that is not a page is not taken for the start page');
    unset($files["$pub/index"]);
    foreach ($keepIx as $n => $b) { $files["$pub/$n"] = $b; }
    T::$http = static function () { return [200, 'fine']; };
    G::$ns = null;
    G::$dns = static function ($h) { return ''; };

    // 6.9.60: Sahdev's own checks first, a larger fix library, and surer account finding.
    $R = '\SahdevCloud\Lib\FixRules';
    $kinds = [];
    foreach ([[200, '<title>Index of /</title>', 'listing'], [200, '<h1>Default Web Site Page</h1>', 'placeholder'], [200, 'x', 'suspended', 'http://example.com/cgi-sys/suspendedpage.cgi'],
        [508, 'Resource Limit Is Reached', 'limit'], [503, 'Briefly unavailable for scheduled maintenance. Check back in a minute.', 'maintenance'],
        [500, 'There has been a critical error on this website.', 'wp_critical'], [500, 'Error establishing a database connection', 'db_error'], [200, 'fine', '']] as $p) {
        T::$http = static function () use ($p) { return [$p[0], $p[1], $p[3] ?? 'http://example.com/']; };
        $kinds[] = T::probe('http://example.com/')['kind'] === $p[2] ? 'ok' : $p[2];
    }
    T::$http = static function () { return [301, '', 'http://example.com/', true]; };
    $loop = T::probe('http://example.com/');
    T::$http = static function () { return [200, 'fine', 'https://old.example.org/', false, 'WordPress']; };
    $away = T::probe('http://example.com/');
    expect(array_unique($kinds) === ['ok'] && $loop['loop'] && $loop['score'] === 1 && $away['final_host'] === 'old.example.org' && $away['redirect_by'] === 'WordPress' && $away['score'] === 4,
        'The site check names the kind of page, a redirect loop and where the redirects end: ' . json_encode($kinds));

    $samples = ['php_removed' => 'PHP Fatal error:  Uncaught Error: Call to undefined function each()', 'php_extension' => 'Call to undefined function mysqli_connect()',
        'php_syntax' => 'PHP Parse error:  syntax error, unexpected token "match"', 'memory' => 'Allowed memory size of 134217728 bytes exhausted',
        'time' => 'Maximum execution time of 30 seconds exceeded', 'post_size' => 'PHP Warning:  POST Content-Length of 99999999 bytes exceeds the limit of 8388608 bytes',
        'upload_size' => 'The uploaded file exceeds the upload_max_filesize directive', 'input_vars' => 'PHP Warning:  Unknown: Input variables exceeded 1000.',
        'htaccess' => '/home/alice/public_html/.htaccess: Options not allowed here', 'db_unknown' => "Unknown database 'kwik_wp'", 'db_denied' => "Access denied for user 'alice_wp'@'localhost'",
        'db_busy' => 'Too many connections', 'db_gone' => 'MySQL server has gone away', 'db_table' => "Table 'alice_wp.wp_options' doesn't exist",
        'db_crashed' => "Table './alice_wp/wp_posts' is marked as crashed", 'disk_full' => 'failed to open stream: No space left on device',
        'modsec' => 'ModSecurity: Access denied with code 403 (phase 2). [file "x"] [id "949110"]', 'node_module' => "Error: Cannot find module 'express'"];
    $miss = [];
    foreach ($samples as $id => $line) {
        if (!in_array($id, array_column($R::findings(['host' => 'example.com'], [$line], []), 'id'), true)) $miss[] = $id;
    }
    $fakeSecret = 'fake-' . substr(md5('t60'), 0, 10); // built at run time, so secret scanners see no literal
    $mixed = $R::findings(['host' => 'example.com'], ["PHP Parse error:  syntax error, unexpected '|' in $pub/wp-content/plugins/shiny-forms/vendor/autoload.php on line 48",
        "PHP Fatal error:  Allowed memory size of 1 bytes exhausted in $pub/wp-content/plugins/heavy/x.php", "PHP Fatal error:  oops in $pub/wp-content/object-cache.php on line 2 pass" . "word=$fakeSecret"], []);
    $ids = array_column($mixed, 'id');
    $drop = array_values(array_filter($mixed, static function ($f) { return $f['id'] === 'dropin_object-cache.php'; }))[0] ?? [];
    expect(!$miss && in_array('plugin_shiny-forms', $ids, true) && in_array('dropin_object-cache.php', $ids, true) && !in_array('plugin_heavy', $ids, true)
        && strpos((string) ($drop['evidence'] ?? ''), $fakeSecret) === false && !$R::explains([['sure' => false]]) && $R::explains($mixed),
        'Each signature gives its finding; a plugin that ran out of memory is not called broken; secrets are hidden: ' . json_encode([$miss, $ids]));

    $keepFiles = $files;
    $keepSite = $sites['alice'];
    $main = "$pub/wp-content/plugins/shiny-forms/shiny-forms.php";
    $plug = "<?php\n/**\n * Plugin Name: Shiny Forms\n * Version: 2.1\n */\nrequire __DIR__ . '/vendor/autoload.php';\n";
    $files[$main] = $plug;
    $files["$pub/wp-content/plugins/shiny-forms/vendor/autoload.php"] = "<?php\n// code for a newer PHP\nfunction f(int|string \$x) {}\n";
    $sites['alice']['errors'] = [['date' => time(), 'entry' => "PHP Parse error:  syntax error, unexpected '|', expecting variable (T_VARIABLE) in $pub/wp-content/plugins/shiny-forms/vendor/autoload.php on line 3"]];
    T::$http = static function () use (&$files, $main) { return strpos($files[$main], 'switched off by Sahdev') !== false ? [200, 'fine'] : [500, 'There has been a critical error on this website.']; };
    $s = $F::survey('example.com');
    $of = static function ($s, $fix) { return array_values(array_filter((array) ($s['offers'] ?? []), static function ($o) use ($fix) { return $o['fix'] === $fix; })); };
    $off = $of($s, 'plugin_off')[0] ?? null;
    $up = $of($s, 'php_version')[0] ?? null;
    $fid = array_column((array) ($s['findings'] ?? []), null, 'id');
    expect($off && $up && $up['input']['value'] === 'ea-php81' && ($fid['plugin_shiny-forms']['fix'] ?? '') === 'plugin_off' && empty($fid['php_syntax']['sure']) && $s['probe']['kind'] === 'wp_critical',
        'A plugin\'s PHP error gives a sure finding with a card to switch the plugin off, and a card for the next PHP version: ' . json_encode([array_keys($fid), $up['input'] ?? null]));
    $r = $F::apply('example.com', 'plugin_off', $off['input'] + ['expect' => $off['expect']], 'admin 1');
    expect($r['ok'] && strpos($files[$main], 'Plugin Name: Shiny Forms (switched off by Sahdev)') !== false && strpos($files[$main], 'require') === false
        && strpos($files["$pub/wp-content/plugins/shiny-forms/vendor/autoload.php"], 'int|string') !== false, 'Switching a plugin off replaces only its main file, keeping its name: ' . $r['message']);
    expect(T::undo($r['id'], 'admin 1')['ok'] && $files[$main] === $plug, 'Undo puts the plugin\'s file back byte for byte');
    $tampered = $F::apply('example.com', 'plugin_off', $off['input'] + ['expect' => hash('sha256', 'another file')], 'admin 1');
    expect(!$tampered['ok'] && $files[$main] === $plug, 'A plugin file that changed since the look is not switched off');

    // The AI is not asked when the checks explain the problem; a question goes to it, with the findings.
    $aiAsked = [];
    $AG::$model = static function (array $messages, array $tools) use (&$aiAsked) {
        $aiAsked[] = $messages;
        $done = array_filter($messages, static function ($m) { return $m['role'] === 'tool'; });
        if (!$done) return ['content' => '', 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'read_lines', 'arguments' => json_encode(['path' => '/home/alice/public_html/wp-content/plugins/shiny-forms/vendor/autoload.php', 'line' => 3])]]]];

        return ['content' => "The plugin uses PHP 8 union types.\nNext: Switch it off | Move to PHP 8.1", 'tool_calls' => []];
    };
    $chat = $FC::send(['admin_id' => 1, 'via' => 'fix_chat'], '', 'example.com shows a critical error');
    $said = $chat['messages'][1] ?? [];
    $cardFixes = array_column(array_filter((array) ($said['cards'] ?? []), static function ($c) { return ($c['type'] ?? '') === 'fix'; }), 'fix');
    $chipCard = array_values(array_filter((array) ($said['cards'] ?? []), static function ($c) { return ($c['type'] ?? '') === 'chips'; }))[0]['items'] ?? [];
    expect(!$aiAsked && ($said['how'] ?? '') === 'rules' && strpos((string) $said['text'], "Sahdev's checks found") !== false && strpos((string) $said['text'], 'Shiny Forms') === false
        && strpos((string) $said['text'], 'shiny-forms') !== false && in_array('plugin_off', $cardFixes, true) && in_array('Ask the AI to look deeper', $chipCard, true),
        'A site report is answered from Sahdev\'s checks, without the AI, with the fix cards: ' . json_encode([$said['how'] ?? '', $cardFixes, mb_substr((string) ($said['text'] ?? ''), 0, 300)]));
    $why = $FC::send(['admin_id' => 1, 'via' => 'fix_chat'], (string) $chat['chat_uuid'], 'Why does the plugin break?');
    $brief = (string) (end($aiAsked[0])['content'] ?? '');
    $toolOut = json_encode($aiAsked[count($aiAsked) - 1]);
    $whySaid = $why['messages'][1] ?? [];
    expect(count($aiAsked) === 2 && ($whySaid['how'] ?? '') === 'ai' && strpos($brief, "Sahdev's own checks read the site just now") !== false && strpos($brief, 'shiny-forms') !== false
        && strpos($toolOut, '3: function f(int|string') !== false && in_array('plugin_off', array_column((array) ($whySaid['cards'] ?? []), 'fix'), true),
        'A question goes to the AI, which starts from the findings, reads the line the error names, and the cards stay: ' . json_encode([count($aiAsked), $whySaid['how'] ?? '']));
    $found = G::resolve('example.com', 0, microtime(true) + 15);
    $tmp = ['checked' => [], 'offers' => [], 's' => null];
    $siteArr = ['domain' => 'example.com', 'path' => '/', 'scope' => 0, 'found' => $found];
    $files[$wpc] = "<?php\ndefine('DB_' . 'PASSWORD', '$fakeSecret');\nrequire_once ABSPATH . 'wp-settings.php';\n";
    $noCfg = $AG::run('read_lines', ['path' => $wpc], $siteArr, $found['acct'], $tmp, microtime(true) + 10);
    $noOut = $AG::run('read_lines', ['path' => '/etc/passwd'], $siteArr, $found['acct'], $tmp, microtime(true) + 10);
    $wpInfo = $AG::run('wordpress', [], $siteArr, $found['acct'], $tmp, microtime(true) + 10);
    expect(strpos($noCfg, 'never wp-config.php') !== false && strpos($noOut, 'inside the account only') !== false && strpos($wpInfo, 'plugins/shiny-forms: Shiny Forms 2.1') !== false,
        'read_lines never opens wp-config.php or a file outside the account; wordpress lists the plugins: ' . $wpInfo);
    $AG::$model = null;

    // A must-use plugin or drop-in.
    $sites['alice']['errors'] = [['date' => time(), 'entry' => "PHP Fatal error:  Uncaught Error: Class 'Redis' not found in $pub/wp-content/object-cache.php:12"]];
    $files["$pub/wp-content/object-cache.php"] = "<?php\nnew Redis();\n";
    T::$http = static function () use (&$files, $pub) { return strpos($files["$pub/wp-content/object-cache.php"], 'Switched off by Sahdev') !== false ? [200, 'fine'] : [500, 'Internal Server Error']; };
    $drop = $of($F::survey('example.com'), 'dropin_off')[0] ?? null;
    $r = $drop ? $F::apply('example.com', 'dropin_off', $drop['input'] + ['expect' => $drop['expect']], 'admin 1') : ['ok' => false, 'message' => 'no offer'];
    expect($r['ok'] && strpos($files["$pub/wp-content/object-cache.php"], "<?php\n/**\n * Switched off by Sahdev") === 0 && T::undo($r['id'], 'admin 1')['ok']
        && $files["$pub/wp-content/object-cache.php"] === "<?php\nnew Redis();\n", 'A broken drop-in is switched off and undone: ' . $r['message']);

    // WordPress's own memory cap, below PHP's.
    $files[$wpc] = $cfg0 = "<?php\ndefine('DB_NAME', 'alice_wp');\nrequire_once ABSPATH . 'wp-settings.php';\n";
    $sites['alice']['errors'] = [['date' => time(), 'entry' => "PHP Fatal error:  Allowed memory size of 41943040 bytes exhausted (tried to allocate 20480 bytes) in $pub/wp-includes/x.php"]];
    T::$http = static function () { return [200, 'fine']; };
    $s = $F::survey('example.com');
    $mem = $of($s, 'wp_memory')[0] ?? null;
    $r = $mem ? $F::apply('example.com', 'wp_memory', $mem['input'] + ['expect' => $mem['expect']], 'admin 1') : ['ok' => false, 'message' => 'no offer'];
    $phpMem = $sites['alice']['ini']['memory_limit'];
    expect($mem && $mem['input']['value'] === $phpMem && !$of($s, 'php_ini') && $r['ok']
        && strpos($files[$wpc], "define('WP_MEMORY_LIMIT', '" . $phpMem . "'); // set by Sahdev\nrequire_once ABSPATH") !== false, 'Out of memory below PHP\'s limit: WordPress gets PHP\'s limit: ' . $r['message']);
    expect(T::undo($r['id'], 'admin 1')['ok'] && $files[$wpc] === $cfg0
        && $F::wpConfigDefine("<?php\ndefine( 'WP_MEMORY_LIMIT', '64M' );\nrequire 'wp-settings.php';", 'WP_MEMORY_LIMIT', '256M') === "<?php\ndefine( 'WP_MEMORY_LIMIT', '256M' );\nrequire 'wp-settings.php';"
        && $F::wpConfigDefine("<?php\ndefine('X', 1);", 'WP_MEMORY_LIMIT', '256M') === null && $F::wpConfigDefine($cfg0, 'WP_HOME', "x'y") === null,
        'Undo puts wp-config.php back; a define is changed once, added only before wp-settings.php, and only with a plain value');

    // WordPress sends visitors to another address: staff only by default.
    $files["$pub/wp-settings.php"] = "<?php\n";
    $sites['alice']['errors'] = [];
    T::$http = static function () { return [200, 'fine', 'https://old.example.org/', false, 'WordPress']; };
    $s = $F::survey('example.com');
    $url = $of($s, 'wp_url')[0] ?? null;
    $r = $url ? $F::apply('example.com', 'wp_url', $url['input'] + ['expect' => $url['expect']], 'admin 1') : ['ok' => false, 'message' => 'no offer'];
    expect($url && $url['input']['value'] === 'https://example.com' && $X::level('wp_url') === 'staff' && $r['ok'] && strpos($files[$wpc], "define('WP_HOME', 'https://example.com');") !== false
        && strpos($files[$wpc], "define('WP_SITEURL', 'https://example.com');") !== false && in_array('redirect', array_column($s['findings'], 'id'), true) && T::undo($r['id'], 'admin 1')['ok'] && $files[$wpc] === $cfg0,
        'WordPress\'s address is set for this site, staff only by default, and undone: ' . $r['message']);

    // A hosting placeholder index.html in front of index.php; the .htaccess line is added, or the file created.
    $files["$pub/index.php"] = "<?php echo 'shop';\n";
    $files["$pub/index.html"] = "<html><title>Default Web Site Page</title></html>\n";
    $before = $files[$ht] ?? null;
    T::$http = static function () use (&$files, $ht) { return strpos($files[$ht] ?? '', 'DirectoryIndex index.php') === 0 ? [200, 'fine'] : [200, '<title>Default Web Site Page</title>']; };
    $dix = $of($F::survey('example.com'), 'dir_index')[0] ?? null;
    $r = $dix ? $F::apply('example.com', 'dir_index', $dix['input'] + ['expect' => $dix['expect']], 'admin 1') : ['ok' => false, 'message' => 'no offer'];
    expect($r['ok'] && $files[$ht] === "DirectoryIndex index.php index.html index.htm\n" . $before && T::undo($r['id'], 'admin 1')['ok'] && $files[$ht] === $before,
        'index.php opens before a placeholder index.html: one line first in .htaccess, undone: ' . $r['message']);
    unset($files[$ht]);
    $dix = $of($F::survey('example.com'), 'dir_index')[0] ?? null;
    $r = $dix ? $F::apply('example.com', 'dir_index', $dix['input'] + ['expect' => $dix['expect']], 'admin 1') : ['ok' => false, 'message' => 'no offer'];
    expect($r['ok'] && $files[$ht] === "DirectoryIndex index.php index.html index.htm\n" && T::undo($r['id'], 'admin 1')['ok'] && !isset($files[$ht]),
        'Without a .htaccess one is created, and its undo deletes it: ' . $r['message']);

    // PHP sizes and form fields; a line "not allowed here"; a bad certificate with the redirect on; a file list.
    $files[$ht] = "Options -Indexes\nRewriteEngine On\n";
    $sites['alice']['ini'] += ['post_max_size' => '8M', 'max_input_vars' => '1000'];
    $sites['alice']['errors'] = [['date' => time(), 'entry' => 'PHP Warning:  POST Content-Length of 20000000 bytes exceeds the limit of 8388608 bytes'],
        ['date' => time(), 'entry' => 'PHP Warning:  The uploaded file exceeds the upload_max_filesize directive'], ['date' => time(), 'entry' => 'PHP Warning:  Unknown: Input variables exceeded 1000.'],
        ['date' => time(), 'entry' => "$pub/.htaccess: Options not allowed here"]];
    $sites['alice']['cert_until'] = 1000;
    $sites['alice']['https'] = 1;
    T::$http = static function () { return [200, '<title>Index of /</title>']; };
    unset($files["$pub/index.php"], $files["$pub/index.html"]);
    $files["$pub/wp-blog-header.php"] = "<?php\n";
    $s = $F::survey('example.com');
    $ini = array_column(array_column($of($s, 'php_ini'), 'input'), 'value', 'directive');
    $httpsOff = $of($s, 'https')[0]['input']['value'] ?? '';
    expect($ini === ['post_max_size' => '64M', 'upload_max_filesize' => '64M', 'max_input_vars' => '3000'] && ($of($s, 'htaccess')[0]['input']['command'] ?? '') === 'Options'
        && $of($s, 'autossl') && $httpsOff === '0' && $of($s, 'index') && in_array('cert', array_column($s['findings'], 'id'), true),
        'Sizes, form fields, a line "not allowed here", a bad certificate with the redirect on and a file list each get their card: ' . json_encode([$ini, array_column($s['offers'], 'fix')]));
    $vars = $of($s, 'php_ini');
    $vars = array_values(array_filter($vars, static function ($o) { return $o['input']['directive'] === 'max_input_vars'; }))[0];
    T::$http = static function () { return [200, 'fine']; };
    $r = $F::apply('example.com', 'php_ini', $vars['input'] + ['expect' => $vars['expect']], 'admin 1');
    expect($r['ok'] && $sites['alice']['ini']['max_input_vars'] === '3000' && T::undo($r['id'], 'admin 1')['ok'] && $sites['alice']['ini']['max_input_vars'] === '1000', 'A new PHP setting is set and undone: ' . $r['message']);
    $files = $keepFiles;
    $sites['alice'] = $keepSite;

    // Account finding: the DNS points to no server of WHMCS (a proxy): every cPanel server is asked.
    $world['domain_owners']['web2.example.net']['proxied.example.net'] = 'carol';
    G::$dns = static function ($h) { return $h === 'proxied.example.net' ? '203.0.113.50' : ''; };
    $calls = [];
    $px = G::resolve('proxied.example.net', 0, microtime(true) + 15);
    $askedHosts = array_values(array_unique(array_map(static function ($c) { return parse_url($c['url'], PHP_URL_HOST); }, array_filter($calls, static function ($c) { return $c['fn'] === 'WHM::getdomainowner'; }))));
    $nobody = G::resolve('ghost.example.net', 0, microtime(true) + 15)['error'];
    $mine = G::resolve('proxied.example.net', 1, microtime(true) + 15);
    expect(($px['acct']['cp_user'] ?? '') === 'carol' && (int) ($px['acct']['service_id'] ?? 0) === 30 && !empty($px['acct']['wide']) && count($askedHosts) === 2
        && strpos($nobody, 'Sahdev asked WHM on 2 cPanel servers') !== false && strpos($nobody, 'none of their accounts holds') !== false && $mine['acct'] === null,
        'A site behind a proxy is found by asking every cPanel server (staff only), and the message says so when none holds it: ' . json_encode([$px['error'], $askedHosts, $nobody]));
    unset($world['domain_owners']['web2.example.net']['proxied.example.net']);

    // A suspended service: found, and named as the cause.
    DB::$db->exec("INSERT INTO tblhosting (id,userid,domain,username,domainstatus,server,suspendreason) VALUES (70,8,'paused.example.net','dave','Suspended',2,'Overdue on payment')");
    $world['domain_owners']['web2.example.net']['paused.example.net'] = 'dave';
    G::$dns = static function ($h) { return $h === 'paused.example.net' ? '192.0.2.20' : ''; };
    T::$http = static function () { return [200, 'This Account has been suspended', 'http://paused.example.net/cgi-sys/suspendedpage.cgi']; };
    $ps = $F::survey('paused.example.net');
    $sus = array_values(array_filter((array) ($ps['findings'] ?? []), static function ($f) { return $f['id'] === 'suspended'; }))[0] ?? [];
    expect($ps['suspended'] === 'Overdue on payment' && strpos((string) ($sus['cause'] ?? ''), 'Overdue on payment') !== false && $sus['sure'],
        'A suspended service is found, and the finding names its reason: ' . json_encode($ps['findings'] ?? $ps));
    DB::$db->exec('DELETE FROM tblhosting WHERE id = 70');
    unset($world['domain_owners']['web2.example.net']['paused.example.net']);
    T::$http = static function () { return [200, 'fine']; };
    G::$dns = static function ($h) { return ''; };

    // An older table gets the new columns, and its rows read as changes with undo.
    DB::$db->exec('CREATE TABLE old_ops AS SELECT id, server_id, cp_user, status FROM ' . T::TABLE);
    expect(DB::schema()->hasColumn(T::TABLE, 'lane') && DB::schema()->hasColumn(T::TABLE, 'one_way'), 'A new table has the lane and one-way columns');
    DB::$db->exec('DROP TABLE ' . T::TABLE);
    DB::$db->exec('CREATE TABLE ' . T::TABLE . ' (id INTEGER PRIMARY KEY, server_id INTEGER, cp_user TEXT, status TEXT, recheck_at INTEGER DEFAULT 0)');
    T::ensureSchema();
    expect(DB::schema()->hasColumn(T::TABLE, 'lane') && DB::schema()->hasColumn(T::TABLE, 'one_way'), 'An existing table gets both columns on the next request');

    echo "PASS: account transaction, {$count} checks\n";
}
