<?php
/**
 * Offline regression for the Telegram/Discord bots (6.10.9): link codes, the bot console actions,
 * staff replies pushed to bot users and the "disabled" pause. No WHMCS, database or network.
 *
 *   php scratch/test_bots.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $tables = [];
        public static function table($name) { return new FakeQuery($name); }
        public static function schema() { return new FakeSchema(); }
    }
    class FakeSchema
    {
        public function hasTable($t) { return isset(Capsule::$tables[$t]); }
        public function create($t, $fn) { Capsule::$tables[$t] = []; }
    }
    /** In-memory table: where (=, <, >), whereIn, orderBy, first/get/value/count/exists, insert/update/delete. */
    class FakeQuery
    {
        private $t; private $w = []; private $order = null; private $desc = false;
        public function __construct($t) { $this->t = $t; }
        public function where($c, $op, $v = null) { $this->w[] = func_num_args() === 3 ? [$c, $op, $v] : [$c, '=', $op]; return $this; }
        public function whereIn($c, array $v) { $this->w[] = [$c, 'in', $v]; return $this; }
        public function orderBy($c, $d = 'asc') { $this->order = $c; $this->desc = $d === 'desc'; return $this; }
        private function match($r) {
            foreach ($this->w as list($c, $op, $v)) {
                $x = $r[$c] ?? null;
                if (($op === '=' && $x != $v) || ($op === '<' && !($x < $v)) || ($op === '>' && !($x > $v)) || ($op === '>=' && !($x >= $v)) || ($op === 'in' && !in_array($x, $v))) return false;
            }
            return true;
        }
        private function rows() {
            $rows = array_values(array_filter(Capsule::$tables[$this->t] ?? [], function ($r) { return $this->match($r); }));
            if ($this->order) { usort($rows, function ($a, $b) { return ($a[$this->order] ?? 0) <=> ($b[$this->order] ?? 0); }); if ($this->desc) $rows = array_reverse($rows); }
            return $rows;
        }
        public function first($cols = []) { $r = $this->rows(); return $r ? (object) $r[0] : null; }
        public function get($cols = []) { return array_map(function ($r) { return (object) $r; }, $this->rows()); }
        public function value($c) { $r = $this->rows(); return $r ? ($r[0][$c] ?? null) : null; }
        public function count() { return count($this->rows()); }
        public function exists() { return (bool) $this->rows(); }
        public function insert(array $v) { $this->insertGetId($v); return true; }
        public function insertGetId(array $v) { $v['id'] = max(array_merge([0], array_column(Capsule::$tables[$this->t] ?? [], 'id'))) + 1; Capsule::$tables[$this->t][] = $v; return $v['id']; }
        public function update(array $v) { $n = 0; foreach (Capsule::$tables[$this->t] ?? [] as $i => $r) { if ($this->match($r)) { Capsule::$tables[$this->t][$i] = array_merge($r, $v); $n++; } } return $n; }
        public function delete() { $n = 0; foreach (Capsule::$tables[$this->t] ?? [] as $i => $r) { if ($this->match($r)) { unset(Capsule::$tables[$this->t][$i]); $n++; } } Capsule::$tables[$this->t] = array_values(Capsule::$tables[$this->t] ?? []); return $n; }
    }
}

namespace WHMCS\Config {
    class Setting
    {
        public static $values = [];
        public static function getValue($k) { return self::$values[$k] ?? ''; }
        public static function setValue($k, $v) { self::$values[$k] = $v; }
    }
}

