<?php
/**
 * Staff app "Send draft" (mobile_autopilot_send, AutopilotDrafts::send/current) and the draft push routing
 * (MobileNotifyPrefs), offline: an in-memory SQLite Capsule and WHMCS doubles; never connects to WHMCS.
 * Covers the send (exact draft text, draft note removed), ticket_changed when a reply or note is newer than
 * the draft or the draft changed since the phone read it, the department refusal, a removed draft, a second
 * tap, a WHMCS failure that gives the draft back, and which phones get the "draft ready" push.
 *
 *   php scratch/test_mobile_autopilot_send.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $db;
        public static function table($name) { return new Query($name); }
        public static function connection() { return new Connection(); }
    }
    class Connection
    {
        public function transaction($cb)
        {
            Capsule::$db->beginTransaction();
            try { $r = $cb(); Capsule::$db->commit(); return $r; } catch (\Throwable $e) { Capsule::$db->rollBack(); throw $e; }
        }
    }
    class Query
    {
        private $table; private $where = []; private $params = []; private $order = '';
        public function __construct($name) { $this->table = $name; }
        public function where($col, $op, $val = null)
        {
            if (func_num_args() === 2) { $val = $op; $op = '='; }
            $this->where[] = "$col $op ?"; $this->params[] = $val;
            return $this;
        }
        public function orderBy($col, $dir = 'asc') { $this->order = " ORDER BY $col $dir"; return $this; }
        public function lockForUpdate() { return $this; }
        private function sql($select) { return "$select FROM {$this->table}" . ($this->where ? ' WHERE ' . implode(' AND ', $this->where) : '') . $this->order; }
        private function run($sql) { $q = Capsule::$db->prepare($sql); $q->execute($this->params); return $q; }
        public function first($columns = ['*']) { $r = $this->run($this->sql('SELECT ' . implode(', ', (array) $columns)) . ' LIMIT 1')->fetch(\PDO::FETCH_OBJ); return $r ?: null; }
        public function exists() { return (bool) $this->run($this->sql('SELECT 1') . ' LIMIT 1')->fetchColumn(); }
        public function value($col) { $r = $this->first([$col]); return $r ? $r->$col : null; }
        public function delete() { return $this->run(preg_replace('/^SELECT 1 /', 'DELETE ', $this->sql('SELECT 1')))->rowCount(); }
        public function update(array $values)
        {
            $sets = implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($values)));
            $q = Capsule::$db->prepare("UPDATE {$this->table} SET $sets" . ($this->where ? ' WHERE ' . implode(' AND ', $this->where) : ''));
            $q->execute(array_merge(array_values($values), $this->params));
            return $q->rowCount();
        }
        public function insert(array $row)
        {
            $q = Capsule::$db->prepare("INSERT INTO {$this->table} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')');
            return $q->execute(array_values($row));
        }
    }
}

namespace WHMCS\User {
    class Admin
    {
        public static $current;
        public $isDisabled = false;
        public $permissions = ['View Support Ticket'];
        public $departments = [2];
        public static function find($id) { return $id === 7 ? self::$current : null; }
        public function hasPermission($p) { return in_array($p, $this->permissions, true); }
        public function getSupportDepartmentIds() { return $this->departments; }
    }
}

namespace SahdevCloud\Lib {
    class PermissionService
    {
        const PERM_TICKET_AI = 'ticket_ai';
        public static $allowed = true;
        public static function hasPermission($adminId, $perm) { return self::$allowed; }
    }
    /** The app's reply path: records what WHMCS would get, as a new public reply row. */
    class MobileApiService
    {
        public static $calls = [];
        public static $fail = false;
        public static function replyTicket(int $adminId, int $ticketId, string $message, bool $isNote = false, ?string $newStatus = null): array
        {
            self::$calls[] = [$adminId, $ticketId, $message, $isNote];
            if (self::$fail) {
                return ['status' => 'error', 'error_code' => 'failed', 'message' => 'WHMCS did not send the reply: mail server down'];
            }
            \WHMCS\Database\Capsule::table('tblticketreplies')->insert(['tid' => $ticketId, 'message' => $message, 'date' => '2026-12-14 10:30:00']);
            return ['status' => 'success', 'message_id' => 99, 'is_note' => false, 'new_status' => 'Answered'];
        }
    }
}

namespace {
    define('WHMCS', true);
    require dirname(__DIR__) . '/lib/AutopilotDrafts.php';
    require dirname(__DIR__) . '/lib/MobileNotifyPrefs.php';

