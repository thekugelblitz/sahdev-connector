<?php
/**
 * Offline regression for chat aliases and staff photos (6.10.10): the profile rules, what visitors see
 * (never the real name when an alias is used), Sahdev Cloud's optional actor.avatar, and the widget's
 * escaping of the past chats list. No WHMCS, database or network.
 *
 *   php scratch/test_chat_alias.php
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
        public function hasColumn($t, $c) { return true; }
        public function create($t, $fn) { Capsule::$tables[$t] = []; }
    }
    /** In-memory table: where (=), whereIn, orderBy, first/get/value/exists, insert/update. */
    class FakeQuery
    {
        private $t; private $w = []; private $order = null; private $desc = false;
        public function __construct($t) { $this->t = $t; }
        public function where($c, $op, $v = null) { $this->w[] = func_num_args() === 3 ? [$c, $op, $v] : [$c, '=', $op]; return $this; }
        public function whereIn($c, array $v) { $this->w[] = [$c, 'in', $v]; return $this; }
        public function select() { return $this; }
        public function orderBy($c, $d = 'asc') { $this->order = $c; $this->desc = $d === 'desc'; return $this; }
        private function match($r) {
            foreach ($this->w as list($c, $op, $v)) {
                $x = $r[$c] ?? null;
                if (($op === '=' && $x != $v) || ($op === 'in' && !in_array($x, $v))) return false;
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
        public function exists() { return (bool) $this->rows(); }
        public function insert(array $v) { $v['id'] = count(Capsule::$tables[$this->t] ?? []) + 1; Capsule::$tables[$this->t][] = $v; return true; }
        public function update(array $v) { $n = 0; foreach (Capsule::$tables[$this->t] ?? [] as $i => $r) { if ($this->match($r)) { Capsule::$tables[$this->t][$i] = array_merge($r, $v); $n++; } } return $n; }
    }
}

namespace Carbon {
    if (!class_exists('Carbon\Carbon')) {
        class Carbon { public static function now() { return date('Y-m-d H:i:s'); } }
    }
}

namespace {
    define('WHMCS', true);
    use SahdevCloud\Lib\ChatAgentProfile as P;
    use WHMCS\Database\Capsule;

    $root = dirname(__DIR__);
    require $root . '/lib/AdminPreferences.php';
    require $root . '/lib/ChatAgentProfile.php';
    require $root . '/lib/Cloud/ConsoleGateway.php';

    $fails = 0;
    $ok = function ($cond, $label) use (&$fails) {
        echo ($cond ? 'PASS ' : 'FAIL ') . $label . "\n";
        if (!$cond) $fails++;
    };

    Capsule::$tables = [
        'tbladmins' => [
            ['id' => 1, 'username' => 'jdoe_admin', 'firstname' => 'Jane', 'lastname' => 'Realname', 'email' => 'jane.real@example.com'],
            ['id' => 2, 'username' => 'bob_admin', 'firstname' => 'Bob', 'lastname' => 'Plain', 'email' => 'bob@example.com'],
        ],
        'tblsahdevcli_admin_preferences' => [],
        'tblsahdevcli_settings' => [],
        'tblsahdevcli_chat_sessions' => [['id' => 7, 'session_uuid' => 'chat_7', 'status' => 'active', 'assigned_admin_id' => 0, 'agent_profiles_json' => null]],
        'tblsahdevcli_chat_messages' => [],
    ];
    $session = function () { return Capsule::table('tblsahdevcli_chat_sessions')->where('id', 7)->first(); };

    // 1. Profile rules
    $ok(P::validName('Sam from Support') === 'Sam from Support', 'alias name with spaces is valid');
    $ok(P::validName("O'Neil-Smith") === "O'Neil-Smith", "alias name with ' and - is valid");
    $ok(P::validName('A') === '' && P::validName(str_repeat('a', 41)) === '', 'alias name must be 2-40 characters');
    $ok(P::validName('<b>Sam</b>') === '' && P::validName('Sam"x') === '', 'alias name rejects markup and quotes');
    $ok(P::httpsUrl('https://cdn.example.com/a.png') === 'https://cdn.example.com/a.png', 'https picture kept');
    $ok(P::httpsUrl('http://cdn.example.com/a.png') === '', 'http picture refused');
    $ok(P::httpsUrl('javascript:alert(1)') === '' && P::httpsUrl('https://x.com/a.png" onerror="x') === '', 'script and quote pictures refused');
    $ok(P::httpsUrl('https://example.com/' . str_repeat('a', 500)) === '', 'picture longer than 500 refused');
    $ok(P::gravatar('Jane.Real@Example.com ') === 'https://www.gravatar.com/avatar/' . md5('jane.real@example.com') . '?s=128&d=404', 'gravatar address from trimmed lower-case email');

    $clean = P::clean(['photo_mode' => 'evil', 'aliases' => array_merge(
        [['id' => 'abc123', 'name' => 'Sam', 'photo_url' => 'https://cdn.example.com/sam.png'], ['id' => 'dup999', 'name' => 'sam']],
        array_map(function ($i) { return ['id' => 'id' . $i . 'xxxx', 'name' => 'Agent ' . $i]; }, range(1, 15))
    ), 'join_as' => 'missing']);
    $ok($clean['photo_mode'] === 'initials', 'unknown photo mode falls back to initials');
    $ok(count($clean['aliases']) === P::MAX_ALIASES, 'at most 10 aliases kept');
    $ok(count(array_filter($clean['aliases'], function ($a) { return strtolower($a['name']) === 'sam'; })) === 1, 'duplicate alias names dropped');
    $ok($clean['join_as'] === P::SELF, 'unknown join_as falls back to own name');

    // 2. Save through AdminPreferences, other preferences kept
    P::save(1, ['photo_mode' => 'gravatar', 'photo_url' => '', 'aliases' => [
        ['id' => 'abc123', 'name' => 'Sam from Support', 'photo_url' => 'https://cdn.example.com/sam.png', 'gravatar_email' => ''],
        ['id' => 'def456', 'name' => 'Night Desk', 'photo_url' => '', 'gravatar_email' => 'desk@example.com'],
    ], 'join_as' => 'abc123']);
    $loaded = P::load(1);
    $ok(count($loaded['aliases']) === 2 && $loaded['join_as'] === 'abc123', 'profile saved and loaded');
    $ids = P::identities(1);
    $ok($ids[0]['key'] === 'self' && $ids[0]['name'] === 'Jane Realname' && !$ids[0]['alias'], 'own name first in identities');
    $ok($ids[0]['photo'] === P::gravatar('jane.real@example.com'), 'gravatar mode gives the admin email gravatar');
    $ok($ids[2]['photo'] === P::gravatar('desk@example.com'), 'alias gravatar email gives its gravatar');

    // 3. Joining as an alias: visitors see only the alias
    $who = P::join($session(), 1);
    $ok($who['name'] === 'Sam from Support' && $who['photo'] === 'https://cdn.example.com/sam.png', 'join uses the remembered pick (alias)');
    $row = $session();
    $ok($row->agent_display_name === 'Sam from Support' && $row->agent_photo === 'https://cdn.example.com/sam.png', 'shown name and photo recorded on the session');
    Capsule::table('tblsahdevcli_chat_sessions')->where('id', 7)->update(['status' => 'taken_over', 'assigned_admin_id' => 1]);
    Capsule::table('tblsahdevcli_chat_messages')->insert(['session_id' => 7, 'sender_type' => 'staff', 'sender_id' => 1, 'sender_name' => $who['name'], 'sender_photo' => $who['photo']]);
    $shown = P::shown($session());
    $ok($shown['name'] === 'Sam from Support', 'visitor header shows the alias');
    $agents = P::activeAgents($session(), [1, 2]);
    $visitorJson = json_encode([$shown, $agents, P::nameIn($session(), 1), Capsule::$tables['tblsahdevcli_chat_messages']]);
    foreach (['Realname', 'jane.real', 'jdoe_admin'] as $secret) {
        $ok(stripos($visitorJson, $secret) === false, 'visitor data never contains "' . $secret . '"');
    }
    $ok($agents[1]['name'] === 'Bob Plain', 'a staff member without aliases shows their own name');

    // 4. The same admin keeps the alias in this chat; a new pick changes it and is remembered
    $ok(P::join($session(), 1)['name'] === 'Sam from Support', 'later replies keep the name shown in this chat');
    $ok(P::join($session(), 1, 'def456')['name'] === 'Night Desk', 'join_as picks another alias');
    $ok(P::load(1)['join_as'] === 'def456', 'the new pick is remembered');
    $ok(P::join($session(), 1, 'self')['name'] === 'Jane Realname', 'join_as self uses the own name');
    $ok(P::join($session(), 1, 'nope')['name'] === 'Jane Realname', 'an unknown join_as falls back to the last pick');
    $ok(isset(P::aliasNames(1)['sam from support']), 'staff side knows the alias names for "Alias (real name)"');

    // 5. Sahdev Cloud: its user's name and actor.avatar win; a bad avatar is ignored
    $cloud = P::join($session(), 1, null, 'Cloud Agent', 'https://cdn.example.com/c.png');
    $ok($cloud === ['name' => 'Cloud Agent', 'photo' => 'https://cdn.example.com/c.png'], 'Cloud actor name and avatar used');
    $ok(P::join($session(), 1, null, 'Cloud Agent', 'http://x.com/c.png')['photo'] === '', 'Cloud avatar over http ignored');
    $gw = '\SahdevCloud\Lib\Cloud\ConsoleGateway';
    $ok($gw::actorAvatar(['name' => 'A', 'avatar' => 'https://cdn.example.com/a.png']) === 'https://cdn.example.com/a.png', 'actor.avatar https kept');
    $ok($gw::actorAvatar(['name' => 'A']) === '', 'actor without avatar: nothing (older Cloud)');
    $ok($gw::actorAvatar(['avatar' => ['x']]) === '' && $gw::actorAvatar(['avatar' => 'data:image/png;base64,AAAA']) === '', 'actor.avatar non-string or data: ignored');
    $ok($gw::actorAvatar(['avatar' => 'https://e.com/' . str_repeat('a', 500)]) === '', 'actor.avatar over 500 characters ignored');

    // 6. Visitor-facing server code reads names through ChatAgentProfile, not tbladmins
    $ajax = file_get_contents($root . '/ajax.php');
    $svc = file_get_contents($root . '/lib/ChatService.php');
    $ok(strpos($ajax, 'ChatAgentProfile::shown($session)') !== false, 'client_chat_init uses the shown name');
    $ok(substr_count($svc, 'ChatAgentProfile::shown(') >= 3, 'send, poll and load session use the shown name');
    $ok(strpos($svc, "'active_agents'") === false || strpos($svc, 'ChatAgentProfile::activeAgents(') !== false, 'active agents go through ChatAgentProfile');

    // 7. Widget: the past chats list escapes every server value; the staff face only takes https pictures
    $hooks = file_get_contents($root . '/hooks.php');
    $start = strpos($hooks, 'function renderHistoryItems(items)');
    $body = substr($hooks, $start, strpos($hooks, 'function loadHistoryList()', $start) - $start);
    foreach (['item.title', 'item.created_at', 'item.last_message', 'item.session_uuid'] as $f) {
        $ok(preg_match('/sdvEscapeHtml\(' . preg_quote($f, '/') . '/', $body) === 1, 'history escapes ' . $f);
    }
    $ok(strpos($body, "' + item.message_count") === false, 'history message count is a number');
    $ok(strpos($hooks, "function sdvAgentFaceHtml(name, photo)") !== false && strpos($hooks, '/^https:[/][/]') !== false, 'staff face only loads https pictures');

    echo $fails ? "\n{$fails} FAILED\n" : "\nAll chat alias checks passed\n";
    exit($fails ? 1 : 0);
}