namespace SahdevCloud\Lib {
    // Stand-ins for the chat engine; BotLinks and BotNotify under test are the real ones.
    class ChatService
    {
        public static $hits = [];
        public static $calls = [];
        public static function checkRateLimit($key, $type, $max, $decay) { $n = self::$hits[$key] = (self::$hits[$key] ?? 0) + 1; return ['allowed' => $n <= $max, 'retry_after' => $decay]; }
        public static function safeDisplayText($t) { return (string) $t; }
        public static function getWhmcsSystemUrl() { return 'https://whmcs.test'; }
        public static function getOrCreateClientSession($token, $clientId, $meta, $uuid = null)
        {
            self::$calls[] = ['create', $token, $clientId, $meta];
            $id = \WHMCS\Database\Capsule::table('tblsahdevcli_chat_sessions')->insertGetId(['session_uuid' => 'chat_' . count(self::$calls), 'session_type' => 'client_livechat',
                'client_id' => 0, 'visitor_token' => $token, 'status' => 'active', 'source_domain' => $meta['source_domain'], 'metadata_json' => json_encode($meta)]);
            return (array) \WHMCS\Database\Capsule::table('tblsahdevcli_chat_sessions')->where('id', $id)->first();
        }
        public static function handleClientMessage($token, $text, $clientId, $uuid, $requestId)
        {
            self::$calls[] = ['message', $token, $clientId, $uuid];
            $s = \WHMCS\Database\Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $uuid)->first();
            $u = \WHMCS\Database\Capsule::table('tblsahdevcli_chat_messages')->insertGetId(['session_id' => $s->id, 'sender_type' => 'user', 'message_text' => $text]);
            \WHMCS\Database\Capsule::table('tblsahdevcli_chat_messages')->insertGetId(['session_id' => $s->id, 'sender_type' => 'assistant', 'sender_name' => 'Ada', 'message_text' => 'Hi! ' . $text]);
            return ['success' => true, 'user_message_id' => $u];
        }
    }
    class SchemaManager { public static function ensureChatSessionsTable() {} }
    class ModuleLogger { public static function warning($a, $b) {} }
    class AccountProposals { public static function who() { return null; } }
}

namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
    define('WHMCS', true);
    require_once __DIR__ . '/../lib/Cloud/RelayExecutor.php';
    require_once __DIR__ . '/../lib/Cloud/CloudClient.php';
    require_once __DIR__ . '/../lib/BotNotify.php';
    require_once __DIR__ . '/../lib/BotLinks.php';

    use SahdevCloud\Lib\BotLinks;
    use SahdevCloud\Lib\BotNotify;
    use SahdevCloud\Lib\Cloud\CloudClient;
    use WHMCS\Database\Capsule;

    $api = [];
    function localAPI($cmd, $params, $admin = null) {
        $GLOBALS['api'][] = [$cmd, $params, $admin];
        if ($cmd === 'GetTickets') return ['result' => 'success', 'tickets' => ['ticket' => [['id' => 11, 'tid' => 'ABC-1', 'subject' => 'Mail', 'status' => 'Open', 'lastreply' => '2026-12-16']]]];
        return ['result' => 'success', 'id' => 99, 'tid' => 'XYZ-9'];
    }

    $fails = 0;
    $expect = function ($ok, $what) use (&$fails) { echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n"; if (!$ok) $fails++; };

    // Outbound calls go to a scripted Cloud.
    $sent = [];
    $answer = '{"status":"success"}';
    BotNotify::$defer = false;
    BotNotify::$client = new CloudClient('https://cloud.test', 'sk_test', 'secret', 'whmcs.test', 'inst', [], function ($m, $url, $h, $body, $timeout) use (&$sent, &$answer) {
        $sent[] = ['path' => parse_url($url, PHP_URL_PATH), 'body' => json_decode($body, true), 'timeout' => $timeout];
        return [200, $answer, ''];
    });

    BotLinks::ensureSchema();
    Capsule::$tables += ['tblsahdevcli_chat_sessions' => [], 'tblsahdevcli_chat_messages' => []];
    Capsule::$tables['tblclients'] = [['id' => 7, 'firstname' => 'Ann', 'companyname' => ''], ['id' => 8, 'firstname' => 'Bob', 'companyname' => '']];
    Capsule::$tables['tbltickets'] = [['id' => 11, 'userid' => 7, 'tid' => 'ABC-1', 'title' => 'Mail'], ['id' => 12, 'userid' => 8, 'tid' => 'ABC-2', 'title' => 'Other']];
    Capsule::$tables['tblticketdepartments'] = [['id' => 1, 'hidden' => 'on', 'order' => 1], ['id' => 2, 'hidden' => '', 'order' => 2]];

    // Codes: XXXX-XXXX, single use, any case and spacing, 15 minutes, a new one replaces the client's old one.
    $code = BotLinks::issueCode(7);
    $expect((bool) preg_match('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $code), 'code looks like XXXX-XXXX without 0/O/1/I');
    $expect(strpos(json_encode(Capsule::$tables[BotLinks::CODES]), str_replace('-', '', $code)) === false, 'only the hash of the code is stored');
    $expect(BotLinks::redeem(strtolower(str_replace('-', ' ', $code))) === 7, 'a code works in lower case and with a space');
    $expect(BotLinks::redeem($code) === 0, 'a code works once');
    $old = BotLinks::issueCode(7);
    $new = BotLinks::issueCode(7);
    $expect(BotLinks::redeem($old) === 0 && count(Capsule::$tables[BotLinks::CODES]) === 1, 'a new code replaces the unused one');
    Capsule::$tables[BotLinks::CODES][0]['expires_at'] = time() - 1;
    $expect(BotLinks::redeem($new) === 0, 'an expired code is refused');

    // bot_link
    $expect(BotLinks::link(['channel' => 'whatsapp', 'external_user_id' => '1', 'code' => 'x'])[0] === 422, 'unknown channel is refused');
    $expect(BotLinks::link(['channel' => 'telegram', 'external_user_id' => "1'; drop", 'code' => 'x'])[0] === 422, 'odd external ids are refused');
    $r = BotLinks::link(['channel' => 'telegram', 'external_user_id' => '555', 'code' => 'AAAA-AAAA']);
    $expect(($r[1]['code'] ?? '') === 'bad_code', 'a wrong code is refused');
    $r = BotLinks::link(['channel' => 'telegram', 'external_user_id' => '555', 'name' => 'ann_t', 'code' => BotLinks::issueCode(7)]);
    $expect($r[1]['status'] === 'success' && $r[1]['client_name'] === 'Ann' && BotLinks::clientFor('telegram', '555') === 7, 'a good code links the bot user to the client');
    BotLinks::link(['channel' => 'telegram', 'external_user_id' => '555', 'code' => BotLinks::issueCode(8)]);
    $expect(BotLinks::clientFor('telegram', '555') === 8 && count(Capsule::$tables[BotLinks::LINKS]) === 1, 'linking again moves the bot user to the new account');
    for ($i = 0; $i < 6; $i++) {
        $r = BotLinks::link(['channel' => 'discord', 'external_user_id' => '42', 'code' => 'BBBB-BBBB']);
    }
    $expect(($r[1]['code'] ?? '') === 'rate_limited', 'guessing codes is stopped after 5 tries');
    BotLinks::link(['channel' => 'telegram', 'external_user_id' => '555', 'code' => BotLinks::issueCode(7)]);

    // Tickets: linked users only, their own tickets only, visible departments only.
    $r = BotLinks::ticketAction('bot_tickets', ['channel' => 'discord', 'external_user_id' => '77'], 'admin');
    $expect(($r[1]['code'] ?? '') === 'not_linked' && strpos($r[1]['link_url'], 'page=bots') !== false, 'an unlinked bot user gets no tickets, and the link page');
    $r = BotLinks::ticketAction('bot_tickets', ['channel' => 'telegram', 'external_user_id' => '555'], 'admin');
    $expect($r[1]['tickets'][0]['tid'] === 'ABC-1' && end($api)[1]['clientid'] === 7, 'tickets are listed for the linked client');
    $r = BotLinks::ticketAction('bot_ticket_reply', ['channel' => 'telegram', 'external_user_id' => '555', 'ticket_id' => 12, 'message' => 'hi'], 'admin');
    $expect($r[0] === 404, "another client's ticket cannot be answered");
    $r = BotLinks::ticketAction('bot_ticket_reply', ['channel' => 'telegram', 'external_user_id' => '555', 'ticket_id' => 11, 'message' => 'thanks'], 'admin');
    $expect($r[1]['status'] === 'success' && end($api)[0] === 'AddTicketReply' && end($api)[1]['clientid'] === 7, 'the reply is posted as the client');
    $r = BotLinks::ticketAction('bot_ticket_open', ['channel' => 'telegram', 'external_user_id' => '555', 'dept_id' => 1, 'message' => 'help'], 'admin');
    $expect($r[0] === 422, 'a hidden department is refused');
    $r = BotLinks::ticketAction('bot_ticket_open', ['channel' => 'telegram', 'external_user_id' => '555', 'subject' => 'Down', 'message' => 'help'], 'admin');
    $expect($r[1]['tid'] === 'XYZ-9' && end($api)[1]['deptid'] === 2 && end($api)[1]['clientid'] === 7, 'a ticket opens in the first visible department as the client');

    // bot_message: one chat per bot user, AI answer returned, chat follows the link.
    $r = BotLinks::message(['channel' => 'discord', 'external_user_id' => '77', 'name' => 'Zed', 'text' => 'hello']);
    $expect($r[1]['status'] === 'success' && $r[1]['messages'][0]['text'] === 'Hi! hello' && $r[1]['linked'] === false, 'a guest bot user chats with the AI');
    $s = Capsule::$tables['tblsahdevcli_chat_sessions'][0];
    $expect($s['source_domain'] === 'discord' && json_decode($s['metadata_json'], true)['external_user_id'] === '77', 'the chat records channel and user');
    $r2 = BotLinks::message(['channel' => 'discord', 'external_user_id' => '77', 'text' => 'again']);
    $expect($r2[1]['session_uuid'] === $r[1]['session_uuid'] && count($r2[1]['messages']) === 1, 'the next message continues the same chat');
    BotLinks::message(['channel' => 'telegram', 'external_user_id' => '555', 'text' => 'hey']);
    $expect(end(\SahdevCloud\Lib\ChatService::$calls)[2] === 7 && Capsule::$tables['tblsahdevcli_chat_sessions'][1]['client_id'] === 7, "a linked user's chat carries their client id");

    // Staff replies go to the bot user; website chats send nothing.
    $sent = [];
    BotLinks::pushChat(Capsule::table('tblsahdevcli_chat_sessions')->where('id', 1)->first(), 'We are on it', 'Sam');
    BotLinks::pushChat((object) ['session_uuid' => 'chat_web', 'metadata_json' => '{"name":"Web"}'], 'x', 'Sam');
    $expect(count($sent) === 1 && $sent[0]['path'] === '/api/v1/bots/send' && $sent[0]['body']['external_user_id'] === '77' && $sent[0]['body']['text'] === 'We are on it' && $sent[0]['timeout'] === 5,
        'a staff reply on a bot chat goes to bots/send, with a short timeout');
    $sent = [];
    BotLinks::pushTicketReply(['ticketid' => 11, 'message' => '<p>Fixed &amp; done</p>', 'admin' => 'Sam']);
    BotLinks::pushTicketReply(['ticketid' => 12, 'message' => 'x', 'admin' => 'Sam']);
    $expect(count($sent) === 1 && $sent[0]['body']['tid'] === 'ABC-1' && $sent[0]['body']['text'] === 'Fixed & done', "a ticket reply reaches the client's linked account only");

    // Disabled add-on: one "disabled" answer pauses calls for 10 minutes.
    $sent = [];
    $answer = '{"status":"disabled"}';
    BotNotify::send('ticket_open', ['ticket_id' => 11]);
    BotNotify::send('ticket_open', ['ticket_id' => 11]);
    $expect(count($sent) === 1 && $sent[0]['path'] === '/api/v1/bots/notify' && $sent[0]['body']['event'] === 'ticket_open' && BotNotify::pausedUntil() > time() + 590, '"disabled" pauses calls for 10 minutes');
    \WHMCS\Config\Setting::$values = [];
    BotNotify::$client = new CloudClient('https://cloud.test', 'k', 's', 'd', 'i', [], function () { throw new \RuntimeException('down'); });
    BotNotify::send('ticket_open', ['ticket_id' => 11]);
    $expect(true, 'a failing Cloud call never throws');

    // The gateway knows the actions; none needs a session_uuid.
    $gw = file_get_contents(__DIR__ . '/../lib/Cloud/ConsoleGateway.php');
    foreach (['bot_message', 'bot_link', 'bot_ticket_open', 'bot_tickets', 'bot_ticket_reply', 'ticket_reply'] as $a) {
        $expect(strpos($gw, "'$a'") !== false && strpos($gw, "case '$a':") !== false, "console action $a is listed and handled");
    }

    if ($fails) {
        echo "FAIL: {$fails} bot checks failed\n";
        exit(1);
    }
    echo "PASS: Telegram and Discord bots (link codes, bot console actions, ticket ownership, staff reply push, disabled pause)\n";
}
