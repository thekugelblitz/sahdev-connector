<?php
/**
 * Offline regression: the staff app's offline mode on the connector side.
 *  - mobile_tickets with updated_since lists only tickets changed since then, keeps the counts whole,
 *    and answers server_time for the next sync.
 *  - mobile_ticket_reply with based_on_reply_id (a reply queued offline): the owner's conflict rule.
 *    A newer reply, another admin's newer note, a closed or a merged ticket turns the text into a
 *    private note ("Written offline, not sent because ..."), never a customer reply. A retry of text
 *    already saved is not saved twice. Without based_on_reply_id nothing changes.
 * Real SQL on in-memory SQLite through illuminate/database (as test_mobile_ticket_list.php); localAPI
 * plays WHMCS's AddTicketReply and AddTicketNote and stores the text HTML-escaped, as WHMCS does.
 *
 *   php scratch/test_mobile_offline_queue.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static function warning(...$a) {}
        public static function debug(...$a) {}
        public static function error(...$a) {}
        public static function log(...$a) {}
    }
    class SchemaManager {}
    class ChatService
    {
        public static function cleanInputText(string $text): string
        {
            return trim(html_entity_decode(stripslashes($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
    }
    class PermissionService
    {
        const PERM_CLIENT_CHAT_MANAGE = 'client_chat_manage';
        const PERM_TICKET_AI = 'ticket_ai';
        const PERM_SERVER_ACCESS = 'server_access';
        const PERM_OPS_EXECUTE = 'ops_execute';
        const PERM_COPILOT_USE = 'copilot_use';
        const PERM_METRICS_VIEW = 'metrics_view';
        const PERM_OPS_ROLLBACK = 'ops_rollback';
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        public static function hasPermission(int $adminId, string $perm): bool { return false; }
    }
}

namespace {
    define('WHMCS', true);
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || !extension_loaded('pdo_sqlite')) { echo "SKIP: no illuminate/database at {$vendor}, or no pdo_sqlite\n"; exit(0); }
    require $vendor;
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });
    Carbon\Carbon::setTestNow('2026-12-10 12:00:00');

    // WHMCS's AddTicketReply / AddTicketNote as the paired admin; every call is recorded.
    $GLOBALS['calls'] = [];
    function localAPI($command, $params = [], $admin = '')
    {
        $GLOBALS['calls'][] = $command;
        $row = WHMCS\Database\Capsule::table('tbladmins')->where('username', $admin)->first();
        $name = trim($row->firstname . ' ' . $row->lastname);
        $now = Carbon\Carbon::now()->format('Y-m-d H:i:s');
        if ($command === 'AddTicketReply') {
            WHMCS\Database\Capsule::table('tblticketreplies')->insert(['tid' => $params['ticketid'], 'admin' => $params['adminusername'], 'message' => htmlspecialchars($params['message'], ENT_QUOTES), 'date' => $now]);
            WHMCS\Database\Capsule::table('tbltickets')->where('id', $params['ticketid'])->update(['status' => $params['status'], 'lastreply' => $now]);
            return ['result' => 'success'];
        }
        if ($command === 'AddTicketNote') {
            WHMCS\Database\Capsule::table('tblticketnotes')->insert(['ticketid' => $params['ticketid'], 'admin' => $name, 'message' => htmlspecialchars($params['message'], ENT_QUOTES), 'date' => $now]);
            return ['result' => 'success'];
        }
        return ['result' => 'error', 'message' => "unexpected {$command}"];
    }

    $root = dirname(__DIR__);
    foreach (['MobileAccess', 'MobileApiService'] as $file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use SahdevCloud\Lib\MobileApiService as Api;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function ids(array $r): array { return array_map(function ($t) { return $t['id']; }, $r['tickets']); }
    function calls(callable $fn): array { $GLOBALS['calls'] = []; $r = $fn(); return [$r, $GLOBALS['calls']]; }
    function lastNote(int $ticketId): string { return html_entity_decode((string) Capsule::table('tblticketnotes')->where('ticketid', $ticketId)->orderBy('id', 'desc')->value('message'), ENT_QUOTES); }
    function replyCount(int $ticketId): int { return Capsule::table('tblticketreplies')->where('tid', $ticketId)->count(); }

    $s = Capsule::schema();
    $s->create('tblticketstatuses', function ($t) { $t->increments('id'); $t->string('title'); $t->string('color'); $t->integer('sortorder'); $t->integer('showactive'); $t->integer('showawaiting'); });
    $s->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblclients', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname'); });
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username'); $t->string('firstname')->default(''); $t->string('lastname')->default(''); $t->integer('disabled')->default(0); $t->string('supportdepts')->default(''); });
    $s->create('tbltickets', function ($t) {
        $t->increments('id'); $t->string('tid'); $t->integer('did'); $t->integer('userid')->default(0); $t->string('name')->default(''); $t->string('email')->default('');
        $t->string('title'); $t->string('status'); $t->string('urgency')->default('Medium'); $t->integer('flag')->default(0);
        $t->dateTime('date'); $t->dateTime('lastreply')->nullable(); $t->integer('merged_ticket_id')->default(0);
    });
    $s->create('tblticketreplies', function ($t) { $t->increments('id'); $t->integer('tid'); $t->string('name')->default(''); $t->string('admin')->default(''); $t->text('message'); $t->dateTime('date'); });
    $s->create('tblticketnotes', function ($t) { $t->increments('id'); $t->integer('ticketid'); $t->string('admin')->default(''); $t->text('message'); $t->dateTime('date'); });

    Capsule::table('tblticketstatuses')->insert([
        ['id' => 1, 'title' => 'Open', 'color' => '#779500', 'sortorder' => 1, 'showactive' => 1, 'showawaiting' => 1],
        ['id' => 2, 'title' => 'Answered', 'color' => '#000000', 'sortorder' => 2, 'showactive' => 1, 'showawaiting' => 0],
        ['id' => 3, 'title' => 'Customer-Reply', 'color' => '#ff0000', 'sortorder' => 3, 'showactive' => 1, 'showawaiting' => 1],
        ['id' => 4, 'title' => 'Closed', 'color' => '#888888', 'sortorder' => 4, 'showactive' => 0, 'showawaiting' => 0],
    ]);
    Capsule::table('tblticketdepartments')->insert([['id' => 1, 'name' => 'Technical']]);
    Capsule::table('tblclients')->insert([['id' => 1, 'firstname' => 'Ann', 'lastname' => 'Lee']]);
    Capsule::table('tbladmins')->insert([
        ['id' => 2, 'username' => 'dave', 'firstname' => 'Dave', 'lastname' => 'Ng', 'supportdepts' => '1'],
        ['id' => 3, 'username' => 'erin', 'firstname' => 'Erin', 'lastname' => 'Fox', 'supportdepts' => '1'],
    ]);
    $t = function ($id, $status, $lastreply, $extra = []) {
        return array_merge([
            'id' => $id, 'tid' => 'TCK-' . $id, 'did' => 1, 'userid' => 1, 'title' => "Ticket {$id}", 'status' => $status,
            'date' => '2026-12-01 09:00:00', 'lastreply' => $lastreply, 'merged_ticket_id' => 0,
        ], $extra);
    };
    Capsule::table('tbltickets')->insert([
        $t(1, 'Customer-Reply', '2026-12-09 10:00:00'),
        $t(2, 'Open', '2026-12-08 10:00:00'),
        $t(3, 'Closed', '2026-12-09 11:00:00'),
        $t(4, 'Open', '2026-12-05 10:00:00'),
        $t(5, 'Open', '2026-12-09 09:00:00', ['merged_ticket_id' => 4]),
        $t(6, 'Customer-Reply', '2026-12-09 12:00:00'),
    ]);
    // Ticket 1: the client wrote (reply 1) and the phone saw it. Ticket 6: the phone saw reply 2, then the client wrote again (reply 3).
    Capsule::table('tblticketreplies')->insert([
        ['id' => 1, 'tid' => 1, 'name' => 'Ann Lee', 'admin' => '', 'message' => 'Mail is down', 'date' => '2026-12-09 10:00:00'],
        ['id' => 2, 'tid' => 6, 'name' => 'Ann Lee', 'admin' => '', 'message' => 'Site is slow', 'date' => '2026-12-09 08:00:00'],
        ['id' => 3, 'tid' => 6, 'name' => 'Ann Lee', 'admin' => '', 'message' => 'Fixed it myself, thanks', 'date' => '2026-12-09 12:00:00'],
    ]);

    echo "[1/6] mobile_tickets with updated_since...\n";
    $all = Api::getTickets(2, 'all', '', 1, 25, 'lastreply_desc');
    check(ids($all) === [6, 3, 1, 2, 4], 'without updated_since: every ticket (merged left out), as before');
    check(($all['server_time'] ?? '') === '2026-12-10 12:00:00', 'the answer carries server_time for the next sync');
    $since = Api::getTickets(2, 'all', '', 1, 25, 'lastreply_desc', '2026-12-09 10:00:00');
    check(ids($since) === [6, 3, 1], 'updated_since 2026-12-09 10:00: only tickets with a reply at or after it');
    check($since['total'] === 3 && $since['counts']['total'] === 5, 'total counts the changed tickets; the view counts stay whole');
    check(ids(Api::getTickets(2, 'all', '', 1, 25, 'lastreply_desc', 'not a date')) === [6, 3, 1, 2, 4], 'an unreadable updated_since is ignored');

    echo "\n[2/6] A queued reply with nothing newer goes to the client...\n";
    [$r, $c] = calls(function () { return Api::replyTicket(2, 1, 'Restarted Exim, try now & tell me "if" it works', false, 'Answered', 1); });
    check($r['status'] === 'success' && $c === ['AddTicketReply'], 'AddTicketReply ran, no note');
    check(empty($r['saved_as_note']) && empty($r['already_sent']), 'the answer does not say saved_as_note');
    $sentId = $r['message_id'];

    echo "\n[3/6] The same text again (its first answer was lost) is not sent twice...\n";
    [$r, $c] = calls(function () { return Api::replyTicket(2, 1, 'Restarted Exim, try now & tell me "if" it works', false, 'Answered', 1); });
    check($c === [] && !empty($r['already_sent']) && $r['message_id'] === $sentId, 'no WHMCS call; already_sent with the first reply\'s id');
    check(replyCount(1) === 2, 'ticket 1 still has two replies');

    echo "\n[4/6] A newer reply: the queued text becomes a private note...\n";
    [$r, $c] = calls(function () { return Api::replyTicket(2, 6, 'Clearing the cache now', false, 'Answered', 2); });
    check($c === ['AddTicketNote'] && replyCount(6) === 2, 'AddTicketNote only; the client gets no reply');
    check(!empty($r['saved_as_note']) && ($r['reason'] ?? '') === 'newer_reply' && $r['is_note'] === true, 'saved_as_note, reason newer_reply');
    check(strpos(lastNote(6), "Written offline, not sent because a newer reply arrived.\n\nClearing the cache now") === 0, 'the note starts with the owner\'s sentence, then the text');
    [$r, $c] = calls(function () { return Api::replyTicket(2, 6, 'Clearing the cache now', false, 'Answered', 2); });
    check($c === [] && !empty($r['already_sent']) && !empty($r['saved_as_note']), 'retried: no second note, still reported as a note');
    Capsule::table('tblticketnotes')->insert(['ticketid' => 2, 'admin' => 'Erin Fox', 'message' => 'Called the client', 'date' => '2026-12-09 13:00:00']);
    [$r, $c] = calls(function () { return Api::replyTicket(2, 2, 'On it', false, 'Answered', 0); });
    check($c === ['AddTicketNote'] && ($r['reason'] ?? '') === 'newer_reply', 'another admin\'s newer note also counts (based on the opening message, 0)');

    echo "\n[5/6] Closed and merged tickets get a note, never a reply...\n";
    [$r, $c] = calls(function () { return Api::replyTicket(2, 3, 'Following up', false, 'Answered', 0); });
    check($c === ['AddTicketNote'] && ($r['reason'] ?? '') === 'closed', 'closed: AddTicketNote, reason closed');
    check(Capsule::table('tbltickets')->where('id', 3)->value('status') === 'Closed', 'the closed ticket stays closed');
    check(strpos(lastNote(3), 'Written offline, not sent because the ticket was closed.') === 0, 'the note says why');
    [$r, $c] = calls(function () { return Api::replyTicket(2, 5, 'Any update?', false, 'Answered', 0); });
    check($c === ['AddTicketNote'] && ($r['reason'] ?? '') === 'merged' && ($r['ticket_id'] ?? 0) === 4, 'merged: the note goes on the ticket it was merged into (#4)');
    check(strpos(lastNote(4), 'Written offline, not sent because the ticket was merged into #TCK-4.') === 0, 'the note names that ticket');

    echo "\n[6/6] The staff member's own queued note does not block their queued reply; no based_on_reply_id: as before...\n";
    Capsule::table('tbltickets')->insert($t(7, 'Open', '2026-12-09 09:00:00'));
    [$r, $c] = calls(function () { return Api::replyTicket(2, 7, 'Checked the logs', true, null, 0); });
    check($c === ['AddTicketNote'] && empty($r['saved_as_note']), 'a queued note is a note, not a conflict');
    [$r, $c] = calls(function () { return Api::replyTicket(2, 7, 'All fixed', false, 'Answered', 0); });
    check($c === ['AddTicketReply'], 'the reply queued after it goes to the client');
    [$r, $c] = calls(function () { return Api::replyTicket(2, 6, 'Typed online', false, 'Answered'); });
    check($c === ['AddTicketReply'] && empty($r['saved_as_note']), 'no based_on_reply_id: a normal reply, even with newer replies');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
