<?php
/**
 * Offline regression for the staff-app ticket and note writes in MobileApiService: reply, internal
 * note, new ticket, ticket update and client note go through WHMCS localAPI as the paired admin
 * (AddTicketReply, AddTicketNote, OpenTicket, UpdateTicket, AddClientNote), a WHMCS refusal is an
 * error with no table write around it, and every response keeps the keys installed apps read.
 * Real SQL on in-memory SQLite through a small Capsule shim; localAPI is recorded and scripted,
 * and plays WHMCS by writing the rows itself on success.
 *
 *   php scratch/test_mobile_ticket_writes.php
 */

namespace WHMCS\Database {
    class Capsule
    {
        public static $db;
        public static $writes = [];
        public static function table($table) { return new Query($table); }
        public static function schema() { return new Schema(); }
    }
    class Schema
    {
        public function hasColumn($table, $col)
        {
            foreach (Capsule::$db->query("PRAGMA table_info({$table})")->fetchAll(\PDO::FETCH_OBJ) as $c) {
                if ($c->name === $col) return true;
            }
            return false;
        }
    }
    class Query
    {
        private $from;
        private $wheres = [];
        private $bindings = [];
        private $order = '';
        private $limit = null;

        public function __construct($table) { $this->from = $table; }
        public function where($col, $op = null, $val = null)
        {
            if (func_num_args() === 2) { $val = $op; $op = '='; }
            $this->wheres[] = $col . ' ' . strtoupper($op) . ' ?';
            $this->bindings[] = is_bool($val) ? (int) $val : $val;
            return $this;
        }
        public function orderBy($col, $dir = 'asc') { $this->order = " ORDER BY {$col} " . (strtolower($dir) === 'desc' ? 'DESC' : 'ASC'); return $this; }
        public function get($cols = ['*'])
        {
            $sql = 'SELECT ' . implode(', ', (array) $cols) . ' FROM ' . $this->from . ($this->wheres ? ' WHERE ' . implode(' AND ', $this->wheres) : '')
                . $this->order . ($this->limit !== null ? ' LIMIT ' . (int) $this->limit : '');
            $q = Capsule::$db->prepare($sql);
            $q->execute($this->bindings);
            return $q->fetchAll(\PDO::FETCH_OBJ);
        }
        public function first($cols = ['*']) { $this->limit = 1; $rows = $this->get($cols); return $rows[0] ?? null; }
        public function value($col) { $r = $this->first([$col]); return $r ? $r->$col : null; }
        public function exists() { return $this->first() !== null; }
        // Writes are recorded, never run: a core-table write here is what this fixture forbids.
        public function insert($row) { Capsule::$writes[] = $this->from; return true; }
        public function insertGetId($row) { Capsule::$writes[] = $this->from; return 0; }
        public function update($row) { Capsule::$writes[] = $this->from; return 0; }
        public function delete() { Capsule::$writes[] = $this->from; return 0; }
    }
}

namespace Carbon {
    class Carbon
    {
        public static function now() { return new \DateTime(); }
    }
}

namespace {
    define('WHMCS', true);

    $GLOBALS['api_calls'] = [];
    $GLOBALS['api_answers'] = [];

