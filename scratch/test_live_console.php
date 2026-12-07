<?php
/**
 * Offline checks for the staff live console backend: the batched poll on real SQLite, the staff-only
 * message edits, and the CSRF and permission gates of the console AJAX actions.
 *
 *   php scratch/test_live_console.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

if (($argv[1] ?? '') === 'ajax') {
    // A fresh process: ajax.php exits after its JSON response.
    require __DIR__ . '/copilot_fixture.php';
    $_SERVER['REQUEST_METHOD'] = $argv[5] ?? 'POST';
    $_POST = ['action' => $argv[2], 'session_uuid' => 'nope', 'message' => 'x'] + ($argv[3] === 'token' ? ['token' => 'fixture-csrf'] : []);
    if ($argv[4] === 'forbidden') {
        $_SESSION['adminid'] = 2;
        \WHMCS\Database\Capsule::$rows['tblsahdevcli_role_permissions'] = [['id' => 1, 'role_id' => 2, 'permissions_json' => json_encode(['client_chat_manage' => false])]];
    }
    $_REQUEST = $_POST;
    require dirname(__DIR__) . '/ajax.php';
    exit;
}

putenv('SAHDEV_COPILOT_DATABASE_SKIP_SEED=1');
define('WHMCS', true);
require __DIR__ . '/copilot_database_fixture.php';

use SahdevCloud\Lib\ChatService;
use WHMCS\Database\Capsule as DB;

function expect($cond, $msg) { if (!$cond) { fwrite(STDERR, 'FAIL: ' . $msg . "\n"); exit(1); } }

copilotDdl('CREATE TABLE tblsahdevcli_settings (id INTEGER PRIMARY KEY, client_chat_sound_type TEXT, client_chat_sound_admin_alert INTEGER, client_chat_alert_duration INTEGER)');
copilotDdl('CREATE TABLE tbladmins (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT)');
copilotDdl('CREATE TABLE tblclients (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, email TEXT)');
copilotDdl('CREATE TABLE tblsahdevcli_chat_sessions (id INTEGER PRIMARY KEY, session_uuid TEXT, session_type TEXT, client_id INTEGER, title TEXT, status TEXT, summon_status TEXT, summoned_at TEXT, assigned_admin_id INTEGER, active_admin_ids TEXT, typing_preview TEXT, typing_at TEXT, source_domain TEXT, source_page TEXT, takeover_timeout_mins INTEGER, metadata_json TEXT, last_message_at TEXT, last_staff_message_at TEXT, new_visitor_alerted INTEGER, created_at TEXT, updated_at TEXT)');
copilotDdl('CREATE TABLE tblsahdevcli_chat_messages (id INTEGER PRIMARY KEY, session_id INTEGER, sender_type TEXT, sender_id INTEGER, sender_name TEXT, message_text TEXT, is_edited INTEGER DEFAULT 0, edited_at TEXT, is_deleted INTEGER DEFAULT 0, deleted_at TEXT, is_silent INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT)');
DB::table('tblsahdevcli_settings')->insert(['id' => 1, 'client_chat_sound_type' => 'bell', 'client_chat_sound_admin_alert' => 1, 'client_chat_alert_duration' => 20]);
DB::table('tbladmins')->insert(['id' => 1, 'firstname' => 'Asha', 'lastname' => 'Rao']);
DB::table('tblclients')->insert(['id' => 12, 'firstname' => 'Dana', 'lastname' => 'Lee', 'email' => 'dana@example.test']);
$at = '2026-11-02 11:59:00';
foreach ([[1, 'chat_a', 12, ''], [2, 'chat_b', 0, '{"name":"Guest G","email":"g@example.test"}'], [3, 'chat_c', 0, '']] as $s) {
    DB::table('tblsahdevcli_chat_sessions')->insert(['id' => $s[0], 'session_uuid' => $s[1], 'session_type' => 'client_livechat', 'client_id' => $s[2], 'status' => 'active', 'summon_status' => 'none', 'assigned_admin_id' => 0, 'metadata_json' => $s[3], 'last_message_at' => $at, 'new_visitor_alerted' => 1, 'created_at' => $at, 'updated_at' => $at]);
}
foreach ([[1, 1, 'user', 'first'], [2, 1, 'staff', 'hello'], [3, 2, 'user', 'help <b>me</b>'], [4, 1, 'user', 'last of a']] as $m) {
    DB::table('tblsahdevcli_chat_messages')->insert(['id' => $m[0], 'session_id' => $m[1], 'sender_type' => $m[2], 'message_text' => $m[3], 'created_at' => $at]);
}

// The batched list matches each chat with its own client and last message.
$d = ChatService::consolePoll(1, 'all', '', '', 0);
$by = [];
foreach ($d['sessions'] as $s) $by[$s['uuid']] = $s;
expect(count($by) === 3, 'three chats');
expect($by['chat_a']['client_name'] === 'Dana Lee' && $by['chat_a']['last_message'] === 'last of a' && $by['chat_a']['last_sender_type'] === 'user', 'client chat row');
expect($by['chat_b']['client_name'] === 'Guest G' && $by['chat_b']['last_message'] === 'help me', 'guest chat row');
expect($by['chat_c']['client_name'] === 'Guest Visitor' && $by['chat_c']['last_message'] === '', 'chat without messages');

// Thread-only poll: no list, new messages, and older ones changed since.
$d = ChatService::consolePoll(1, 'all', '', 'chat_a', 0, '', false);
expect($d['sessions'] === null && count($d['messages']) === 3, 'thread-only poll');
$since = $d['server_time'];
expect(ChatService::consolePoll(1, 'all', '', 'chat_a', 4, $since, false)['messages'] === [], 'nothing new');

// Only staff messages can be changed.
expect(ChatService::editStaffMessage(1, 1, 'forged')['success'] === false && DB::table('tblsahdevcli_chat_messages')->where('id', 1)->value('message_text') === 'first', 'visitor message not edited');
expect(ChatService::deleteStaffMessage(1, 1)['success'] === false && ChatService::deleteStaffMessage(99, 1)['success'] === false, 'visitor or unknown message not deleted');
expect(ChatService::editStaffMessage(2, 1, 'hello again')['success'] === true, 'staff message edited');
$m = ChatService::consolePoll(1, 'all', '', 'chat_a', 4, $since, false)['messages'];
expect(count($m) === 1 && $m[0]['id'] === 2 && $m[0]['text'] === 'hello again' && $m[0]['is_edited'], 'an edit reaches open consoles');

// Console actions need the CSRF token and the live chat permission.
$ajax = function (string $action, string $token, string $who, string $method = 'POST') {
    return (array) json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " ajax {$action} {$token} {$who} {$method}"), true);
};
foreach (['send', 'takeover', 'release', 'convert_ticket', 'link_email', 'edit_msg', 'canned_delete'] as $a) {
    $r = $ajax('admin_live_console_' . $a, 'none', 'allowed');
    expect(strpos($r['message'] ?? '', 'Invalid CSRF token') === 0, "{$a} without a token: " . json_encode($r));
    $r = $ajax('admin_live_console_' . $a, 'token', 'forbidden');
    expect(strpos($r['message'] ?? '', 'Access Denied') === 0, "{$a} without permission: " . json_encode($r));
}
$r = $ajax('admin_live_console_poll', 'none', 'forbidden', 'GET');
expect(strpos($r['message'] ?? '', 'Access Denied') === 0, 'poll without permission: ' . json_encode($r));
$r = $ajax('admin_live_console_send', 'token', 'allowed');
expect(($r['error'] ?? '') === 'Session not found.', 'a valid send reaches ChatService: ' . json_encode($r));
$r = $ajax('client_chat_link_email', 'token', 'allowed');
expect(($r['message'] ?? '') === 'Unsupported action.', 'the public link action is gone: ' . json_encode($r));

// Alert ids (6.9.19): the browser alerts once per summon and per message, and every admin sees new visitors.
$now = \Carbon\Carbon::now()->format('Y-m-d H:i:s');
DB::table('tblsahdevcli_chat_sessions')->where('id', 2)->update(['summon_status' => 'requested', 'summoned_at' => '2026-11-02 11:58:00']);
DB::table('tblsahdevcli_chat_sessions')->insert(['id' => 4, 'session_uuid' => 'chat_d', 'session_type' => 'client_livechat', 'client_id' => 0, 'status' => 'taken_over', 'summon_status' => 'none', 'assigned_admin_id' => 1, 'metadata_json' => '', 'last_message_at' => $now, 'new_visitor_alerted' => 1, 'created_at' => $now, 'updated_at' => $now]);
DB::table('tblsahdevcli_chat_sessions')->insert(['id' => 5, 'session_uuid' => 'chat_e', 'session_type' => 'client_livechat', 'client_id' => 0, 'status' => 'active', 'summon_status' => 'none', 'assigned_admin_id' => 0, 'metadata_json' => '{"name":"Eve"}', 'last_message_at' => $now, 'new_visitor_alerted' => 0, 'created_at' => $now, 'updated_at' => $now]);
DB::table('tblsahdevcli_chat_messages')->insert(['id' => 5, 'session_id' => 4, 'sender_type' => 'user', 'message_text' => 'still there?', 'created_at' => $now]);
$rows = [];
foreach (ChatService::consolePoll(1, 'all', '', '', 0)['sessions'] as $s) $rows[$s['uuid']] = $s;
$summonTs = strtotime('2026-11-02 11:58:00');
expect($rows['chat_a']['last_message_id'] === 4 && $rows['chat_c']['last_message_id'] === 0, 'console rows carry the last message id');
expect($rows['chat_b']['summoned_ts'] === $summonTs && $rows['chat_a']['summoned_ts'] === 0, 'console rows carry the summon time');
$hb = ChatService::adminHeartbeat(1);
expect($hb['success'] === true, 'heartbeat answers: ' . json_encode($hb));
expect(count($hb['summons']) === 1 && $hb['summons'][0]['session_uuid'] === 'chat_b' && $hb['summons'][0]['summoned_ts'] === $summonTs, 'a summon carries its time');
expect(count($hb['new_messages']) === 1 && $hb['new_messages'][0]['id'] === 5 && $hb['new_messages'][0]['session_uuid'] === 'chat_d', 'a new message carries its id');
expect(array_column($hb['recent_visitors'], 'session_uuid') === ['chat_e', 'chat_c', 'chat_b', 'chat_a'], 'recent open chats, acknowledged or not: ' . json_encode($hb['recent_visitors']));
expect(array_column($hb['new_visitors'], 'session_uuid') === ['chat_e'], 'new_visitors keeps the unacknowledged ones for the Cloud console');
DB::table('tblsahdevcli_chat_sessions')->where('id', 5)->update(['new_visitor_alerted' => 1]);
$hb = ChatService::adminHeartbeat(1);
expect(in_array('chat_e', array_column($hb['recent_visitors'], 'session_uuid'), true) && $hb['new_visitors'] === [], 'one acknowledgement no longer hides the visitor from other admins');

echo "PASS: live console (batched poll, edit refresh, staff-only edits, CSRF and permission gates, alert ids)\n";
