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

echo "[1/2] What counts as spam...\n";
expect(ChatSpam::kind('Hello?', ['Hello?', 'hello?', 'HELLO? ']) === 'repeat', 'the same message three times in a row is a repeat');
expect(ChatSpam::kind('Hello?', ['Hello?', 'Where is my invoice?', 'Hello?']) === null, 'not when another message came between');
foreach (['ok', '?', 'hi', '👍👍👍👍👍👍', 'मेरा डोमेन काम नहीं कर रहा', 'Order ABC12345XYZ', 'rhythm strengths', 'Is the flame retardant certified?', 'kya hal hai bhai, server down hai?'] as $ok) {
    expect(ChatSpam::kind($ok) === null, "a real message passes: {$ok}");
}
expect(ChatSpam::kind('asdfghjkl') === 'nonsense', 'keyboard mashing is nonsense');
expect(ChatSpam::kind('!!!!!!!!') === 'nonsense' && ChatSpam::kind('aaaaaaa') === 'nonsense', 'symbols only or one key held down is nonsense');
expect(ChatSpam::kind('you fucking idiot') === 'abuse' && ChatSpam::kind('tu chutiya hai') === 'abuse', 'insults in English and Hinglish are abuse');

echo "\n[2/2] Warnings, mute and pause...\n";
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

echo "\nPASS: chat spam\n";