    /** Records each call and, on success, writes what WHMCS itself would write. */
    function localAPI($command, $params = [], $admin = '')
    {
        $GLOBALS['api_calls'][] = [$command, $params, $admin];
        $answer = $GLOBALS['api_answers'][$command] ?? ['result' => 'success'];
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        if (($answer['result'] ?? '') !== 'success') {
            return $answer;
        }
        $db = \WHMCS\Database\Capsule::$db;
        switch ($command) {
            case 'AddTicketReply':
                $db->prepare('INSERT INTO tblticketreplies (tid, admin, message) VALUES (?, ?, ?)')->execute([$params['ticketid'], $admin, $params['message']]);
                $db->prepare('UPDATE tbltickets SET status = ? WHERE id = ?')->execute([$params['status'] ?? 'Answered', $params['ticketid']]);
                break;
            case 'AddTicketNote':
                $db->prepare('INSERT INTO tblticketnotes (ticketid, admin, message) VALUES (?, ?, ?)')->execute([$params['ticketid'], $admin, $params['message']]);
                break;
            case 'OpenTicket':
                $db->prepare("INSERT INTO tbltickets (did, userid, status, urgency, flag) VALUES (?, ?, 'Open', ?, 0)")->execute([$params['deptid'], $params['clientid'], $params['priority']]);
                $answer += ['id' => (int) $db->lastInsertId(), 'tid' => 'ABC-' . $db->lastInsertId()];
                break;
            case 'UpdateTicket':
                foreach (['status' => 'status', 'priority' => 'urgency', 'deptid' => 'did', 'flag' => 'flag'] as $param => $column) {
                    if (isset($params[$param])) {
                        $db->prepare("UPDATE tbltickets SET {$column} = ? WHERE id = ?")->execute([$params[$param], $params['ticketid']]);
                    }
                }
                if (!empty($params['removeFlag'])) {
                    $db->prepare('UPDATE tbltickets SET flag = 0 WHERE id = ?')->execute([$params['ticketid']]);
                }
                break;
            case 'AddClientNote':
                $db->prepare('INSERT INTO tblnotes (userid, note) VALUES (?, ?)')->execute([$params['userid'], $params['notes']]);
                $answer += ['noteid' => (int) $db->lastInsertId()];
                break;
        }
        return $answer;
    }
    function logActivity($msg, $userId = 0) {}

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function fresh(): void
    {
        $GLOBALS['api_calls'] = [];
        $GLOBALS['api_answers'] = [];
        \WHMCS\Database\Capsule::$writes = [];
    }
    /** Core WHMCS tables written directly (Sahdev's own tblsahdev* tables, e.g. the module log, are allowed). */
    function core_writes(): array
    {
        return array_values(array_filter(\WHMCS\Database\Capsule::$writes, function ($t) { return strpos($t, 'tblsahdev') !== 0; }));
    }
    function one_call(): array
    {
        return count($GLOBALS['api_calls']) === 1 ? $GLOBALS['api_calls'][0] : [null, [], ''];
    }
    function cell(string $sql)
    {
        return \WHMCS\Database\Capsule::$db->query($sql)->fetchColumn();
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    \WHMCS\Database\Capsule::$db = $pdo;
    foreach ([
        'CREATE TABLE tbladmins (id INTEGER PRIMARY KEY, username TEXT, firstname TEXT, lastname TEXT, disabled INT DEFAULT 0)',
        'CREATE TABLE tbltickets (id INTEGER PRIMARY KEY, did INT, userid INT, status TEXT, urgency TEXT, flag INT)',
        'CREATE TABLE tblticketreplies (id INTEGER PRIMARY KEY, tid INT, admin TEXT, message TEXT)',
        'CREATE TABLE tblticketnotes (id INTEGER PRIMARY KEY, ticketid INT, admin TEXT, message TEXT)',
        'CREATE TABLE tblclients (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, email TEXT)',
        'CREATE TABLE tblnotes (id INTEGER PRIMARY KEY, userid INT, note TEXT)',
        'CREATE TABLE tblhosting (id INTEGER PRIMARY KEY, userid INT)',
        'CREATE TABLE tbldomains (id INTEGER PRIMARY KEY, userid INT)',
        'INSERT INTO tblhosting VALUES (12, 7), (13, 8)',
        'INSERT INTO tbldomains VALUES (5, 7)',
        "INSERT INTO tbladmins VALUES (1, 'alice', 'Alice', 'Admin', 0), (3, 'carol', 'Carol', 'Gone', 1)",
        "INSERT INTO tbltickets VALUES (1, 1, 7, 'Open', 'Medium', 0), (2, 1, 7, 'Open', 'Low', 0)",
        "INSERT INTO tblticketreplies VALUES (40, 1, '', 'Hello')",
        "INSERT INTO tblticketnotes VALUES (60, 1, 'alice', 'Old note')",
        "INSERT INTO tblclients VALUES (7, 'Cora', 'Client', 'cora@example.test')",
        "INSERT INTO tblnotes VALUES (80, 7, 'Old')",
    ] as $sql) {
        $pdo->exec($sql);
    }

    require_once __DIR__ . '/../lib/MobileAccess.php';
    require_once __DIR__ . '/../lib/ChatImages.php';
    require_once __DIR__ . '/../lib/ClientAiImages.php';
    require_once __DIR__ . '/../lib/TicketPictures.php';
    require_once __DIR__ . '/../lib/MobileApiService.php';
    $api = \SahdevCloud\Lib\MobileApiService::class;
    $keys = function (array $r) { $k = array_keys($r); sort($k); return $k; };

    echo "=== MOBILE TICKET AND NOTE WRITES (staff app) ===\n\n";

    echo "[1/6] Ticket reply goes through AddTicketReply as the admin...\n";
    fresh();
    $r = $api::replyTicket(1, 1, 'We fixed it.');
    [$cmd, $params, $as] = one_call();
    check($cmd === 'AddTicketReply' && $as === 'alice', 'AddTicketReply runs as alice');
    check($params === ['ticketid' => 1, 'message' => 'We fixed it.', 'adminusername' => 'Alice Admin', 'markdown' => true, 'status' => 'Answered'], 'reply sends ticket, message, the admin\'s full name (6.9.25), Markdown and status Answered');
    check($keys($r) === ['admin', 'date', 'is_note', 'message_id', 'new_status', 'status'], 'reply keeps its keys (status, message_id, is_note, admin, new_status, date)');
    check($r['status'] === 'success' && $r['message_id'] === 41 && $r['is_note'] === false && $r['admin'] === 'Alice Admin' && $r['new_status'] === 'Answered', 'message_id is the reply WHMCS saved (#41), admin shown by name');
    check(cell('SELECT status FROM tbltickets WHERE id = 1') === 'Answered' && !core_writes(), 'WHMCS set the status; no direct table write');
    fresh();
    $r = $api::replyTicket(1, 1, 'Closing now.', false, 'Closed');
    check(one_call()[1]['status'] === 'Closed' && $r['new_status'] === 'Closed', 'a chosen status is passed to WHMCS and answered back');

    echo "\n[2/6] Internal note goes through AddTicketNote as the admin...\n";
    fresh();
    $r = $api::replyTicket(1, 1, 'Checked the logs.', true);
    [$cmd, $params, $as] = one_call();
    check($cmd === 'AddTicketNote' && $as === 'alice' && $params === ['ticketid' => 1, 'message' => 'Checked the logs.', 'markdown' => true], 'AddTicketNote as alice with ticket, message and Markdown');
    check($keys($r) === ['admin', 'date', 'is_note', 'message_id', 'status'], 'note keeps its keys (status, message_id, is_note, admin, date)');
    check($r['message_id'] === 61 && $r['is_note'] === true && !core_writes(), 'message_id is the note WHMCS saved (#61); no direct table write');

    // The admin's WHMCS signature goes below a reply (as on the WHMCS ticket page), never on a note, never twice.
    $pdo->exec('ALTER TABLE tbladmins ADD COLUMN signature TEXT');
    $pdo->exec("UPDATE tbladmins SET signature = 'Alice &amp; the team' WHERE id = 1");
    fresh();
    $api::replyTicket(1, 1, 'We fixed it.');
    check(one_call()[1]['message'] === "We fixed it.\n\nAlice & the team", 'reply gets the signature below it, decoded');
    fresh();
    $api::replyTicket(1, 1, "Done.\n\nAlice & the team");
    check(one_call()[1]['message'] === "Done.\n\nAlice & the team", 'a signature staff already typed is not added twice');
    fresh();
    $api::replyTicket(1, 1, 'Internal only.', true);
    check(one_call()[1]['message'] === 'Internal only.', 'a note gets no signature');
    $pdo->exec("UPDATE tbladmins SET signature = '' WHERE id = 1");

    echo "\n[3/6] Refusals and broken calls are errors, with nothing written around them...\n";
    $replies = cell('SELECT COUNT(*) FROM tblticketreplies');
    $notes = cell('SELECT COUNT(*) FROM tblticketnotes');
    fresh();
    $GLOBALS['api_answers']['AddTicketReply'] = ['result' => 'error', 'message' => '<b>Ticket is locked</b>'];
    $r = $api::replyTicket(1, 1, 'Hi');
    check($r['status'] === 'error' && $r['error_code'] === 'failed' && strpos($r['message'], 'Ticket is locked') !== false && strpos($r['message'], '<b>') === false, 'a refused reply is error_code failed with the WHMCS reason in plain text');
    check(cell('SELECT COUNT(*) FROM tblticketreplies') === $replies && !core_writes() && count($GLOBALS['api_calls']) === 1, 'and no reply row appears (no fallback write, no retry)');
    fresh();
    $GLOBALS['api_answers']['AddTicketNote'] = ['result' => 'error', 'message' => 'Note refused'];
    $r = $api::replyTicket(1, 1, 'Hi', true);
    check($r['error_code'] === 'failed' && cell('SELECT COUNT(*) FROM tblticketnotes') === $notes && !core_writes(), 'a refused note is failed and no note row appears');
    fresh();
    $GLOBALS['api_answers']['AddTicketReply'] = new RuntimeException('DB gone at /home/whmcs/includes/x.php');
    $r = $api::replyTicket(1, 1, 'Hi');
    check($r['error_code'] === 'failed' && strpos($r['message'], '/home/') === false && !core_writes(), 'an exception inside WHMCS is failed without its detail');
    fresh();
    $r = $api::replyTicket(3, 1, 'Hi');
    check($r['error_code'] === 'failed' && strpos($r['message'], 'disabled') !== false && !$GLOBALS['api_calls'], 'a disabled admin is refused and WHMCS is never called');
    fresh();
    check($api::replyTicket(1, 1, '   ')['status'] === 'error' && $api::replyTicket(1, 99, 'Hi')['message'] === 'Ticket not found.' && !$GLOBALS['api_calls'], 'an empty message or a missing ticket is refused before WHMCS');

    echo "\n[4/6] New ticket goes through OpenTicket as the admin...\n";
    $tickets = cell('SELECT COUNT(*) FROM tbltickets');
    fresh();
    $r = $api::createTicket(1, 7, 2, 'Site down', 'Since 10:00', 'High');
    [$cmd, $params, $as] = one_call();
    check($cmd === 'OpenTicket' && $as === 'alice' && $params === ['clientid' => 7, 'deptid' => 2, 'subject' => 'Site down', 'message' => 'Since 10:00', 'priority' => 'High', 'admin' => true, 'markdown' => true], 'OpenTicket as alice with client, department, subject, message, priority, admin, Markdown');
    check($keys($r) === ['status', 'ticket_id', 'tid'] && $r['status'] === 'success' && $r['ticket_id'] === 3 && $r['tid'] === 'ABC-3' && !core_writes(), 'answer keeps status, ticket_id, tid from WHMCS; no direct table write');
    // The related service, as on WHMCS's Open New Ticket page: only the client's own.
    fresh();
    $api::createTicket(1, 7, 2, 'Site down', 'Since 10:00', 'High', 's12');
    check((one_call()[1]['serviceid'] ?? null) === 12 && !isset(one_call()[1]['domainid']), 'a service ref goes to WHMCS as serviceid');
    fresh();
    $api::createTicket(1, 7, 2, 'Domain expired', 'Renew it', 'Low', 'D5');
    check((one_call()[1]['domainid'] ?? null) === 5, 'a domain ref goes to WHMCS as domainid');
    fresh();
    $bad = $api::createTicket(1, 7, 2, 'Site down', 'Since 10:00', 'High', 'S13');
    check(($bad['error_code'] ?? '') === 'invalid' && !$GLOBALS['api_calls'], 'another client\'s service is refused before WHMCS');
    fresh();
    $api::createTicket(1, 7, 0, 'Q', 'M');
    check((one_call()[1]['deptid'] ?? null) === 1 && one_call()[1]['priority'] === 'Medium', 'no department means department 1, default priority Medium (as before)');
    $tickets = cell('SELECT COUNT(*) FROM tbltickets');
    fresh();
    $GLOBALS['api_answers']['OpenTicket'] = ['result' => 'error', 'message' => 'Invalid Department ID'];
    $r = $api::createTicket(1, 7, 9, 'Q', 'M');
    check($r['status'] === 'error' && $r['error_code'] === 'failed' && strpos($r['message'], 'Invalid Department ID') !== false, 'a refused ticket is failed with the WHMCS reason');
    check(cell('SELECT COUNT(*) FROM tbltickets') === $tickets && !core_writes(), 'and no ticket row appears (the old direct-insert fallback is gone)');
    fresh();
    check($api::createTicket(1, 99, 1, 'Q', 'M')['message'] === 'Client not found.' && $api::createTicket(1, 7, 1, '', 'M')['status'] === 'error' && !$GLOBALS['api_calls'], 'a missing client or empty subject is refused before WHMCS');

    echo "\n[5/6] Ticket update goes through UpdateTicket as the admin...\n";
    fresh();
    $r = $api::updateTicketStatus(1, 2, 'In Progress', 'High', 3, 1);
    [$cmd, $params, $as] = one_call();
    check($cmd === 'UpdateTicket' && $as === 'alice' && $params === ['ticketid' => 2, 'status' => 'In Progress', 'priority' => 'High', 'deptid' => 3, 'flag' => 1], 'UpdateTicket as alice with status, priority, department and flag');
    check($r === ['status' => 'success', 'updated' => ['status', 'urgency', 'did', 'flag']], "answer keeps status and 'updated' with the same column names");
    check(cell('SELECT status || urgency || did || flag FROM tbltickets WHERE id = 2') === 'In ProgressHigh31' && !core_writes(), 'WHMCS changed the ticket; no direct table write');
    fresh();
    $api::updateTicketStatus(1, 2, null, null, null, 0);
    check(one_call()[1] === ['ticketid' => 2, 'removeFlag' => true] && (int) cell('SELECT flag FROM tbltickets WHERE id = 2') === 0, 'flag 0 unassigns the ticket (removeFlag)');
    fresh();
    check($api::updateTicketStatus(1, 2, '', '', 0, null) === ['status' => 'success', 'updated' => []] && !$GLOBALS['api_calls'], 'nothing to change is a no-op without a WHMCS call');
    fresh();
    $GLOBALS['api_answers']['UpdateTicket'] = ['result' => 'error', 'message' => 'Invalid Ticket Priority. Valid priorities are: Low,Medium,High'];
    $r = $api::updateTicketStatus(1, 2, null, 'Critical');
    check($r['status'] === 'error' && $r['error_code'] === 'failed' && strpos($r['message'], 'Invalid Ticket Priority') !== false, 'a refused update is failed with the WHMCS reason');
    check(cell('SELECT urgency FROM tbltickets WHERE id = 2') === 'High' && !core_writes(), 'and the ticket is unchanged');

    echo "\n[6/6] Client note goes through AddClientNote as the admin...\n";
    fresh();
    $r = $api::addClientNote(1, 7, 'Prefers email.');
    [$cmd, $params, $as] = one_call();
    check($cmd === 'AddClientNote' && $as === 'alice' && $params === ['userid' => 7, 'notes' => 'Prefers email.'], 'AddClientNote as alice with client and note');
    check($keys($r) === ['admin_name', 'date', 'note_id', 'status'] && $r['note_id'] === 81 && $r['admin_name'] === 'Alice Admin' && !core_writes(), 'answer keeps status, note_id (#81 from WHMCS), admin_name, date; no direct table write');
    $count = cell('SELECT COUNT(*) FROM tblnotes');
    fresh();
    $GLOBALS['api_answers']['AddClientNote'] = ['result' => 'error', 'message' => 'Client ID Not Found'];
    $r = $api::addClientNote(1, 99, 'x');
    check($r['error_code'] === 'failed' && strpos($r['message'], 'Client ID Not Found') !== false && cell('SELECT COUNT(*) FROM tblnotes') === $count && !core_writes(), 'a refused note is failed and no note row appears');
    fresh();
    check($api::addClientNote(1, 7, ' ')['status'] === 'error' && !$GLOBALS['api_calls'], 'an empty note is refused before WHMCS');

    echo "\n[source] No method body writes a core table or calls localAPI around MobileAccess::runAs()...\n";
    foreach (['replyTicket', 'createTicket', 'updateTicketStatus', 'addClientNote'] as $method) {
        $rm = new ReflectionMethod($api, $method);
        $body = implode('', array_slice(file($rm->getFileName()), $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
        check(strpos($body, '->insert') === false && strpos($body, '->update(') === false && strpos($body, '->delete(') === false, "{$method} has no ->insert/->update/->delete");
        check(strpos($body, 'localAPI(') === false && strpos($body, 'MobileAccess::runAs(') !== false, "{$method} reaches WHMCS only through MobileAccess::runAs()");
    }

    echo "\n" . ($failures ? "FAILED: {$failures} failing, {$passes} passing\n" : "PASS: all {$passes} checks\n");
    exit($failures ? 1 : 0);
}