    use WHMCS\Database\Capsule as DB;
    use WHMCS\User\Admin;
    use SahdevCloud\Lib\AutopilotDrafts as Drafts;
    use SahdevCloud\Lib\MobileApiService as Replies;
    use SahdevCloud\Lib\MobileNotifyPrefs as Prefs;

    $activity = [];
    function logActivity($m) { $GLOBALS['activity'][] = $m; }
    function check($cond, $msg) { if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); exit(1); } }
    function refused($code, callable $cb, $msg)
    {
        try { $cb(); } catch (\Throwable $e) { check($e->getCode() === $code, "$msg: expected $code, got " . $e->getCode() . ' ' . $e->getMessage()); return $e; }
        check(false, "$msg: expected a refusal $code");
    }

    DB::$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    DB::$db->exec('CREATE TABLE tbltickets (id INTEGER PRIMARY KEY, did INTEGER, flag INTEGER)');
    DB::$db->exec('CREATE TABLE tblticketnotes (id INTEGER PRIMARY KEY AUTOINCREMENT, ticketid INTEGER, admin TEXT, date TEXT, message TEXT, attachments TEXT, editor TEXT)');
    DB::$db->exec('CREATE TABLE tblticketreplies (id INTEGER PRIMARY KEY AUTOINCREMENT, tid INTEGER, message TEXT, date TEXT)');
    foreach ([[1, 2], [2, 3], [3, 2], [4, 2], [5, 2]] as [$id, $did]) {
        DB::table('tbltickets')->insert(['id' => $id, 'did' => $did, 'flag' => 0]);
    }
    // Real quotes and ampersands: the draft goes out byte for byte.
    $text = "Hi Sam,\n\nYour site \"shop & blog\" is back. <b>No</b> action needed.";
    $note = function ($id, $ticket, $message, $date) {
        DB::table('tblticketnotes')->insert(['id' => $id, 'ticketid' => $ticket, 'admin' => 'Sahdev AI', 'date' => $date,
            'message' => $message, 'attachments' => '', 'editor' => 'markdown']);
    };
    DB::table('tblticketreplies')->insert(['tid' => 1, 'message' => 'Client: my site is down', 'date' => '2026-12-14 09:00:00']);
    $note(10, 1, Drafts::PREFIX . $text, '2026-12-14 09:05:00');
    $note(20, 2, Drafts::PREFIX . 'Other department', '2026-12-14 09:05:00');
    DB::table('tblticketreplies')->insert(['tid' => 3, 'message' => 'Client asked', 'date' => '2026-12-14 09:00:00']);
    $note(30, 3, Drafts::PREFIX . 'Stale after the client wrote again', '2026-12-14 09:05:00');
    DB::table('tblticketreplies')->insert(['tid' => 3, 'message' => 'Client: also my email', 'date' => '2026-12-14 09:10:00']);
    $note(40, 4, Drafts::PREFIX . 'Stale after a colleague added a note', '2026-12-14 09:05:00');
    $note(41, 4, 'Colleague: checking the server first', '2026-12-14 09:06:00');
    $note(50, 5, Drafts::PREFIX . 'Reply goes out after a failed try', '2026-12-14 09:05:00');
    Admin::$current = new Admin();

    // current(): the push carries a draft id only while the draft is the ticket's latest word.
    check(Drafts::current(1) === 10, 'current draft on ticket 1');
    check(Drafts::current(3) === 0 && Drafts::current(4) === 0, 'no draft id once a reply or note is newer');
    check(Drafts::current(99) === 0, 'no draft on an unknown ticket');

    // Department and permission refusals, before anything is touched.
    refused(403, function () { Drafts::send(2, 20, 7); }, 'other department');
    refused(403, function () { Drafts::send(1, 10, 8); }, 'unknown admin');
    \SahdevCloud\Lib\PermissionService::$allowed = false;
    refused(403, function () { Drafts::send(1, 10, 7); }, 'no Ticket AI permission');
    \SahdevCloud\Lib\PermissionService::$allowed = true;
    check(DB::table('tblticketnotes')->where('id', 20)->exists() && !Replies::$calls, 'refusals send nothing and keep the draft');

    // ticket_changed (409): a newer reply, a newer note, or a draft edited since the phone read it.
    $e = refused(409, function () { Drafts::send(3, 30, 7); }, 'reply newer than the draft');
    check($e->getMessage() === 'Ticket changed, open to review.', 'ticket_changed wording');
    refused(409, function () { Drafts::send(4, 40, 7); }, 'note newer than the draft');
    refused(409, function () { Drafts::send(1, 10, 7, hash('sha256', 'an older version')); }, 'draft edited since the phone read it');
    check(!Replies::$calls && DB::table('tblticketnotes')->where('id', 30)->exists(), 'ticket_changed sends nothing and keeps the draft');

    // Not a draft / wrong ticket / removed draft: 404.
    refused(404, function () { Drafts::send(4, 41, 7); }, 'an ordinary note is not a draft');
    refused(404, function () { Drafts::send(1, 20, 7); }, 'a draft of another ticket');

    // The send: exact text through the reply path, draft removed, audit line without the text.
    $revision = hash('sha256', Drafts::PREFIX . $text);
    $res = Drafts::send(1, 10, 7, $revision);
    check(($res['status'] ?? '') === 'success', 'send succeeds');
    check(Replies::$calls === [[7, 1, $text, false]], 'the exact draft goes out as a public reply by the admin');
    check(!DB::table('tblticketnotes')->where('id', 10)->exists(), 'draft note removed');
    check(count($activity) === 1 && strpos($activity[0], 'shop') === false, 'one audit line, without the draft text');

    // A second tap (or a second phone) finds no draft.
    refused(404, function () { Drafts::send(1, 10, 7, ''); }, 'removed draft');
    check(count(Replies::$calls) === 1, 'second tap sends nothing');

    // WHMCS refuses the reply: the draft comes back as it was, and can be sent later.
    Replies::$fail = true;
    $e = refused(502, function () { Drafts::send(5, 50, 7); }, 'WHMCS failure');
    check(strpos($e->getMessage(), 'mail server down') !== false, 'WHMCS failure is explained');
    $back = DB::table('tblticketnotes')->where('id', 50)->first();
    check($back && $back->message === Drafts::PREFIX . 'Reply goes out after a failed try' && $back->date === '2026-12-14 09:05:00', 'draft restored unchanged');
    Replies::$fail = false;
    check((Drafts::send(5, 50, 7)['status'] ?? '') === 'success', 'restored draft sends');

    // Push routing: "draft ready" alerts reach only phones that turned Send draft on.
    $draftPush = ['event_type' => 'ticket', 'action_type' => 'draft', 'department_id' => '2'];
    $ch = 'sahdev_tickets_channel';
    check(Prefs::kind($draftPush) === 'autopilot_drafts', 'draft push kind');
    check(Prefs::route(null, $draftPush, $ch) === null, 'phone without choices (older app): no draft push');
    check(Prefs::route('{"new_tickets":true}', $draftPush, $ch) === null, 'Send draft off: no draft push');
    check(Prefs::route('{"autopilot_drafts":true}', $draftPush, $ch) === $ch, 'Send draft on: draft push');
    check(Prefs::route('{"autopilot_drafts":true,"departments_off":[2]}', $draftPush, $ch) === null, 'department off still wins');
    check(Prefs::route(null, ['event_type' => 'ticket', 'action_type' => 'reply'], $ch) === $ch, 'other ticket pushes unchanged');
    $clean = Prefs::clean(['autopilot_drafts' => 'false', 'hide_on_lock_screen' => true, 'junk' => 1]);
    check($clean['autopilot_drafts'] === false && $clean['hide_on_lock_screen'] === true && !isset($clean['junk']), 'clean keeps the two new choices');
    check(Prefs::hidesOnLockScreen('{"hide_on_lock_screen":true}') && !Prefs::hidesOnLockScreen(null) && !Prefs::hidesOnLockScreen('{"hide_on_lock_screen":false}'), 'lock screen choice');
    check(Prefs::privateText(['event_type' => 'ticket', 'action_type' => 'reply', 'subject' => 'Site down', 'client_name' => 'Sam'])
        === ['Customer replied', 'Open Sahdev to read it.'], 'private words name only the kind');
    check(Prefs::privateText(['event_type' => 'ticket', 'action_type' => 'opened'])[0] === 'New ticket'
        && Prefs::privateText(['event_type' => 'incident'])[0] === 'Incident alert'
        && Prefs::privateText(['event_type' => 'chat_message'])[0] === 'New chat'
        && Prefs::privateText(['event_type' => 'something_new'])[0] === 'Sahdev alert', 'private words per kind');

    echo "PASS: mobile_autopilot_send (send, ticket_changed, departments, removed draft, restore, draft push routing)\n";
}
