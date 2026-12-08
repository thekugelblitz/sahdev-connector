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
            Capsule::$db->exec('CREATE TABLE ' . $name . ' (' . implode(', ', array_map(static function ($c) { return $c->sql(); }, $t->columns)) . ')');
        }
    }
    class Blueprint
    {
        public $engine; public $columns = [];
        public function __call($type, $args)
        {
            if (!isset($args[0]) || !is_string($args[0])) return new Column('', ''); // a table-level index
            return $this->columns[] = new Column($args[0], $type);
        }
    }
    class Column
    {
        private $name; private $type; private $default = null;
        public function __construct($name, $type) { $this->name = $name; $this->type = $type; }
        public function __call($modifier, $args) { if ($modifier === 'default') $this->default = $args[0]; return $this; }
        public function sql()
        {
            if ($this->type === 'increments') return $this->name . ' INTEGER PRIMARY KEY AUTOINCREMENT';

            return $this->name . ($this->default !== null ? ' DEFAULT ' . (is_string($this->default) ? "'" . $this->default . "'" : (int) $this->default) : '');
        }
    }
    class Query
    {
        private $table; private $joins = ''; private $filters = []; private $params = []; private $limit = 1000; private $order = '';
        public function __construct($name) { $this->table = $name; }
        public function leftJoin($table, $a, $op, $b) { $this->joins .= " LEFT JOIN $table ON $a $op $b"; return $this; }
        public function where($column, $op, $value = null)
        {
            if (func_num_args() === 2) { $value = $op; $op = '='; }
            $this->filters[] = "$column $op ?"; $this->params[] = $value;

            return $this;
        }
        public function whereIn($column, array $values)
        {
            $this->filters[] = $column . ' IN (' . implode(',', array_fill(0, count($values), '?')) . ')';
            $this->params = array_merge($this->params, $values);

            return $this;
        }
        public function orderBy($column) { $this->order = ' ORDER BY ' . $column; return $this; }
        public function limit($n) { $this->limit = $n; return $this; }
        private function tail() { return $this->filters ? ' WHERE ' . implode(' AND ', $this->filters) : ''; }
        public function get($fields = ['*'])
        {
            $q = Capsule::$db->prepare('SELECT ' . implode(',', $fields) . ' FROM ' . $this->table . $this->joins . $this->tail() . $this->order . ' LIMIT ' . $this->limit);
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

    DB::$db = new PDO('sqlite::memory:');
    DB::$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    DB::$db->exec('CREATE TABLE tblservers (id INTEGER PRIMARY KEY, name TEXT, type TEXT, hostname TEXT, ipaddress TEXT, secure TEXT, port INTEGER, username TEXT, password TEXT, accesshash TEXT, disabled INTEGER)');
    // Not real credentials: the fake WHM below accepts anything.
    DB::$db->exec("INSERT INTO tblservers VALUES (1,'Web 1','cpanel','web1.example.net','192.0.2.10','on',NULL,'root','fake-password-for-tests','fake-token-for-tests',0),"
        . "(2,'Web 2','cpanel','web2.example.net','192.0.2.20','on',NULL,'root','fake-password-for-tests','fake-token-for-tests',0)");
    DB::$db->exec('CREATE TABLE tblhosting (id INTEGER, userid INTEGER, domain TEXT, username TEXT, domainstatus TEXT, server INTEGER)');
    DB::$db->exec("INSERT INTO tblhosting VALUES (10,1,'example.com','alice','Active',1),(20,2,'other.example.net','bob','Active',1),(30,3,'second.example.org','carol','Active',2)");

    $home = '/home/alice';
    $original = "# the customer's own rules\r\nRewriteEngine On\nSetEnv DB_PASSWORD not-a-real-secret-9\ncaf\xC3\xA9 \xE9\xFF";
    $files = ["$home/public_html/.htaccess" => $original];
    // What the fake server does wrong on request: each key is one kind of trouble a real server can make.
    $world = ['down' => false, 'drop_write' => false, 'mangle' => 0, 'deny' => '', 'post_fails' => '', 'crash' => '', 'ignore_charset' => false];
    $calls = [];
    S::$curl = static function ($url, $headers, $body = null) use (&$calls, &$world, &$files) {
        parse_str($body !== null ? $body : (string) parse_url($url, PHP_URL_QUERY), $q); // "cpanel.user" arrives as cpanel_user
        $fn = $q['cpanel_module'] . '::' . $q['cpanel_function'];
        $calls[] = ['user' => $q['cpanel_user'], 'fn' => $fn, 'url' => $url, 'post' => $body !== null, 'q' => $q, 'auth' => $headers[0]];
        if ($world['down']) return [false, 0, 'Connection timed out'];
        if ($body !== null && $world['post_fails'] === 'refused') return ['', 401, ''];
        if ($body !== null && $world['post_fails'] === 'timeout') return [false, 0, 'Operation timed out'];
        if ($world['deny'] === $fn) return [json_encode(['metadata' => ['result' => 0, 'reason' => 'Unknown function']]), 200, ''];
        $userHome = '/home/' . $q['cpanel_user'];
        $answer = null;
        if ($fn === 'DomainInfo::single_domain_data') {
            $answer = ['user' => $q['cpanel_user'], 'homedir' => $userHome, 'documentroot' => "$userHome/public_html", 'type' => 'main_domain'];
        } elseif ($fn === 'Fileman::get_file_content') {
            $path = $q['dir'] . '/' . $q['file'];
            if (strpos($path, $userHome . '/') === 0 && isset($files[$path])) {
                $asked = ($q['from_charset'] ?? '') === 'ISO-8859-1' && !$world['ignore_charset'];
                $answer = ['content' => $asked ? mb_convert_encoding($files[$path], 'UTF-8', 'ISO-8859-1') : mb_convert_encoding($files[$path], 'UTF-8', 'UTF-8'), 'dir' => $q['dir'], 'filename' => $q['file']];
            }
        } elseif ($fn === 'Fileman::save_file_content') {
            $path = $q['dir'] . '/' . $q['file'];
            if ($world['crash'] === 'before') throw new \RuntimeException('the request died before the change reached the server');
            if (strpos($path, $userHome . '/') === 0 && !$world['drop_write']) {
                $bytes = mb_convert_encoding($q['content'], 'ISO-8859-1', 'UTF-8');
                if ($world['mangle'] > 0) { $world['mangle']--; $bytes = str_replace("\r\n", "\n", $bytes) . "\n"; }
                $files[$path] = $bytes;
            }
            if ($world['crash'] === 'after') throw new \RuntimeException('the request died after the change reached the server');
            $answer = ['path' => $path, 'from_charset' => 'UTF-8', 'to_charset' => 'ISO-8859-1'];
        } elseif ($fn === 'Fileman::delete_file') {
            unset($files[$q['path']]);
            $answer = ['path' => $q['path']];
        }
        $uapi = $answer === null ? ['status' => 0, 'errors' => ['That is not available on this account.'], 'data' => null] : ['status' => 1, 'errors' => null, 'data' => $answer];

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
    foreach ([['Fileman', 'upload_files'], ['Mysql', 'delete_database'], ['Email', 'passwd_pop'], ['Fileman', 'get_file_content']] as $f) {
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
    foreach ([['dir' => '/home/bob/public_html'], ['dir' => "$home/../bob"], ['dir' => '/etc'], ['file' => '../x'], ['file' => 'a/b'], ['file' => ''], ['after' => str_repeat('x', T::MAX_BYTES + 1)], ['url' => ''], ['url' => 'file:///etc/passwd']] as $bad) {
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

    echo "PASS: account transaction, {$count} checks\n";
}
