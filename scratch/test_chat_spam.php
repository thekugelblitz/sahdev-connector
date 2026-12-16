<?php
/**
 * Offline checks for 6.10.12 ChatSpam: nonsense, repeats and abuse get a warning (no AI call), a chat is muted at
 * three strikes and paused at five, an IP only at fifteen; real questions in any language pass.
 *
 *   php scratch/test_chat_spam.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

putenv('SAHDEV_COPILOT_DATABASE_SKIP_SEED=1');
define('WHMCS', true);
require __DIR__ . '/copilot_database_fixture.php';
require_once __DIR__ . '/../lib/ChatService.php';
require_once __DIR__ . '/../lib/ChatSpam.php';

use SahdevCloud\Lib\ChatSpam;

function expect($cond, $msg) { if (!$cond) { fwrite(STDERR, 'FAIL: ' . $msg . "\n"); exit(1); } echo "  [PASS] {$msg}\n"; }

echo "[1/4] What counts as spam...\n";
expect(ChatSpam::kind('Hello?', ['Hello?', 'hello?', 'HELLO? ']) === 'repeat', 'the same message three times in a row is a repeat');
expect(ChatSpam::kind('Hello?', ['Hello?', 'Where is my invoice?', 'Hello?']) === null, 'not when another message came between');
foreach (['ok', '?', 'hi', '👍👍👍👍👍👍', 'मेरा डोमेन काम नहीं कर रहा', 'Order ABC12345XYZ', 'rhythm strengths', 'Is the flame retardant certified?', 'kya hal hai bhai, server down hai?'] as $ok) {
    expect(ChatSpam::kind($ok) === null, "a real message passes: {$ok}");
}
expect(ChatSpam::kind('asdfghjkl') === 'nonsense', 'keyboard mashing is nonsense');
expect(ChatSpam::kind('!!!!!!!!') === 'nonsense' && ChatSpam::kind('aaaaaaa') === 'nonsense', 'symbols only or one key held down is nonsense');
expect(ChatSpam::kind('you fucking idiot') === 'abuse' && ChatSpam::kind('tu chutiya hai') === 'abuse', 'insults in English and Hinglish are abuse');

echo "\n[2/4] Warnings, mute and pause...\n";
copilotDdl('CREATE TABLE tblsahdevcli_rate_limits (id INTEGER PRIMARY KEY, rate_key TEXT, action_type TEXT, hits INTEGER DEFAULT 1, reset_at INTEGER, created_at TEXT, updated_at TEXT)');
$ip = '198.51.100.9';
expect(strpos(ChatSpam::judge(7, $ip, 'asdfghjkl', []), "couldn't understand") !== false, 'strike 1: a warning');
expect(strpos(ChatSpam::judge(7, $ip, 'you bastard', []), 'respectful') !== false, 'strike 2: a warning');
expect(ChatSpam::judge(7, $ip, 'How do I point my domain?', []) === null, 'a real question still goes to the AI');
expect(ChatSpam::judge(7, $ip, '........', []) === ChatSpam::MUTED, 'strike 3: the AI is muted in this chat');
expect(ChatSpam::judge(7, $ip, 'How do I point my domain?', []) === ChatSpam::MUTED, 'while muted, no AI answer at all');
expect(ChatSpam::judge(8, $ip, 'How do I point my domain?', []) === null, 'another chat from the same office IP is not muted');
ChatSpam::judge(7, $ip, 'zzzzzzzz', []);
expect(ChatSpam::blockedFor(7, $ip) === 0, 'four strikes: not paused yet');
expect(ChatSpam::judge(7, $ip, 'qqqqqqqq', []) === ChatSpam::BLOCKED && ChatSpam::blockedFor(7, $ip) > 6 * 3500, 'strike 5: the chat is paused for six hours');
expect(ChatSpam::blockedFor(8, $ip) === 0, 'the IP is not paused for five strikes');
for ($s = 0; $s < 10; $s++) ChatSpam::judge(100 + $s, $ip, 'xxxxxxxx', []);
expect(ChatSpam::blockedFor(8, $ip) > 0, 'fifteen strikes from one IP pause it for an hour');

echo "\n[3/4] The owner's own limits (6.10.13)...\n";
copilotDdl('CREATE TABLE IF NOT EXISTS tblsahdevcli_settings (id INTEGER PRIMARY KEY)');
foreach (['client_chat_spam_guard INTEGER', 'client_chat_spam_mute_at INTEGER', 'client_chat_spam_words TEXT', 'client_chat_rate_ip_minute INTEGER', 'client_chat_spam_block_minutes INTEGER'] as $col) {
    copilotDdl("ALTER TABLE tblsahdevcli_settings ADD COLUMN {$col}");
}
$db = \WHMCS\Database\Capsule::table('tblsahdevcli_settings');
$db->delete();
\WHMCS\Database\Capsule::table('tblsahdevcli_settings')->insert(['id' => 1, 'client_chat_spam_guard' => 1, 'client_chat_spam_mute_at' => 1,
    'client_chat_spam_words' => "Potato Head\r\n  \nturnip", 'client_chat_rate_ip_minute' => 5000, 'client_chat_spam_block_minutes' => 0]);
ChatSpam::forget();
$r = ChatSpam::rules();
expect($r['mute_at'] === 1 && $r['words'] === ['potato head', 'turnip'], 'the saved numbers and extra words are used');
expect($r['ip_minute'] === 600 && $r['block_minutes'] === 1 && $r['visitor_minute'] === 20, 'numbers stay within 1 and the ceiling; missing ones use the default');
$ip2 = '198.51.100.77';
expect(ChatSpam::judge(300, $ip2, 'you potato head!', []) === ChatSpam::MUTED, "the owner's word is abuse, and one strike mutes");
\WHMCS\Database\Capsule::table('tblsahdevcli_settings')->update(['client_chat_spam_guard' => 0]);
ChatSpam::forget();
expect(ChatSpam::judge(301, $ip2, 'asdfghjkl', []) === null && ChatSpam::blockedFor(7, $ip) === 0, 'with the spam guard off nothing is flagged or paused');

echo "\n[4/4] Staff ban or suspend a visitor (6.10.14)...\n";
$vt = str_repeat('v', 32);
expect(ChatSpam::bannedFor('203.0.113.5', $vt, 0) === null, 'nobody is banned at first');
expect(count(ChatSpam::ban('203.0.113.5', $vt, 42, 2)) === 3, 'a suspension covers the browser, the IP and the client account');
$b = ChatSpam::bannedFor('198.51.100.200', $vt, 0);
expect($b !== null && $b[1] === ChatSpam::SUSPENDED && $b[0] > 7000 && $b[0] <= 7200, 'the same browser from another IP is suspended for two hours');
expect(ChatSpam::bannedFor('203.0.113.5', 'other-browser', 0) !== null, 'another browser on the same IP is stopped too');
expect(ChatSpam::bannedFor('192.0.2.1', 'other-browser', 42) !== null, 'the signed-in client is stopped anywhere');
expect(ChatSpam::banOf('203.0.113.5', $vt, 42)['until'] > time(), 'staff see when the suspension ends');
ChatSpam::ban('203.0.113.5', $vt, 42, 0);
$b = ChatSpam::bannedFor('203.0.113.5', '', 0);
expect($b !== null && $b[1] === ChatSpam::BANNED && ChatSpam::banOf('', $vt, 0) === ['until' => null], 'a ban for good has no end');
ChatSpam::unban('203.0.113.5', $vt, 42);
expect(ChatSpam::bannedFor('203.0.113.5', $vt, 42) === null, 'lifting the ban lets the visitor chat again');
expect(ChatSpam::ban('', '', 0, 1) === [], 'a chat with nothing to recognise the visitor by bans nobody');

echo "\nPASS: chat spam\n";
