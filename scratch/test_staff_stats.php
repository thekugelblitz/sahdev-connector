<?php
/**
 * Staff stats (lib/StaffStats.php), offline: an in-memory Capsule plays WHMCS's tables.
 * Covers one admin's week (replies, solved, fastest fix, first reply, thanks, late night), that
 * another admin's work never shows on the card, finished weeks being kept, and time saved.
 *
 *   php scratch/test_staff_stats.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $tables = [];
        public static function table($name) { return new Query($name); }
        public static function schema() { return new Schema(); }
    }
    class Schema
    {
        public function hasTable($name) { return array_key_exists($name, Capsule::$tables); }
        public function create($name, $define) { Capsule::$tables[$name] = []; }
    }
    class Rows extends \ArrayObject
    {
        public function keys() { return new Rows(array_keys($this->getArrayCopy())); }
        public function all() { return $this->getArrayCopy(); }
    }
    class Query
    {
        private $name;
        private $tests = [];
        private $order = null;
        private $limit = null;
        public function __construct($name) { $this->name = $name; }
        public function where($col, $op = null, $val = null)
        {
            if (is_array($col)) {
                foreach ($col as $k => $v) $this->where($k, '=', $v);
                return $this;
            }
            if (func_num_args() === 2) [$op, $val] = ['=', $op];
            $this->tests[] = function ($r) use ($col, $op, $val) {
                $x = $r[$col] ?? null;
                switch ($op) {
                    case '=': return $x == $val;
                    case '!=': return $x != $val;
                    case '>=': return $x >= $val;
                    case '<': return $x < $val;
                }
                throw new \Exception("op $op");
            };
            return $this;
        }
        public function whereIn($col, $vals) { $this->tests[] = function ($r) use ($col, $vals) { return in_array($r[$col] ?? null, $vals); }; return $this; }
        public function whereNotNull($col) { $this->tests[] = function ($r) use ($col) { return ($r[$col] ?? null) !== null; }; return $this; }
        public function orderBy($col) { $this->order = $col; return $this; }
        public function limit($n) { $this->limit = $n; return $this; }
        private function rows()
        {
            $out = [];
            foreach (Capsule::$tables[$this->name] ?? [] as $i => $r) {
                foreach ($this->tests as $t) if (!$t($r)) continue 2;
                $out[$i] = $r;
            }
            if ($this->order) uasort($out, function ($a, $b) { return $a[$this->order] <=> $b[$this->order]; });
            return $this->limit ? array_slice($out, 0, $this->limit, true) : $out;
        }
        public function get($cols = []) { return new Rows(array_map(function ($r) { return (object) $r; }, array_values($this->rows()))); }
        public function first($cols = []) { $r = $this->rows(); return $r ? (object) reset($r) : null; }
        public function value($col) { $r = $this->first(); return $r->$col ?? null; }
        public function pluck($val, $key = null)
        {
            $out = [];
            foreach ($this->rows() as $r) $key ? $out[$r[$key]] = $r[$val] : $out[] = $r[$val];
            return new Rows($out);
        }
        public function increment($col, $by, $extra = [])
        {
            $n = 0;
            foreach (array_keys($this->rows()) as $i) {
                Capsule::$tables[$this->name][$i][$col] += $by;
                Capsule::$tables[$this->name][$i] = $extra + Capsule::$tables[$this->name][$i];
                $n++;
            }
            return $n;
        }
        public function insertOrIgnore($row)
        {
            foreach (Capsule::$tables[$this->name] as $r) {
                if (isset($row['metric']) && $r['admin_id'] == $row['admin_id'] && $r['period'] == $row['period'] && $r['metric'] == $row['metric']) return 0;
            }
            Capsule::$tables[$this->name][] = $row;
            return 1;
        }
    }
}

namespace {
    define('WHMCS', true);
    require __DIR__ . '/../lib/StaffStats.php';

    use SahdevCloud\Lib\StaffStats;
    use WHMCS\Database\Capsule;

    $fail = 0;
    function check($ok, $what) { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n"; if (!$ok) $fail++; }

    $mon = strtotime('2026-12-07 00:00:00'); // a Monday
    $d = function ($s) use ($mon) { return date('Y-m-d H:i:s', $mon + $s); };
    Capsule::$tables = [
        'tbladmins' => [
            ['id' => 1, 'firstname' => 'Priya', 'lastname' => 'Shah', 'username' => 'priya'],
            ['id' => 2, 'firstname' => 'Ravi', 'lastname' => 'K', 'username' => 'ravi'],
        ],
        'tbltickets' => [
            ['id' => 10, 'date' => $d(3600 * 9), 'status' => 'Closed'],        // Mon 09:00
            ['id' => 11, 'date' => $d(3600 * 10), 'status' => 'Open'],
            ['id' => 12, 'date' => $d(3600 * 11), 'status' => 'Closed'],       // Ravi's
        ],
        'tblticketreplies' => [
            ['id' => 1, 'tid' => 10, 'admin' => 'Priya Shah', 'date' => $d(3600 * 9 + 600), 'message' => 'Fixed.'],   // 10 min
            ['id' => 2, 'tid' => 10, 'admin' => '', 'date' => $d(3600 * 9 + 900), 'message' => 'Thank you so much!'],
            ['id' => 3, 'tid' => 11, 'admin' => 'Ravi K', 'date' => $d(3600 * 10 + 1800), 'message' => 'Looking.'],   // Ravi first
            ['id' => 4, 'tid' => 11, 'admin' => 'priya', 'date' => $d(3600 * 23), 'message' => 'Late reply'],         // 23:00, username
            ['id' => 5, 'tid' => 12, 'admin' => 'Ravi K', 'date' => $d(3600 * 12), 'message' => 'Done'],
            ['id' => 6, 'tid' => 12, 'admin' => '', 'date' => $d(3600 * 13), 'message' => 'thanks Ravi'],
            ['id' => 7, 'tid' => 10, 'admin' => 'Priya Shah', 'date' => $d(-3600), 'message' => 'last week'],         // outside the week
        ],
        'tblsahdevcli_staff_alerts' => [
            ['admin_id' => 1, 'created_at' => $d(3600 * 2), 'seen_at' => $d(3600 * 2 + 60)],   // 02:00 seen
            ['admin_id' => 1, 'created_at' => $d(3600 * 3), 'seen_at' => null],                // not opened
            ['admin_id' => 2, 'created_at' => $d(3600 * 1), 'seen_at' => $d(3600 * 1 + 60)],   // Ravi's
        ],
    ];

    $w = StaffStats::week(1, $mon);
    check($w['replies'] === 2, 'replies count full name and username, only this week');
    check($w['tickets'] === 2, 'tickets helped');
    check($w['solved'] === 1, 'solved: helped tickets now closed');
    check($w['fastest_fix_min'] === 10, 'fastest fix in minutes');
    check($w['avg_first_reply_min'] === 10, 'first reply counts only tickets this admin answered first');
    check($w['thanks'] === 1, 'thanks from clients on their tickets only');
    check($w['late_replies'] === 1, 'late-night replies');
    check($w['late_alerts'] === 1, 'late-night alerts they opened');

    $r = StaffStats::week(2, $mon);
    check($r['replies'] === 2 && $r['thanks'] === 1 && $r['late_alerts'] === 1 && $r['late_replies'] === 0, "another admin's card has only their own work");

    check(StaffStats::forAdmin(0)['status'] === 'error', 'no admin, no card');

    // A finished week is worked out once and then read back.
    StaffStats::ensureSchema();
    $card = (new ReflectionMethod(StaffStats::class, 'stored'));
    $card->setAccessible(true);
    $first = $card->invoke(null, 1, $mon);
    Capsule::$tables['tblticketreplies'][] = ['id' => 8, 'tid' => 11, 'admin' => 'Priya Shah', 'date' => $d(3600 * 15), 'message' => 'more'];
    $again = $card->invoke(null, 1, $mon);
    check($first === $again && $again['replies'] === 2, 'a finished week is kept, not worked out again');

    StaffStats::bump('autopilot_reply');
    StaffStats::bump('autopilot_reply');
    StaffStats::bump('fix_applied');
    StaffStats::bump('check_run', 3);
    StaffStats::bump('made_up');
    $t = StaffStats::timeSaved();
    check($t['counts']['autopilot_reply'] === 2 && $t['counts']['check_run'] === 3, 'time saved counts events');
    check($t['minutes'] === 2 * 6 + 10 + 3 * 3, 'time saved minutes use the estimates');
    check(!isset($t['counts']['made_up']), 'unknown events are ignored');

    echo $fail ? "\n$fail failed\n" : "\nall passed\n";
    exit($fail ? 1 : 0);
}
