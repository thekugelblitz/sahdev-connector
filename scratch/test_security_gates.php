<?php
/**
 * Offline checks for the 6.8.9 request gates:
 *  - staff app actions need the app's token, not the WHMCS login cookie (a link or a form elsewhere
 *    could otherwise act as a logged-in admin);
 *  - the alert toasts' admin POSTs need the CSRF token, and admin_save_firebase_config is gone;
 *  - only the chat widget's actions answer another site (CORS);
 *  - the visitor IP behind Cloudflare, and chat limits that a new visitor_token per message cannot skip;
 *  - the staff app's password sign-in: a guess limit, and no way past WHMCS two-factor sign-in.
 *
 *   php scratch/test_security_gates.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

if (($argv[1] ?? '') === 'ajax') {
    // A fresh process: ajax.php exits after its JSON response. Logged in as admin 1 by session only.
    // Fixture rows are partial, so a handler may warn; the JSON answer is what is checked.
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    require __DIR__ . '/copilot_fixture.php';
    $_SERVER['REQUEST_METHOD'] = $argv[4];
    $_POST = ['action' => $argv[2], 'session_uuid' => 'nope', 'invoice_id' => '7', 'ticket_id' => '3', 'message' => 'x']
        + ($argv[3] === 'token' ? ['token' => 'fixture-csrf'] : []);
    $_REQUEST = $_POST;
    require dirname(__DIR__) . '/ajax.php';
    exit;
}

putenv('SAHDEV_COPILOT_DATABASE_SKIP_SEED=1');
define('WHMCS', true);
require __DIR__ . '/copilot_database_fixture.php';
require_once __DIR__ . '/../lib/MobileAccess.php';
require_once __DIR__ . '/../lib/MobileApiService.php';

use SahdevCloud\Lib\ChatService;
use SahdevCloud\Lib\MobileAccess;
use SahdevCloud\Lib\MobileApiService;
use WHMCS\Database\Capsule as DB;

function expect($cond, $msg) { if (!$cond) { fwrite(STDERR, 'FAIL: ' . $msg . "\n"); exit(1); } echo "  [PASS] {$msg}\n"; }
function ajax(string $action, string $token, string $method): array
{
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " ajax {$action} {$token} {$method}");
    return (array) json_decode($out, true);
}

echo "[1/5] Staff app actions need the app's token...\n";
expect(MobileAccess::tokenDenial('mobile_invoice_mark_paid', true) === null, 'with the token, the permission check decides');
foreach (['mobile_login', 'mobile_qr_verify', 'mobile_apk_download', 'mobile_qr_generate', 'mobile_qr_status'] as $a) {
    expect(MobileAccess::tokenDenial($a, false) === null, "{$a} runs without the token");
}
$r = ajax('mobile_ticket_reply', 'none', 'GET');
expect(($r['error_code'] ?? '') === 'token_required', 'a link (GET, login cookie only) cannot reply to a ticket');
$r = ajax('mobile_invoice_mark_paid', 'token', 'POST');
expect(($r['error_code'] ?? '') === 'token_required', 'a form post with the login cookie and even the CSRF token cannot mark an invoice paid');
$r = ajax('mobile_qr_generate', 'none', 'POST');
expect(($r['error_code'] ?? '') !== 'token_required', 'the WHMCS mobile app page can still start QR pairing');

echo "\n[2/5] Admin POSTs need the CSRF token; the Firebase save action is gone...\n";
foreach (['admin_claim_summon', 'admin_dismiss_summon', 'admin_ack_new_visitor'] as $a) {
    $r = ajax($a, 'none', 'POST');
    expect(strpos((string) ($r['message'] ?? ''), 'Invalid CSRF token') !== false, "{$a} without the token is refused");
}
$r = ajax('admin_claim_summon', 'token', 'POST');
expect(strpos((string) ($r['message'] ?? ''), 'CSRF') === false, 'admin_claim_summon with the token passes the CSRF check');
$r = ajax('admin_save_firebase_config', 'token', 'POST');
expect(($r['message'] ?? '') === 'Unsupported action.', 'admin_save_firebase_config is no longer an action');
// Since 6.9.20 the alert toasts post through one helper in ui/live-chat-alerts.js, always with the token.
$alerts = file_get_contents(__DIR__ . '/../ui/live-chat-alerts.js');
expect(strpos($alerts, "fd.append('token', cfg.token || '');") !== false, 'the alert toasts send the token');
foreach (['admin_claim_summon', 'admin_dismiss_summon'] as $a) {
    expect(strpos($alerts, "post('{$a}'") !== false, "the alert toast posts {$a} through that helper");
}
expect(strpos(file_get_contents(__DIR__ . '/../hooks.php'), "'token' => function_exists('generate_token') ? (string) generate_token('plain') : ''") !== false, 'hooks.php hands the alerts the token');

echo "\n[3/5] Only the chat widget answers another site...\n";
expect(ChatService::corsOrigin('https://evil.example', 'admin_live_console_poll', true, '*') === '', 'an admin action never answers another site, even with "*"');
expect(ChatService::corsOrigin('https://evil.example', 'mobile_tickets', true, '') === '', 'a staff app action never answers another site');
expect(ChatService::corsOrigin('https://shop.example', 'client_chat_message', true, '*') === 'https://shop.example', 'the widget answers any site with "*" (as before)');
expect(ChatService::corsOrigin('https://shop.example', 'client_chat_message', false, '*') === '', 'no site when the external widget is off');
expect(ChatService::corsOrigin('https://evil.example', 'client_chat_poll', true, 'https://shop.example, *.brand.example') === '', 'an unlisted site is refused');
expect(ChatService::corsOrigin('https://help.brand.example', 'client_chat_poll', true, 'https://shop.example, *.brand.example') === 'https://help.brand.example', 'a listed pattern is allowed');
// 6.9.5: who may act as the logged-in WHMCS client (the credentialed CORS answer reaches the page).
expect(ChatService::originMayIdentify('', '*', 'billing.brand.example'), 'no Origin (WHMCS itself): the client is known');
expect(ChatService::originMayIdentify('https://billing.brand.example', '*', 'billing.brand.example'), 'the WHMCS host itself: the client is known');
expect(!ChatService::originMayIdentify('https://user1.brand.example', '*', 'billing.brand.example'), 'a site allowed only by "*" chats as a guest');
expect(!ChatService::originMayIdentify('https://user1.brand.example', '', 'billing.brand.example'), 'a site allowed only by an empty list chats as a guest');
expect(ChatService::originMayIdentify('https://www.brand.example', 'https://www.brand.example', 'billing.brand.example'), 'a site listed by name: the client is known');
expect(ChatService::originMayIdentify('https://help.brand.example', '*, *.brand.example', 'billing.brand.example'), 'a listed pattern next to "*": the client is known');
expect(!ChatService::originMayIdentify('https://evil.example', '*, *.brand.example', 'billing.brand.example'), 'an unlisted site next to "*": a guest');

echo "\n[4/5] Visitor IP and chat limits...\n";
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.1';
expect(ChatService::clientIp() === '203.0.113.9', 'CF-Connecting-IP sent straight to the server is ignored');
$_SERVER['REMOTE_ADDR'] = '162.158.40.7';
expect(ChatService::clientIp() === '198.51.100.1', 'behind Cloudflare (IPv4 edge), the visitor IP is used');
$_SERVER['REMOTE_ADDR'] = '2a06:98c7::1';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '2001:db8::5';
expect(ChatService::clientIp() === '2001:db8::5', 'behind Cloudflare (IPv6 edge in a /29), the visitor IP is used');
$_SERVER['HTTP_CF_CONNECTING_IP'] = 'not-an-ip';
expect(ChatService::clientIp() === '2a06:98c7::1', 'a malformed CF-Connecting-IP is ignored');
$_SERVER['REMOTE_ADDR'] = '2a06:98d0::1';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '2001:db8::5';
expect(ChatService::clientIp() === '2a06:98d0::1', 'an address just outside a Cloudflare range is not trusted');

copilotDdl('CREATE TABLE tblsahdevcli_rate_limits (id INTEGER PRIMARY KEY, rate_key TEXT, action_type TEXT, hits INTEGER DEFAULT 1, reset_at INTEGER, created_at TEXT, updated_at TEXT)');
copilotDdl('CREATE TABLE tblsahdevcli_settings (id INTEGER PRIMARY KEY, client_chat_guest_limit_count INTEGER)');
DB::table('tblsahdevcli_settings')->insert(['id' => 1, 'client_chat_guest_limit_count' => 2]);
$sent = 0;
for ($i = 0; $i < 150 && ChatService::messageLimit('198.51.100.2', 'visitor-' . $i, 12) === null; $i++) $sent++;
expect($sent === 120, "a new visitor_token per message stops at 120 a minute per IP (sent {$sent})");
$sent = 0;
for ($i = 0; $i < 60 && ChatService::messageLimit('198.51.100.3', 'guest-' . $i, null) === null; $i++) $sent++;
expect($sent === 40, "a guest stops at twenty guests' allowance a day per IP, 2 x 20 (sent {$sent})");
$r = ChatService::messageLimit('198.51.100.3', 'guest-new', null);
expect(strpos($r['message'] ?? '', "today's limit") !== false && $r['retry_after'] > 3600, 'the guest is told it is a daily limit');
expect(ChatService::messageLimit('198.51.100.4', 'someone-else', null) === null, 'another IP is not affected');

echo "\n[5/5] Staff app password sign-in...\n";
copilotDdl('CREATE TABLE tbladmins (id INTEGER PRIMARY KEY, username TEXT, password TEXT, disabled INTEGER DEFAULT 0, authmodule TEXT, firstname TEXT, lastname TEXT, email TEXT)');
copilotDdl('CREATE TABLE tblsahdevcli_mobile_tokens (id INTEGER PRIMARY KEY, admin_id INTEGER, token TEXT, token_hash TEXT, qr_pairing_code TEXT, qr_expires_at TEXT, device_name TEXT, device_id TEXT, last_ip TEXT, last_active_at TEXT, expires_at TEXT, is_revoked INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT)');
$hash = password_hash('right-pass', PASSWORD_DEFAULT);
DB::table('tbladmins')->insert(['id' => 1, 'username' => 'asha', 'password' => $hash, 'authmodule' => '', 'firstname' => 'Asha', 'lastname' => 'Rao', 'email' => 'asha@example.test']);
DB::table('tbladmins')->insert(['id' => 2, 'username' => 'ravi', 'password' => $hash, 'authmodule' => 'totp', 'firstname' => 'Ravi', 'lastname' => 'K', 'email' => 'ravi@example.test']);
$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
expect((MobileApiService::authenticate('asha', 'right-pass')['status'] ?? '') === 'success', 'an admin without two-factor signs in with the password');
$r = MobileApiService::authenticate('ravi', 'right-pass');
expect(($r['error_code'] ?? '') === 'two_factor' && empty($r['token']), 'an admin with WHMCS two-factor gets no token from the password alone');
expect(DB::table('tblsahdevcli_mobile_tokens')->where('admin_id', 2)->count() === 0, 'and no token row is stored for them');
$_SERVER['REMOTE_ADDR'] = '198.51.100.21';
$codes = [];
for ($i = 0; $i < 11; $i++) $codes[] = MobileApiService::authenticate('asha', 'wrong-' . $i)['error_code'] ?? 'wrong';
expect(count(array_keys($codes, 'wrong')) === 9 && end($codes) === 'rate_limited', 'the 11th try from one address in 15 minutes is refused (the username had one try already)');
$_SERVER['REMOTE_ADDR'] = '198.51.100.22';
expect((MobileApiService::authenticate('asha', 'right-pass')['error_code'] ?? '') === 'rate_limited', 'the guessed username is locked from other addresses too');
expect((MobileApiService::authenticate('nobody', 'x')['error_code'] ?? '') !== 'rate_limited', 'other usernames from a fresh address still get through');

echo "\nPASS: security gates\n";
