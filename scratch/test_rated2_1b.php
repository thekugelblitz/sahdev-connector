<?php
// Rated-2 fixes r3 and r8 (FixChat): runs the real lib/FixChat.php on an in-memory SQLite database with small stubs of its neighbours.
namespace SahdevCloud\Lib {
    class AccountProposals
    {
        public static function now() { return time(); }
        public static function adminActor($id) { return 'Admin #' . (int) $id; }
        public static function level($fix) { return 'pin'; }
    }
    class ChatService
    {
        public static function assistantName() { return 'Sahdev'; }
    }
    class AccountGateway
    {
        public static $prefer = 0;
        public static $memo = null;
        public static $throw = false;
        public static function fromCache(array $c, string $host, int $prefer)
        {
            if (self::$throw) {
                throw new \RuntimeException('SQLSTATE[HY000]: simulated DB error');
            }

            return null;
        }
        public static function remember($h, $c, $f) {}
    }
    class AccountFixes
    {
        public static function apply($domain, $fix, $input, $by, $path = '/', $opts = [])
        {
            return ['ok' => true, 'id' => 0, 'status' => 'refused', 'message' => 'stub'];
        }
    }
    class AccountTransaction
    {
        const UNDO_HOURS = 48;
        public static function entry($id) { return null; }
    }
}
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
    \WHMCS\Database\Capsule::$db = new \PDO('sqlite::memory:');
    \WHMCS\Database\Capsule::$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    require dirname(__DIR__) . '/lib/FixChat.php';
    use SahdevCloud\Lib\FixChat;
    use SahdevCloud\Lib\AccountGateway;
    use WHMCS\Database\Capsule;

    $fails = 0;
    function check($ok, $label) { global $fails; echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n"; if (!$ok) { $fails++; } }
    function addMsg($chat, array $cards): int
    {
        $m = new ReflectionMethod(FixChat::class, 'add'); // the real add(), as the chat itself uses it
        $m->setAccessible(true);
        $m->invoke(null, (int) $chat->id, 'sahdev', 'Sahdev', 't', $cards);

        return (int) Capsule::table(FixChat::MESSAGES)->orderBy('id', 'desc')->first()->id;
    }
    function cardState($id) { return json_decode(Capsule::table(FixChat::MESSAGES)->where('id', $id)->value('cards_json'), true)[0]['state']; }
    function mk($key) {
        return ['type' => 'fix', 'key' => $key, 'fix' => 'php_ini', 'title' => 'Raise memory', 'state' => 'new', 'ready' => true,
            'do' => ['domain' => 'example.com', 'path' => '/', 'fix' => 'php_ini', 'input' => ['expect' => str_repeat('b', 64)], 'service_id' => 7]];
    }

    FixChat::ensureSchema();

    // r3: a database error while Apply prepares must not leave the chat busy.
    $chat = FixChat::open(1, '', true);
    $k3 = str_repeat('a', 16);
    addMsg($chat, [mk($k3)]);
    Capsule::table(FixChat::CHATS)->where('id', $chat->id)->update(['acct_json' => json_encode(['service_id' => 7, 'host' => 'example.com']), 'acct_at' => time()]);
    AccountGateway::$throw = true;
    $threw = false;
    try {
        FixChat::apply(['admin_id' => 1], (string) $chat->uuid, $k3);
    } catch (\Throwable $e) {
        $threw = true;
    }
    check($threw, 'r3 setup: the error reaches the caller');
    check((int) Capsule::table(FixChat::CHATS)->where('id', $chat->id)->value('busy_until') === 0, 'r3 chat is released after the error');
    AccountGateway::$throw = false;
    $r = FixChat::apply(['admin_id' => 1], (string) $chat->uuid, $k3);
    check(empty($r['busy']), 'r3 next click is not told still working');

    // r8: the same fix in an older and a newer answer: the older copy loses its buttons, a click acts on the newer one.
    $chat = FixChat::open(2, '', true);
    $k8 = str_repeat('c', 16);
    $old = addMsg($chat, [mk($k8)]);
    $new = addMsg($chat, [mk($k8)]);
    check(cardState($old) === 'superseded' && cardState($new) === 'new', 'r8 older copy is superseded, newer stays new');
    FixChat::skip(['admin_id' => 1], (string) $chat->uuid, $k8);
    check(cardState($new) === 'skipped' && cardState($old) === 'superseded', 'r8 Skip marks the newer card only');

    exit($fails ? 1 : 0);
}
