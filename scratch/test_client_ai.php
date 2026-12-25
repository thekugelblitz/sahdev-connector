<?php
/**
 * Offline regression: the customer AI assistant (6.9.94: ClientAi, ClientAgent, ClientAiPage, the client_ai surface of
 * McpTools). Who may use it, the limits, chats (one answer at a time, delete hides), the AI loop with live activity,
 * only the customer's own data and accounts, a change as a step the customer approves with their PIN, and the page's
 * JSON calls. Real SQL on in-memory SQLite through illuminate/database (as test_domain_watch.php); the model, Sahdev
 * Cloud's MCP calls and the website visit are faked.
 *
 *   SAHDEV_VENDOR=/path/to/vendor/autoload.php php scratch/test_client_ai.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $lines = [];
        public static function error($ctx, $msg) { self::$lines[] = "{$ctx}: {$msg}"; }
        public static function warning($ctx, $msg) { self::$lines[] = "{$ctx}: {$msg}"; }
        public static function info($ctx, $msg) { self::$lines[] = "{$ctx}: {$msg}"; }
    }
    class AutopilotProcessor
    {
        public static $reported = [];
        public static $answers = true;
        public static function reportChange($row, $r) { self::$reported[] = $r; return self::$answers; }
        public static $alerts = [];
        public static $escalated = [];
        public static function alertSeniors($title, $body, $data) { self::$alerts[] = [$title, $body, $data]; }
        public static function escalateNew($id) { self::$escalated[] = $id; }
    }
    class TicketAgent { const SURFACE = 'autopilot'; }
    class ChatService { public static $url = 'https://hostco.test'; public static function assistantName() { return 'Sahdev'; } public static function getWhmcsSystemUrl() { return self::$url; } }
    class FixChat { public static function push(...$a) {} }
    class SchemaManager
    {
        public static function ensureRateLimitsTable()
        {
            $schema = \WHMCS\Database\Capsule::schema();
            if (!$schema->hasTable('tblsahdevcli_rate_limits')) {
                $schema->create('tblsahdevcli_rate_limits', function ($t) { $t->increments('id'); $t->string('rate_key'); $t->string('action_type'); $t->integer('hits'); $t->integer('reset_at'); $t->timestamps(); });
            }
        }
    }
}

namespace {
    // WHMCS's encrypt()/decrypt() (the PIN key and PINs); declared before the vendor, whose Laravel helpers would differ.
    function encrypt($v) { return 'enc:' . base64_encode((string) $v); }
    function decrypt($v) { return strpos((string) $v, 'enc:') === 0 ? base64_decode(substr((string) $v, 4)) : ''; }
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

    $root = dirname(__DIR__);
    foreach (['CaseTimeline', 'ClientPin', 'AccountTransaction', 'AccountProposals', 'AutoResolve', 'ClientAccess', 'McpServers', 'McpBinding', 'McpTools', 'McpChanges', 'FixAgent', 'ClientAi', 'ClientAgent', 'ClientAiPage', 'ClientAiAdminPage', 'ClientAiImages'] as $c) {
        require_once $root . '/lib/' . $c . '.php';
    }

    use SahdevCloud\Lib\ClientAccess;
    use SahdevCloud\Lib\ClientAgent;
    use SahdevCloud\Lib\ClientAi;
    use SahdevCloud\Lib\ClientAiPage;
    use SahdevCloud\Lib\McpBinding;
    use SahdevCloud\Lib\McpServers;
    use SahdevCloud\Lib\McpTools;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; return; }
        $failures++;
        echo "FAIL: {$label}\n";
    }

    // ── WHMCS tables, two clients ────────────────────────────────────────────
    $schema = Capsule::schema();
    $schema->create('tblsahdevcli_settings', function ($t) {
        $t->increments('id');
        foreach (array_merge(array_keys(ClientAi::DEFAULTS), ['client_ai_limits', 'mcp_tools_enabled', 'mcp_tools_changes', 'mcp_servers_json', 'mcp_templates_json', 'client_chat_brand_color', 'client_chat_department_id']) as $k) {
            $t->text($k)->nullable();
        }
    });
    $schema->create('tblclients', function ($t) { $t->increments('id'); $t->string('status'); $t->string('firstname'); $t->string('lastname'); $t->string('companyname')->default(''); $t->string('email')->default(''); });
    $schema->create('tblproducts', function ($t) { $t->increments('id'); $t->string('name'); $t->integer('gid')->default(0); $t->integer('retired')->default(0); $t->integer('order')->default(0); });
    $schema->create('tblhosting', function ($t) { $t->increments('id'); $t->integer('userid'); $t->integer('packageid'); $t->string('domain'); $t->string('domainstatus'); $t->integer('server'); $t->string('nextduedate')->default('2027-01-01'); $t->string('billingcycle')->default('Annually'); $t->string('amount')->default('60.00');
        $t->string('username')->default(''); $t->string('dedicatedip')->default(''); $t->text('assignedips')->nullable(); });
    $schema->create('tblservers', function ($t) { $t->increments('id'); $t->string('name'); $t->string('hostname'); $t->string('ipaddress'); $t->string('password')->default('secret-root-pass');
        foreach ([1, 2, 3, 4] as $n) { $t->string('nameserver' . $n)->default(''); } });
    Capsule::table('tblservers')->insert(['id' => 1, 'name' => 'Kaiser', 'hostname' => 'kaiser.test', 'ipaddress' => '198.51.100.7', 'nameserver1' => 'ns1.host.test', 'nameserver2' => 'ns2.host.test']);
    Capsule::table('tblservers')->insert(['id' => 2, 'name' => 'Lynx', 'hostname' => 'lynx.test', 'ipaddress' => '198.51.100.8']);
    $schema->create('tbldomains', function ($t) { $t->increments('id'); $t->integer('userid'); $t->string('domain'); $t->string('status'); $t->string('expirydate')->default('2027-03-01'); $t->string('nextduedate')->default('2027-02-01'); $t->integer('donotrenew')->default(0); });
    $schema->create('tblinvoices', function ($t) { $t->increments('id'); $t->integer('userid'); $t->string('status'); $t->string('total'); $t->string('duedate'); });
    $schema->create('tbltickets', function ($t) { $t->increments('id'); $t->string('tid'); $t->string('c'); $t->integer('userid'); $t->string('title'); $t->string('status'); $t->string('lastreply'); $t->integer('merged_ticket_id')->default(0); });
    $schema->create('tblconfiguration', function ($t) { $t->string('setting'); $t->text('value'); });
    $schema->create('tblusers_clients', function ($t) { $t->integer('auth_user_id'); $t->integer('client_id'); $t->integer('owner'); });
    Capsule::table('tblconfiguration')->insert([['setting' => 'CompanyName', 'value' => 'HostCo']]);
    Capsule::table('tblclients')->insert([['id' => 9, 'status' => 'Active', 'firstname' => 'Ann', 'lastname' => 'Lee'], ['id' => 10, 'status' => 'Active', 'firstname' => 'Bob', 'lastname' => 'Ray'],
        ['id' => 11, 'status' => 'Closed', 'firstname' => 'Cy', 'lastname' => 'Old'], ['id' => 12, 'status' => 'Active', 'firstname' => 'Di', 'lastname' => 'New']]);
    Capsule::table('tblproducts')->insert([['id' => 1, 'name' => 'Shared Pro'], ['id' => 2, 'name' => 'Starter']]);
    Capsule::table('tblhosting')->insert([
        ['id' => 42, 'userid' => 9, 'packageid' => 1, 'domain' => 'shop.example.test', 'domainstatus' => 'Active', 'server' => 1],
        ['id' => 43, 'userid' => 9, 'packageid' => 2, 'domain' => 'blog.example.test', 'domainstatus' => 'Active', 'server' => 2],
        ['id' => 44, 'userid' => 10, 'packageid' => 1, 'domain' => 'other.example.test', 'domainstatus' => 'Active', 'server' => 1],
    ]);
    Capsule::table('tbldomains')->insert([['userid' => 9, 'domain' => 'annlee.test', 'status' => 'Active'], ['userid' => 10, 'domain' => 'bobray.test', 'status' => 'Active']]);
    Capsule::table('tblinvoices')->insert([['userid' => 9, 'status' => 'Unpaid', 'total' => '60.00', 'duedate' => '2026-12-20'], ['userid' => 10, 'status' => 'Unpaid', 'total' => '999.00', 'duedate' => '2026-12-20']]);
    Capsule::table('tbltickets')->insert([['tid' => 'AB-1', 'c' => 'x1', 'userid' => 9, 'title' => 'Slow site', 'status' => 'Open', 'lastreply' => '2026-12-14'], ['tid' => 'ZZ-9', 'c' => 'x2', 'userid' => 10, 'title' => 'Bob secret', 'status' => 'Open', 'lastreply' => '2026-12-14']]);
    Capsule::table('tblsahdevcli_settings')->insert(['id' => 1, 'mcp_tools_enabled' => 1, 'mcp_tools_changes' => 1, 'mcp_tools_client_ai' => 1,
        'mcp_servers_json' => json_encode(['servers' => [['id' => 1, 'enabled' => true, 'mode' => 'full', 'roles' => [7], 'template' => ''], ['id' => 2, 'enabled' => true, 'mode' => 'full', 'roles' => [], 'template' => '']]])]);
    ClientAi::ensureSchema();
    $now = 1765800000; // 2025-12-15
    ClientAi::$clock = function () use (&$now) { return $now; };

    // MCP: servers, accounts, Cloud's catalog and calls (faked).
    McpServers::$serverSource = function () { return [['id' => 1, 'name' => 'Kaiser', 'hostname' => 'kaiser.test'], ['id' => 2, 'name' => 'Lynx', 'hostname' => 'lynx.test']]; };
    $accounts = [42 => ['service_id' => 42, 'client_id' => 9, 'domain' => 'shop.example.test', 'cp_user' => 'shopuser', 'server_id' => 1, 'hostname' => 'kaiser.test'],
        43 => ['service_id' => 43, 'client_id' => 9, 'domain' => 'blog.example.test', 'cp_user' => 'bloguser', 'server_id' => 2, 'hostname' => 'lynx.test'],
        44 => ['service_id' => 44, 'client_id' => 10, 'domain' => 'other.example.test', 'cp_user' => 'otheruser', 'server_id' => 1, 'hostname' => 'kaiser.test']];
    McpBinding::$accounts = function ($id) use ($accounts) { return $accounts[$id] ?? null; };
    McpTools::$binder = function ($serviceId) { return 100 + $serviceId; };
    $tools = [['name' => 'cpanel_fileman_get_file_content', 'description' => 'Read a file. Read-only: yes', 'input_schema' => ['type' => 'object'], 'writes' => false],
        ['name' => 'cpanel_fileman_save_file_content', 'description' => 'Write a file', 'input_schema' => ['type' => 'object'], 'writes' => true],
        ['name' => 'cpanel_email_delete_pop', 'description' => 'Delete a mailbox', 'input_schema' => ['type' => 'object'], 'writes' => true]];
    McpTools::$catalogSource = function ($id) use ($tools) {
        $all = [['connection_id' => 7, 'name' => 'Portal login', 'mode' => 'full', 'source' => 'portal', 'tools' => $tools],
            ['connection_id' => 142, 'name' => 'shop', 'mode' => 'full', 'source' => 'whmcs', 'service_id' => 42, 'tools' => $tools],
            ['connection_id' => 144, 'name' => 'other', 'mode' => 'full', 'source' => 'whmcs', 'service_id' => 44, 'tools' => $tools]];

        return ['status' => 'success', 'connections' => $id ? array_values(array_filter($all, function ($c) use ($id) { return $c['connection_id'] === $id; })) : $all];
    };
    $calls = [];
    McpTools::$callSink = function ($fields) use (&$calls) {
        $calls[] = $fields;

        return ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 900 + count($calls), 'outcome' => 'done', 'reversible' => true,
            'result' => ['content' => [['type' => 'text', 'text' => "define('DB_PASSWORD', 'hunter2'); ok"]]]]]];
    };
    ClientAgent::$probe = function ($url) { return ['score' => 4, 'note' => 'answer 200', 'final_host' => 'shop.example.test']; };
    $dnsDown = false;
    ClientAgent::$dnsSource = function ($host, $type) use (&$dnsDown) { return $dnsDown ? null : ($type === 'A' ? ['203.0.113.10'] : []); };
    $dnsDown = true;
    $w = ClientAgent::website(9, 'shop.example.test', [['domain' => 'shop.example.test']]);
    check(strpos($w['site'], 'did not answer') !== false && strpos($w['site'], 'no A record') === false, 'a DNS lookup that failed is never reported as a missing record');
    $dnsDown = false;

    $ann = ['user_id' => 1, 'client_id' => 9, 'owner' => true, 'name' => 'Ann Lee', 'masquerade' => false];
    $bob = ['user_id' => 2, 'client_id' => 10, 'owner' => true, 'name' => 'Bob Ray', 'masquerade' => false];
    $set = function (array $v) { Capsule::table('tblsahdevcli_settings')->update($v); };

    // ── Who may use it ───────────────────────────────────────────────────────
    check(ClientAi::refusal(9) === 'The AI assistant is not available right now.', 'off by default');
    $set(['client_ai_enabled' => 1]);
    check(ClientAi::refusal(9) === '' && ClientAi::refusal(11) !== '' && ClientAi::refusal(12) !== '', 'on: an active client with a service may; closed and empty accounts may not');
    $set(['client_ai_access' => 'all']);
    check(ClientAi::refusal(12) === '', '"every client" lets a client without services in');
    $set(['client_ai_access' => 'products', 'client_ai_products' => '2']);
    check(ClientAi::refusal(9) === '' && strpos(ClientAi::refusal(10), 'selected plans') !== false, 'products: only clients with that product');
    $set(['client_ai_access' => 'active', 'client_ai_hosting' => 'approve', 'client_ai_servers' => '1']);

    // ── Services and the MCP gate ────────────────────────────────────────────
    $svc = ClientAi::services(9);
    check(count($svc) === 2 && $svc[1]['id'] === 42 && $svc[1]['mcp'] === true && $svc[0]['mcp'] === true && $svc[1]['changes'] === true,
        'own services; every server that is on in MCP connectors is reachable (staff roles do not apply)');
    // Server 2 (service 43) turned off in MCP connectors: the assistant can no longer reach it.
    $set(['mcp_servers_json' => json_encode(['servers' => [['id' => 1, 'enabled' => true, 'mode' => 'full', 'roles' => [7], 'template' => ''], ['id' => 2, 'enabled' => false, 'mode' => 'full', 'roles' => [], 'template' => '']]])]);
    $svc = ClientAi::services(9);
    check($svc[0]['id'] === 43 && $svc[0]['mcp'] === false && $svc[1]['mcp'] === true, 'a server turned off in MCP connectors is out of reach at once');
    $ctx = ClientAi::mcpContext($ann, [42, 44], ClientAi::settings());
    $def = McpTools::definitions('client_ai', $ctx);
    $desc = $def[0]['function']['description'] ?? '';
    check(strpos($desc, 'service_id 42') !== false && strpos($desc, 'service_id 44') === false && strpos($desc, 'connection_id 7') === false,
        'the tools offer only the customer\'s own account, never another client\'s or a portal login');
    check(strpos($def[1]['function']['description'], 'customer approves with their PIN') !== false, 'the call tool says changes wait for the customer\'s PIN');
    $r = McpTools::run('client_ai', McpTools::CALL, ['service_id' => 44, 'tool' => 'cpanel_fileman_get_file_content'], 'x', $ctx);
    check(empty($r['success']) && !$calls, 'another client\'s account is refused and nothing is sent');
    $r = McpTools::run('client_ai', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_fileman_get_file_content'], 'x', $ctx);
    check(empty($r['success']) && !$calls, 'a portal login is refused');
    $r = McpTools::run('client_ai', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => ['file' => 'index.html', 'content' => '<h1>Hi</h1>'], 'summary' => 'Write index.html'], 'x', $ctx);
    check(!empty($r['proposed']) && !$calls, 'a change becomes a proposal and is not run');
    $blocked = $ctx;
    $blocked['blocked'] = ['cpanel_email_delete_*'];
    $r = McpTools::run('client_ai', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_email_delete_pop'], 'x', $blocked);
    check(empty($r['success']) && empty($r['proposed']), 'a tool the company blocked cannot even be proposed');
    $look = ClientAi::mcpContext($ann, [42], ['client_ai_hosting' => 'look', 'client_ai_blocked' => '']);
    $r = McpTools::run('client_ai', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_fileman_save_file_content'], 'x', $look);
    check(empty($r['success']) && empty($r['proposed']), 'look only: a change is refused, not proposed');

    // ── Chats ────────────────────────────────────────────────────────────────
    $chat = ClientAi::create($ann, 42, "My shop shows a 500 error since this morning after I updated a plugin, please help me find out why\nmore");
    check($chat->title === 'My shop shows a 500 error since this morning after I…' && (int) $chat->service_id === 42, 'title from the first line, cut on a word');
    check(ClientAi::chat($chat->uuid, 10) === null, 'another client cannot open the chat');
    check(ClientAi::claim($chat, 'Thinking') === '' && ClientAi::claim($chat, 'Again') !== '', 'one answer at a time per chat');
    $other = ClientAi::create($ann, 0, 'Second');
    check(strpos(ClientAi::claim($other, 'x'), 'another chat') !== false, 'one answer at a time per customer');
    ClientAi::release((int) $chat->id);

    // ── The AI loop ──────────────────────────────────────────────────────────
    ClientAi::add((int) $chat->id, 'user', 'My shop shows a 500 error. Fix it.');
    $bodies = [];
    $script = [
        ['content' => '', 'tool_calls' => [['id' => 'a', 'type' => 'function', 'function' => ['name' => 'my_account', 'arguments' => '{"part":"all"}']],
            ['id' => 'b', 'type' => 'function', 'function' => ['name' => 'check_website', 'arguments' => '{"domain":"bobray.test"}']]], 'max_rounds' => 6, 'tokens_details' => ['input' => 100, 'output' => 20]],
        ['content' => '', 'tool_calls' => [['id' => 'c', 'type' => 'function', 'function' => ['name' => 'mcp_call', 'arguments' => json_encode(['service_id' => 42, 'tool' => 'cpanel_fileman_get_file_content', 'arguments' => ['path' => 'public_html/wp-config.php']])]],
            ['id' => 'd', 'type' => 'function', 'function' => ['name' => 'check_website', 'arguments' => '{"domain":"https://shop.example.test/x"}']]], 'tokens_details' => ['input' => 200, 'output' => 30]],
        ['content' => '', 'tool_calls' => [['id' => 'e', 'type' => 'function', 'function' => ['name' => 'mcp_call', 'arguments' => json_encode(['service_id' => 42, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => ['path' => 'public_html/.htaccess', 'content' => str_repeat('# rule' . "\n", 60)], 'summary' => 'Restore a clean .htaccess'])]],
            ['id' => 'f', 'type' => 'function', 'function' => ['name' => 'mcp_call', 'arguments' => json_encode(['service_id' => 42, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => ['path' => 'public_html/.htaccess', 'content' => str_repeat('# rule' . "\n", 60)], 'summary' => 'Restore a clean .htaccess'])]]]],
        ['content' => "A broken .htaccess causes the 500.\n\nNext: Why did it break? | Check my email", 'tool_calls' => []],
    ];
    ClientAgent::$model = function ($body) use (&$bodies, &$script) { $bodies[] = $body; return array_shift($script); };
    check(ClientAi::claim(ClientAi::chat($chat->uuid, 9), 'Thinking') === '', 'claimed for the answer');
    $r = ClientAgent::reply($ann, ClientAi::chat($chat->uuid, 9), ClientAi::settings());
    check(!empty($r['ok']) && count($bodies) === 4, 'the loop runs the rounds until the answer');
    check($bodies[0]['customer'] === ['id' => 9, 'name' => 'Ann Lee'] && $bodies[0]['assistant']['hosting'] === 'approve' && $bodies[0]['assistant']['company'] === 'HostCo'
        && strpos($bodies[0]['context'], 'shop.example.test') !== false && strpos($bodies[0]['context'], 'other.example.test') === false
        && strpos($bodies[0]['context'], 'the customer chose this one') !== false, 'Cloud gets the customer, the company, the mode and only their accounts');
    check(in_array('mcp_call', array_map(function ($t) { return $t['function']['name']; }, $bodies[0]['tools']), true), 'the MCP tools are offered for a reachable account');
    $toolMsgs = array_values(array_filter($bodies[1]['messages'], function ($m) { return $m['role'] === 'tool'; }));
    $acct = json_decode($toolMsgs[0]['content'], true);
    check(count($acct['services']) === 2 && $acct['unpaid_invoices'][0]['total'] === '60.00' && $acct['open_tickets'][0]['ticket'] === '#AB-1'
        && strpos($toolMsgs[0]['content'], 'Bob') === false && strpos($toolMsgs[0]['content'], '999') === false, 'my_account reads only this client\'s rows');
    $shop = array_values(array_filter($acct['services'], function ($v) { return $v['id'] === 42; }))[0];
    check($shop['ip'] === '198.51.100.7' && $shop['server_hostname'] === 'kaiser.test' && $shop['nameservers'] === ['ns1.host.test', 'ns2.host.test']
        && strpos($toolMsgs[0]['content'], 'secret-root-pass') === false && strpos($bodies[0]['context'], 'IP 198.51.100.7') !== false,
        'the service\'s server, IP and nameservers are known (never a server password)');
    check(strpos($toolMsgs[1]['content'], 'own domains') !== false, 'check_website refuses another client\'s domain');
    $toolMsgs2 = array_values(array_filter($bodies[2]['messages'], function ($m) { return $m['role'] === 'tool'; }));
    check(strpos($toolMsgs2[2]['content'], 'hunter2') === false && strpos($toolMsgs2[2]['content'], '[hidden]') !== false, 'a secret in a file is hidden before it goes to the model');
    check(strpos($toolMsgs2[3]['content'], 'loads') !== false, 'check_website opens the customer\'s own site');
    $msgs = ClientAi::messages((int) $chat->id);
    $acts = array_values(array_filter($msgs, function ($m) { return $m['role'] === 'activity'; }));
    $last = end($msgs);
    check(count($acts) === 6 && $acts[0]['text'] === 'Looked at your account' && $acts[1]['data']['ok'] === false, 'each tool use is written as it happens, with whether it worked');
    check($last['role'] === 'assistant' && $last['text'] === 'A broken .htaccess causes the 500.' && $last['data']['chips'] === ['Why did it break?', 'Check my email'], 'the answer, with its suggestions');
    check(count($last['data']['steps']) === 1 && $last['data']['steps'][0]['title'] === 'Restore a clean .htaccess' && $last['data']['steps'][0]['state'] === 'new'
        && strpos(implode(' ', $last['data']['steps'][0]['lines']), 'KB') !== false, 'a proposed change is one step (the same one twice is shown once)');
    check(count($calls) === 1 && strpos((string) $calls[0]['by'], 'Ann Lee') !== false, 'only the read ran; Cloud is told who');
    $c = ClientAi::chat($chat->uuid, 9);
    check((int) $c->busy_until === 0 && (int) $c->tokens_in === 300, 'the chat is free again and counts the tokens');
    check(ClientAi::usage(9)['day'] === 0 && (int) Capsule::table(ClientAi::USAGE)->where('client_id', 9)->value('steps') === 4, 'AI steps are counted');

    // ── The customer approves the step with their PIN ────────────────────────
    $step = $last['data']['steps'][0];
    $chatRow = ClientAi::chat($chat->uuid, 9);
    \SahdevCloud\Lib\AccountProposals::ensureSchema();
    ClientAccess::ensureSchema();
    $pin = ClientAccess::pin($ann);
    $r = ClientAi::step($bob, $chatRow, $last['id'], $step['key'], 'approve', $pin);
    check(empty($r['ok']), 'another client cannot approve the step');
    $r = ClientAi::step($ann, $chatRow, $last['id'], $step['key'], 'approve', $pin === '111111' ? '222222' : '111111');
    check(empty($r['ok']) && strpos($r['message'], 'PIN') !== false && count($calls) === 1, 'a wrong PIN runs nothing');
    // 6.10.58: wrong PINs count here as in a ticket, and three pause every approval of the account.
    check(strpos($r['message'], '2 tries left') !== false, 'a wrong PIN says how many tries are left');
    for ($n = 0; $n < 2; $n++) {
        $r = ClientAi::step($ann, $chatRow, $last['id'], $step['key'], 'approve', '12');
    }
    check(strpos($r['message'], 'paused') !== false, 'the third wrong PIN pauses approvals');
    $r = ClientAi::step($ann, $chatRow, $last['id'], $step['key'], 'approve', $pin);
    check(empty($r['ok']) && strpos($r['message'], 'paused until') !== false && count($calls) === 1, 'while paused, the right PIN runs nothing');
    \SahdevCloud\Lib\ClientPin::clear(9);
    // The owner's switch under Hosting Access & PIN closes the account here too.
    Capsule::table(ClientAccess::CONSENT)->updateOrInsert(['client_id' => 9], ['ai_hosting' => 0]);
    check(!array_filter(ClientAi::services(9), function ($v) { return $v['mcp'] || $v['changes']; }), 'with the switch off the assistant reaches no hosting account');
    $r = ClientAi::step($ann, $chatRow, $last['id'], $step['key'], 'approve', $pin);
    check(empty($r['ok']) && strpos($r['message'], 'no longer work') !== false && count($calls) === 1, 'with the switch off no waiting step runs');
    Capsule::table(ClientAccess::CONSENT)->where('client_id', 9)->delete();
    $r = ClientAi::step(['masquerade' => true] + $ann, $chatRow, $last['id'], $step['key'], 'approve', $pin);
    check(empty($r['ok']) && count($calls) === 1, 'staff logged in as the client cannot approve');
    $r = ClientAi::step($ann, $chatRow, $last['id'], $step['key'], 'approve', $pin);
    check(!empty($r['ok']) && count($calls) === 2 && $calls[1]['tool'] === 'cpanel_fileman_save_file_content' && (int) $calls[1]['connection_id'] === 142, 'the right PIN runs the step on the customer\'s account');
    $op = Capsule::table('tblsahdevcli_account_ops')->orderBy('id', 'desc')->first();
    check($op && $op->kind === 'mcp' && (int) $op->client_id === 9 && $op->source === 'client' && $op->via === 'client_ai' && $op->status === 'kept' && strpos($op->approved_by, 'Ann Lee') !== false,
        'the change is in the account\'s history, undoable, as the customer\'s');
    // The customer may undo what their assistant changed (client area undo, no admin); a staff MCP change stays staff-only.
    $schema->create('tblsahdevcli_mcp_bindings', function ($t) {
        $t->increments('id'); $t->integer('service_id'); $t->string('cp_user')->default(''); $t->integer('connection_id')->default(0);
        $t->string('token_name')->default(''); $t->string('rules_hash')->default(''); $t->timestamp('expires_at')->nullable(); $t->timestamps();
    });
    McpBinding::$keyMaker = function ($acct, $op) { return $op === 'create' ? ['ok' => true, 'data' => ['token' => 'K' . str_repeat('x', 30)]] : ['ok' => true]; };
    McpBinding::$binder = function () { return ['code' => 200, 'json' => ['status' => 'success', 'connection_id' => 142]]; };
    $undone = [];
    \SahdevCloud\Lib\McpChanges::$cloudAction = function ($actionId, $op, $by) use (&$undone) { $undone[] = [$actionId, $op, $by]; return ['code' => 200, 'json' => ['status' => 'success', 'action' => ['outcome' => 'done']]]; };
    $staffOp = (int) Capsule::table('tblsahdevcli_account_ops')->insertGetId(['server_id' => 1, 'service_id' => 42, 'client_id' => 9, 'cp_user' => 'shopuser', 'domain' => 'shop.example.test', 'kind' => 'mcp',
        'target' => json_encode(['action_id' => 77]), 'label' => 'Staff change', 'before_state' => $op->before_state, 'after_state' => $op->after_state, 'status' => 'kept', 'result' => '',
        'source' => 'staff', 'source_id' => 0, 'approved_by' => 'Ann staff', 'opened_at' => $now, 'touched_at' => $now, 'closed_at' => 0, 'undo_until' => $now + 3600, 'lane' => 'm', 'one_way' => 0, 'via' => 'fix_chat']);
    $u = \SahdevCloud\Lib\AccountTransaction::undo($staffOp, 'customer Ann Lee', 0);
    check(empty($u['ok']) && !$undone, 'a staff MCP change is not undone without an admin');
    $u = \SahdevCloud\Lib\AccountTransaction::undo((int) $op->id, 'customer Ann Lee', 0);
    check(!empty($u['ok']) && count($undone) === 1 && $undone[0][1] === 'undo' && Capsule::table('tblsahdevcli_account_ops')->where('id', $op->id)->value('status') === 'undone',
        'the customer undoes the assistant\'s change through Sahdev Cloud');
    $desc = McpTools::definitions('client_ai', ClientAi::mcpContext($ann, [42], ClientAi::settings()))[0]['function']['description'];
    check(strpos($desc, 'Changes to your hosting') !== false && strpos($desc, 'Sahdev Cloud') === false, 'the customer is sent to their own page for Undo, not to Sahdev Cloud');
    // 6.10.62: the step in the chat follows the undo made on "Changes to your hosting".
    $shape = function () use ($chatRow, $last) { foreach (ClientAi::messages((int) $chatRow->id) as $m) { if ($m['id'] === $last['id']) { return $m['data']['steps'][0]; } } };
    check($shape()['state'] === 'undone' && $shape()['undo'] === false, 'an undone change shows as undone in the chat');
    Capsule::table('tblsahdevcli_account_ops')->where('id', $op->id)->update(['status' => 'kept']);
    check($shape()['state'] === 'applied' && $shape()['undo'] === true, 'made again, it shows as done');

    // ── 6.10.34: a fix Autopilot prepared, approved in the ticket with YES and the PIN ──
    $X = \SahdevCloud\Lib\AccountProposals::class;
    $auto = \SahdevCloud\Lib\AutopilotProcessor::class;
    $said = [];
    $X::$api = function ($cmd, $p) use (&$said) {
        if ($cmd === 'UpdateTicketReply') { Capsule::table('tblticketreplies')->where('id', $p['replyid'])->update(['message' => $p['message']]); }
        if ($cmd === 'AddTicketReply') { $said[] = $p['message']; }
        return ['result' => 'success'];
    };
    if (!$schema->hasTable('tblticketreplies')) {
        $schema->create('tblticketreplies', function ($t) { $t->increments('id'); $t->integer('tid'); $t->integer('userid')->default(0); $t->text('message'); });
    }
    if (!$schema->hasTable('tbladmins')) {
        $schema->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username'); $t->string('firstname')->default(''); $t->string('lastname')->default(''); $t->integer('disabled')->default(0); });
    }
    if (!$schema->hasColumn('tblsahdevcli_settings', 'autopilot_agent')) {
        $schema->table('tblsahdevcli_settings', function ($t) { $t->integer('autopilot_agent')->default(0); });
    }
    Capsule::table('tblsahdevcli_settings')->update(['autopilot_agent' => 1]);
    $tk = (int) Capsule::table('tbltickets')->where('userid', 9)->value('id');
    $do = $step['do'] ?? Capsule::table(ClientAi::MESSAGES)->where('id', $last['id'])->value('data_json');
    $do = is_array($do) ? $do : json_decode($do, true)['steps'][0]['do'];
    $two = [['summary' => 'Repair line 4 of index.php'] + $do, ['summary' => 'Set the file to 0644'] + $do];
    check($X::level('mcp') === 'staff' && !$X::fits($tk, $two), 'nothing is offered until the workspace allows it');
    $X::savePolicy(['levels' => ['mcp' => 'pin']]);
    check($X::fits($tk, $two) && !$X::fits($tk, []) && !$X::fits($tk, [['service_id' => 44] + $two[0]]) && !$X::fits($tk, array_fill(0, 6, $two[0])), 'only the client\'s own service, at most five steps');
    $old = $X::offerSteps($tk, $two, 1);
    $o = $X::offerSteps($tk, $two, 1);
    check(Capsule::table($X::TABLE)->where('id', $old['id'])->value('status') === 'withdrawn' && strpos($o['text'], '2. Set the file to 0644') !== false && strpos($o['text'], 'YES, PIN:') !== false, 'a newer offer replaces the older one: ' . $o['text']);
    $before = count($calls);
    $answer = function (string $m) use ($X, $tk) { Capsule::table('tblticketreplies')->insert(['tid' => $tk, 'userid' => 9, 'message' => $m]); $X::ticketReply($tk, 0, 9); };
    $state = function () use ($X, &$o) { return Capsule::table($X::TABLE)->where('id', $o['id'])->value('status'); };
    $X::$who = $ann;
    Capsule::table('tblticketreplies')->insert(['tid' => $tk, 'userid' => 9, 'message' => 'YES, please do it']);
    $X::ticketReply($tk, 0, 9);
    $answer('PIN: ' . $pin);
    check($state() === 'offered' && count($calls) === $before, 'a yes alone and a PIN alone change nothing');
    $answer('YES, PIN: ' . $pin);
    check($state() === 'approved', 'yes and the PIN approve: ' . end($said));
    $r = $X::run($o['id']);
    $ops = Capsule::table('tblsahdevcli_account_ops')->where('source', 'customer')->where('source_id', $o['id'])->get();
    check(!empty($r['ok']) && count($calls) === $before + 2 && $state() === 'done' && count($ops) === 2 && $ops[0]->via === 'ticket' && strpos($ops[0]->approved_by, 'Ann Lee (PIN, ticket)') !== false, 'both steps run and stand in the history: ' . json_encode($r));
    check(count($auto::$reported) === 1 && count($auto::$reported[0]['steps']) === 2 && strpos(end($said), 'Done:') !== 0, 'Autopilot looks at the result and writes the answer');
    check(!empty(\SahdevCloud\Lib\AccountTransaction::undo((int) $ops[0]->id, 'customer Ann Lee', 0)['ok']), 'the customer can undo it');
    check($X::run($o['id'])['ok'] === false && count($calls) === $before + 2, 'an approval runs once');
    // The account left the client's hands between the offer and the approval; Autopilot cannot answer either.
    $auto::$answers = false;
    $o = $X::offerSteps($tk, $two, 1);
    $answer('YES, PIN: ' . $pin);
    Capsule::table('tblhosting')->where('id', $do['service_id'])->update(['domainstatus' => 'Suspended']);
    $r = $X::run($o['id']);
    check(empty($r['ok']) && count($calls) === $before + 2 && count($r['steps']) === 1 && $state() === 'failed' && strpos(end($said), 'Not finished:') === 0, 'everything is checked again before a step runs, and the client hears it: ' . end($said));
    Capsule::table('tblhosting')->where('id', $do['service_id'])->update(['domainstatus' => 'Active']);
    $X::$who = null;
    $X::$api = null;
    $calls = array_slice($calls, 0, $before); // the checks below count from here

    $after = ClientAi::messages((int) $chat->id, $last['id'] - 1);
    check($after[0]['data']['steps'][0]['state'] === 'applied' && !empty($after[0]['data']['steps'][0]['undo']), 'the step shows Done with Undo');
    $r = ClientAi::step($ann, $chatRow, $last['id'], $step['key'], 'approve', $pin);
    check(empty($r['ok']) && count($calls) === 2, 'a step runs once');
    $set(['client_ai_day_changes' => 1]);
    ClientAi::add((int) $chat->id, 'assistant', 'Two more.', ['steps' => [['key' => 'k1', 'title' => 'One', 'state' => 'new', 'do' => ['service_id' => 42, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => []]],
        ['key' => 'k2', 'title' => 'Two', 'state' => 'new', 'do' => ['service_id' => 42, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => []]]]]);
    $mid = (int) Capsule::table(ClientAi::MESSAGES)->max('id');
    $r = ClientAi::step($ann, $chatRow, $mid, 'k2', 'approve', $pin);
    check(empty($r['ok']) && strpos($r['message'], 'step before') !== false, 'steps go in order');
    $r = ClientAi::step($ann, $chatRow, $mid, 'k1', 'approve', $pin);
    check(empty($r['ok']) && strpos($r['message'], 'most for one day') !== false && count($calls) === 2, 'the daily change limit holds');
    check(!empty(ClientAi::step($ann, $chatRow, $mid, 'k1', 'decline', '')['ok']), 'a step can be declined');
    $set(['client_ai_hosting' => 'look']);
    check(strpos(ClientAi::step($ann, $chatRow, $mid, 'k2', 'approve', $pin)['message'], 'switched off') !== false, 'with changes off, no step runs');
    $set(['client_ai_hosting' => 'approve', 'client_ai_day_changes' => 10]);

    // ── Live chat's pointer to the page (6.10.67) ─────────────────────────────
    $p = ClientAi::forChat(9);
    check(($p['name'] ?? '') === ClientAi::settings()['client_ai_name'] && ($p['url'] ?? '') === 'https://hostco.test/index.php?m=sahdevcloud&page=ai' && is_bool($p['changes'] ?? null),
        'live chat gets the page of a client whose hosting the assistant can look into');
    check(ClientAi::forChat(0) === [] && ClientAi::forChat(11) === [] && ClientAi::forChat(12) === [], 'not for visitors, closed accounts or clients without hosting');
    $hosting = ClientAi::settings()['client_ai_hosting'];
    $set(['client_ai_hosting' => 'off']);
    check(ClientAi::forChat(9) === [], 'not when the assistant only explains');
    $set(['client_ai_hosting' => $hosting, 'client_ai_enabled' => 0]);
    check(ClientAi::forChat(9) === [], 'not when the page is off');
    $set(['client_ai_enabled' => 1]);

    // ── Limits ───────────────────────────────────────────────────────────────
    $set(['client_ai_day_messages' => 2]);
    ClientAi::count(9, ['messages' => 2]);
    check(strpos(ClientAi::overLimit(9, 'message'), 'today') !== false && ClientAi::overLimit(10, 'message') === '', 'the daily message limit is per customer');
    $now += 86400;
    check(ClientAi::overLimit(9, 'message') === '', 'a new day, new messages');
    $set(['client_ai_day_messages' => 0, 'client_ai_month_messages' => 2]);
    check(strpos(ClientAi::overLimit(9, 'message'), 'month') !== false, 'the monthly limit counts the month');
    check(ClientAi::forChat(9) === [], 'live chat does not send a client there whose allowance is used up');
    $set(['client_ai_month_messages' => 300]);

    // ── The page's calls ─────────────────────────────────────────────────────
    ClientAiPage::$token = 'tok';
    $me = $ann;
    ClientAiPage::$who = function () use (&$me) { return $me; };
    // ── 6.10.59: the terms come before the first message ─────────────────────
    $AR = \SahdevCloud\Lib\AutoResolve::class;
    ClientAiPage::$token = 'tok';
    $call = function (array $p) { return ClientAiPage::handle($p + ['token' => 'tok'], 'POST'); };
    $rowsBefore = Capsule::table(ClientAi::MESSAGES)->count();
    $r = $call(['ai_op' => 'send', 'text' => 'Hello']);
    check(empty($r['ok']) && !empty($r['terms']) && Capsule::table(ClientAi::MESSAGES)->count() === $rowsBefore, 'no message is saved or answered before the terms are accepted');
    check(!empty($call(['ai_op' => 'list'])['ok']), 'old chats can be read before that');
    $me = ['masquerade' => true] + $ann;
    check(empty($call(['ai_op' => 'terms', 'on' => 1])['ok']) && $AR::pageAccepted($me) === null, 'staff logged in as the client cannot accept');
    $me = $ann;
    $r = $call(['ai_op' => 'terms', 'on' => 1]);
    $row = $AR::pageAccepted($ann);
    check(!empty($r['accepted']) && $row->by_name === 'Ann Lee' && $row->terms === $AR::TERMS_VERSION && (int) $row->by_id === 1 && $row->created_at !== null, 'who accepted which terms, and when, is recorded');
    check($AR::pageAccepted(['user_id' => 77] + $ann) === null && $AR::pageAccepted($bob) === null, 'another user of the account, or another client, accepts for themself');
    check($AR::pageAccepted(['masquerade' => true, 'user_id' => 77] + $ann) !== null, 'staff logged in as the client may write once the client accepted');
    Capsule::table($AR::TABLE)->where('id', $row->id)->update(['terms' => '1']);
    check($AR::pageAccepted($ann) === null, 'changed terms are asked for again');
    Capsule::table($AR::TABLE)->where('id', $row->id)->update(['terms' => $AR::TERMS_VERSION]);
    $call(['ai_op' => 'terms', 'on' => 0]);
    check($AR::pageAccepted($ann) === null && Capsule::table($AR::TABLE)->where('client_id', 9)->count() === 2, 'switched off with its own row; nothing is overwritten');
    check($AR::isOn((int) Capsule::table('tbltickets')->where('userid', 9)->value('id')) === false, 'the yes for the page switches no ticket on');
    $call(['ai_op' => 'terms', 'on' => 1]);
    $AR::pageSwitch($bob, true);
    check(ClientAiPage::handle(['ai_op' => 'list', 'token' => 'tok'], 'GET')['_code'] === 400, 'GET is refused');
    check(ClientAiPage::handle(['ai_op' => 'list', 'token' => 'bad'], 'POST')['_code'] === 403, 'a wrong token is refused');
    $list = ClientAiPage::handle(['ai_op' => 'list', 'token' => 'tok'], 'POST');
    check($list['ok'] && count($list['chats']) === 2, 'the customer\'s chats');
    $me = $bob;
    check(ClientAiPage::handle(['ai_op' => 'open', 'token' => 'tok', 'uuid' => $chat->uuid], 'POST')['_code'] === 404, 'another customer\'s chat is not found');
    $me = null;
    check(ClientAiPage::handle(['ai_op' => 'list', 'token' => 'tok'], 'POST')['_code'] === 401, 'logged out: refused');
    $me = $ann;
    $open = ClientAiPage::handle(['ai_op' => 'open', 'token' => 'tok', 'uuid' => $chat->uuid], 'POST');
    check($open['ok'] && !$open['busy'] && count($open['messages']) > 5, 'open returns the whole chat');
    $script = [['content' => "Hello Ann!\nNext: Thanks", 'tool_calls' => []]];
    $sent = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'text' => 'Hi there', 'service_id' => 44], 'POST');
    check(array_keys($sent['usage']) === ['day', 'month'], 'an answer tells the page how many messages are used, never tokens or costs');
    $newChat = ClientAi::chat($sent['chat']['uuid'] ?? '', 9);
    check($sent['ok'] && $newChat && (int) $newChat->service_id === 0 && end($sent['messages'])['text'] === 'Hello Ann!', 'send makes a chat (another client\'s service is not kept) and answers');
    $script = [['content' => 'Ok.', 'tool_calls' => []]];
    $enc = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'uuid' => $sent['chat']['uuid'], 'text' => 'Where&#039;s my server&#039;s IP &amp; &quot;NS&quot;?'], 'POST');
    $typed = array_values(array_filter($enc['messages'], function ($m) { return $m['role'] === 'user'; }));
    check($enc['ok'] && end($typed)['text'] === 'Where\'s my server\'s IP & "NS"?', 'text WHMCS HTML-encoded is kept as the customer typed it');
    check(ClientAi::usage(9)['day'] === 2, 'each message is counted (two sent today)');
    $long = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'uuid' => $sent['chat']['uuid'], 'text' => str_repeat('x', 5000)], 'POST');
    check(!$long['ok'] && strpos($long['message'], 'too long') !== false, 'a too long message is refused');
    $script = [];
    ClientAgent::$model = function () { throw new \RuntimeException('402 balance too low'); };
    $fail = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'uuid' => $sent['chat']['uuid'], 'text' => 'Again'], 'POST');
    $note = end($fail['messages']);
    check($fail['ok'] && $note['role'] === 'note' && strpos($note['text'], 'could not answer') !== false && strpos($note['text'], 'balance') === false
        && strpos(implode("\n", \SahdevCloud\Lib\ModuleLogger::$lines), 'balance') !== false, 'a Cloud failure tells the customer plainly; the reason goes to the log');
    check((int) ClientAi::chat($sent['chat']['uuid'], 9)->busy_until === 0, 'a failed answer frees the chat');
    $del = ClientAiPage::handle(['ai_op' => 'manage', 'token' => 'tok', 'uuid' => $sent['chat']['uuid'], 'op' => 'delete'], 'POST');
    check($del['ok'] && ClientAi::chat($sent['chat']['uuid'], 9) === null && Capsule::table(ClientAi::CHATS)->where('uuid', $sent['chat']['uuid'])->value('status') === 'deleted',
        'delete hides the chat from the customer; staff keep it');
    $ren = ClientAiPage::handle(['ai_op' => 'manage', 'token' => 'tok', 'uuid' => $chat->uuid, 'op' => 'rename', 'title' => '  Shop 500  '], 'POST');
    check($ren['ok'] && ClientAi::chat($chat->uuid, 9)->title === 'Shop 500', 'rename');
    ClientAiPage::handle(['ai_op' => 'manage', 'token' => 'tok', 'uuid' => $chat->uuid, 'op' => 'archive'], 'POST');
    check(count(ClientAi::chats(9)) === 1 && count(ClientAi::chats(9, true)) === 1, 'archive moves the chat to Archived');
    check(ClientAi::staffChats('Ann')['total'] === 3 && ClientAi::staffChats('', 'deleted')['total'] === 1, 'staff find every chat, deleted ones too');
    check(ClientAi::staffChats('', '', 1, 50, 9)['total'] === 3 && ClientAi::staffChats('', '', 1, 50, 10)['total'] === 0, 'staff list one client\'s chats');
    $panel = \SahdevCloud\Lib\ClientAiAdminPage::clientPanel(9, 'addonmodules.php?module=sahdevcloud&action=client_ai');
    check(strpos($panel, 'AI assistant chats (3)') !== false && strpos($panel, 'Shop 500') !== false && strpos($panel, '(deleted by the client)') !== false
        && strpos($panel, '&amp;tab=chats&amp;client=9') !== false && \SahdevCloud\Lib\ClientAiAdminPage::clientPanel(10, 'x') === '', 'the client profile lists the client\'s chats, deleted ones too; none: no panel');
    $html = ClientAiPage::render($ann, ClientAi::settings());
    check(strpos($html, 'id="sdai-boot"') !== false && strpos($html, '"may_approve":true') !== false && strpos($html, 'ui/client-ai.js') !== false, 'the page shell carries its data');
    preg_match('#<script type="application/json" id="sdai-boot">(.*?)</script>#s', $html, $m);
    check(json_decode($m[1] ?? '', true)['name'] === 'AI Assistant', 'the page data is valid JSON');

    // ── Cost, money limits, hand-over (6.10.1) ───────────────────────────────
    $costChat = ClientAi::create($ann, 42, 'Cost check');
    ClientAi::add((int) $costChat->id, 'user', 'How much disk do I use?');
    ClientAgent::$model = function () { return ['content' => "About 2 GB.\nNext: More", 'tool_calls' => [], 'credits' => 0.25, 'tokens_details' => ['input' => 1000, 'output' => 20, 'cache_read' => 800]]; };
    $before = ClientAi::usage(9)['cost_month'];
    ClientAi::claim($costChat, 'x');
    ClientAgent::reply($ann, ClientAi::chat($costChat->uuid, 9), ClientAi::settings());
    check(abs(ClientAi::usage(9)['cost_month'] - $before - 0.25) < 0.000001 && (int) Capsule::table(ClientAi::USAGE)->where('client_id', 9)->sum('tokens_cached') >= 800,
        'what Sahdev Cloud charged and the cached input are counted per customer');
    ClientAi::save(['enabled' => 1, 'access' => 'active', 'hosting' => 'approve', 'mcp' => 1, 'day_usd' => '0.2', 'day_messages' => 0, 'month_messages' => 0]);
    check(ClientAi::settings()['client_ai_day_usd'] === 0.2 && strpos(ClientAi::overLimit(9, 'message'), 'allowance') !== false && ClientAi::overLimit(10, 'message') === '',
        'the daily money limit stops this customer only, without showing amounts');
    ClientAi::save(['enabled' => 1, 'access' => 'active', 'hosting' => 'approve', 'mcp' => 1]);
    ClientAi::add((int) $costChat->id, 'assistant', "Done.\nNext: Thanks", ['steps' => [['key' => 'z1', 'title' => 'Clear cache', 'state' => 'applied'], ['key' => 'z2', 'title' => 'Switch PHP', 'state' => 'declined']]]);
    ClientAi::add((int) $costChat->id, 'user', "my pass is password=hunter2");
    $ho = ClientAi::handover($ann, ClientAi::chat($costChat->uuid, 9));
    check(strpos($ho, '## The chat') !== false && strpos($ho, '**Customer**') !== false && strpos($ho, '- [x] Step: Clear cache (done)') !== false
        && strpos($ho, '- [ ] Step: Switch PHP (declined)') !== false && strpos($ho, 'Next:') === false && strpos($ho, 'hunter2') === false
        && strpos($ho, '**Hosting service:** shop.example.test (Shared Pro)') !== false, 'the hand-over ticket is readable: who, service, chat, steps with state, no secrets');

    // ── Named tools, parallel reads, 5-minute account check (6.10.2) ─────────
    $ctxB = ClientAi::mcpContext($ann, [42], ClientAi::settings());
    $names = array_map(function ($t) { return $t['function']['name']; }, ClientAgent::named($ctxB, 42));
    check(in_array('read_file', $names, true) && in_array('write_file', $names, true) && !in_array('php_version', $names, true),
        'named tools are offered only when the account\'s server has them');
    [$n1, $a1] = ClientAgent::shown('read_error_log', ['dir' => 'public_html/wp-admin']);
    check($n1 === 'mcp_call' && $a1['tool'] === 'cpanel_fileman_get_file_content' && $a1['arguments']['file'] === 'error_log', 'read_error_log with a folder reads its error_log file');
    $before = count($calls);
    $many = McpTools::runMany('client_ai', [ClientAgent::shown('read_file', ['service_id' => 42, 'dir' => 'public_html', 'file' => '.htaccess']),
        ClientAgent::shown('write_file', ['service_id' => 42, 'file' => 'index.html', 'content' => '<h1>Hi</h1>', 'summary' => 'New home page']),
        ['mcp_call', ['service_id' => 44, 'tool' => 'cpanel_fileman_get_file_content']]], 'x', $ctxB);
    check(count($many) === 3 && !empty($many[0]['success']) && !empty($many[1]['proposed']) && empty($many[2]['success']) && count($calls) === $before + 1,
        'one round\'s calls run together, in order: a read runs, a change becomes a step, another client\'s account is refused');
    $schema->create('tblsahdevcli_tool_cache', function ($t) { $t->increments('id'); $t->string('cache_key', 64)->unique(); $t->string('tool_name', 64); $t->text('response_data')->nullable();
        $t->string('status', 32)->default('success'); $t->integer('http_status')->default(200); $t->timestamp('expires_at')->nullable(); });
    $svcB = ClientAi::services(9);
    $snap1 = ClientAgent::snapshot($ann, $svcB, 42, $ctxB, 'x');
    $now += 120;
    $snap2 = ClientAgent::snapshot($ann, $svcB, 42, $ctxB, 'x');
    $now += 200;
    $snap3 = ClientAgent::snapshot($ann, $svcB, 42, $ctxB, 'x');
    check(strpos($snap1, 'ACCOUNT CHECK of service 42') !== false && strpos($snap1, 'up to 5 minutes') !== false && strpos($snap1, 'Website: https://shop.example.test/ loads') !== false
        && strpos($snap2, '120 s ago') !== false && strpos($snap3, '0 s ago') !== false, 'the account check is kept 5 minutes at most, then made again');
    check(strpos(ClientAgent::snapshot($ann, $svcB, 42, $ctxB, 'x', true), '0 s ago') !== false, 'refresh_check makes a new check at once');

    // ── Live text, answers after the response, cron pickup (6.10.3) ──────────
    require_once $root . '/lib/Cloud/CloudClient.php';
    $got = [];
    $left = \SahdevCloud\Lib\Cloud\CloudClient::parseSse("event: delta\ndata: {\"text\":\"Hel\"}\n\nevent: delta\ndata: {\"te", function ($e, $d) use (&$got) { $got[] = [$e, $d['text'] ?? '']; });
    $left = \SahdevCloud\Lib\Cloud\CloudClient::parseSse($left . "xt\":\"lo\"}\n\n", function ($e, $d) use (&$got) { $got[] = [$e, $d['text'] ?? '']; });
    check($got === [['delta', 'Hel'], ['delta', 'lo']] && $left === '', 'server-sent events split across pieces are read whole');
    $sse = "event: delta\ndata: {\"text\":\"Hi \"}\n\nevent: delta\ndata: {\"text\":\"Ann\"}\n\nevent: done\ndata: {\"http_status\":200,\"status\":\"success\",\"content\":\"Hi Ann\",\"tool_calls\":[]}\n\n";
    $cc = new \SahdevCloud\Lib\Cloud\CloudClient('https://cloud.test', 'k', 's', 'whmcs.test', 'i', [], function () use ($sse) { return [200, $sse, '', true]; });
    $pieces = [];
    $sr = $cc->stream('agent/client/step', ['x' => 1], function ($e, $d) use (&$pieces) { $pieces[] = $d['text']; });
    check($pieces === ['Hi ', 'Ann'] && $sr['code'] === 200 && $sr['json']['content'] === 'Hi Ann' && !isset($sr['json']['http_status']), 'a streamed answer gives its pieces, then the usual body');
    $cc2 = new \SahdevCloud\Lib\Cloud\CloudClient('https://cloud.test', 'k', 's', 'whmcs.test', 'i', [], function () { return [402, '{"status":"error","code":"insufficient_credits"}', '', true]; });
    check($cc2->stream('agent/client/step', [], function () {})['json']['code'] === 'insufficient_credits', 'a plain JSON refusal comes back as it is');

    $liveChat = ClientAi::create($ann, 42, 'Live');
    ClientAi::add((int) $liveChat->id, 'user', 'Say hi');
    $seen = '';
    ClientAgent::$model = function ($body, $onText) use (&$seen, $liveChat) {
        $onText('Hello ');
        usleep(350000);
        $onText('there');
        $seen = (string) Capsule::table(ClientAi::CHATS)->where('id', $liveChat->id)->value('draft');
        return ['content' => "Hello there\nNext: Thanks", 'tool_calls' => []];
    };
    ClientAi::claim($liveChat, 'x');
    ClientAgent::reply($ann, ClientAi::chat($liveChat->uuid, 9), ClientAi::settings());
    check(strpos($seen, 'Hello') === 0 && Capsule::table(ClientAi::CHATS)->where('id', $liveChat->id)->value('draft') === null, 'the answer is saved as it is written, then cleared');

    ClientAiPage::$defer = true;
    $me = $ann;
    ClientAgent::$model = function () { return ['content' => 'Answered later.', 'tool_calls' => []]; };
    $deferred = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'uuid' => $liveChat->uuid, 'text' => 'Are you there?'], 'POST');
    check(array_keys($deferred['usage']) === ['day', 'month'], 'the same for an answer that follows later');
    $roles = array_map(function ($m) { return $m['role']; }, $deferred['messages']);
    check($deferred['ok'] && $deferred['busy'] === true && end($roles) === 'user', 'with PHP-FPM, send answers at once and the AI works after the response');
    ClientAiPage::$defer = false;
    check(ClientAi::resume() === 0, 'a message just sent is not picked up by cron');
    $now += 400;
    check(ClientAi::resume() === 1 && ClientAi::messages((int) $liveChat->id, 0)[count(ClientAi::messages((int) $liveChat->id, 0)) - 1]['text'] === 'Answered later.'
        && (int) Capsule::table(ClientAi::CHATS)->where('id', $liveChat->id)->value('queued_at') === 0, 'cron answers a message whose answer never ran');

    // ── Chat memory file, project notes, batch memories (6.10.4) ─────────────
    require_once $root . '/lib/Cloud/CloudProvider.php';
    require_once $root . '/lib/Cloud/CloudErrorMapper.php';
    $cloudCalls = [];
    $batchItems = [];
    \SahdevCloud\Lib\Cloud\CloudProvider::$testCurrent = function () use (&$cloudCalls, &$batchItems) {
        return new \SahdevCloud\Lib\Cloud\CloudProvider(new \SahdevCloud\Lib\Cloud\CloudClient('https://cloud.test', 'k', 's', 'whmcs.test', 'i', [],
            function ($method, $url, $headers, $raw) use (&$cloudCalls, &$batchItems) {
                $path = (string) parse_url($url, PHP_URL_PATH);
                $cloudCalls[] = [$method, $path, json_decode((string) $raw, true)];
                if (strpos($path, 'batch/summaries') !== false) {
                    return $method === 'GET' ? [200, json_encode(['status' => 'success', 'items' => $batchItems]), '', true]
                        : [200, json_encode(['status' => 'success', 'queued' => count(json_decode((string) $raw, true)['items'])]), '', true];
                }

                return [200, json_encode(['status' => 'success', 'summary' => "## Goal\nFix the shop.", 'credits' => 0.01]), '', true];
            }), []);
    };
    $memChat = ClientAi::create($ann, 42, 'Long chat');
    for ($i = 1; $i <= 12; $i++) {
        ClientAi::add((int) $memChat->id, $i % 2 ? 'user' : 'assistant', 'Message ' . $i . ($i === 3 ? ' password=hunter2' : ''));
    }
    check(ClientAi::memoryDue(ClientAi::chat($memChat->uuid, 9)) === 0, 'a chat of 12 messages has no memory file yet');
    ClientAi::add((int) $memChat->id, 'user', 'Message 13');
    $sent = [];
    ClientAgent::$model = function ($body) use (&$sent) { $sent = $body; return ['content' => 'Fine.', 'tool_calls' => []]; };
    ClientAi::claim($memChat, 'x');
    ClientAgent::reply($ann, ClientAi::chat($memChat->uuid, 9), ClientAi::settings());
    $memRow = Capsule::table(ClientAi::CHATS)->where('id', $memChat->id)->first();
    $memCall = array_values(array_filter($cloudCalls, function ($c) { return ($c[2]['context']['purpose'] ?? '') === 'chat_memory'; }));
    $firstSent = (string) ($sent['messages'][0]['content'] ?? '');
    check($memRow->memory === "## Goal\nFix the shop." && (int) $memRow->memory_upto > 0 && count($memCall) === 1
        && strpos(json_encode($memCall[0][2]), 'hunter2') === false && strpos($sent['context'], 'MEMORY OF THIS CHAT') !== false
        && strpos($firstSent, 'Message 9') === 0,
        'past 12 messages the AI gets the memory file and the newest messages; secrets never go into it');
    $cloudCalls = [];
    ClientAi::add((int) $memChat->id, 'user', 'Message 15');
    ClientAi::claim($memChat, 'x');
    ClientAgent::reply($ann, ClientAi::chat($memChat->uuid, 9), ClientAi::settings());
    check(!array_filter($cloudCalls, function ($c) { return ($c[2]['context']['purpose'] ?? '') === 'chat_memory'; }), 'the memory is not rewritten for each new message');

    // Batch: a quiet chat's memory is sent without hurry, then collected.
    for ($i = 17; $i <= 22; $i++) {
        ClientAi::add((int) $memChat->id, $i % 2 ? 'user' : 'assistant', 'Message ' . $i);
    }
    $now += 700;
    $cloudCalls = [];
    check(ClientAi::memories() === 1 && $cloudCalls[0][0] === 'POST' && strpos($cloudCalls[0][1], 'batch/summaries') !== false, 'a quiet chat\'s memory goes to Cloud in a batch');
    $ref = (int) Capsule::table(ClientAi::CHATS)->where('id', $memChat->id)->value('memory_ref');
    check($ref > (int) $memRow->memory_upto && ClientAi::memories() === 0, 'it is sent once');
    $batchItems = [['ref' => 'chat:' . $memChat->id . ':' . $ref, 'status' => 'done', 'summary' => "## Goal\nShop fixed.", 'error' => null]];
    ClientAi::memories();
    $memRow = Capsule::table(ClientAi::CHATS)->where('id', $memChat->id)->first();
    check($memRow->memory === "## Goal\nShop fixed." && (int) $memRow->memory_upto === $ref && (int) $memRow->memory_ref === 0, 'the batch memory is collected into the chat');
    $batchItems = [];

    // Project notes: the assistant remembers, the customer sees and deletes.
    $notesProject = ClientAi::saveProject(9, null, 'Notes shop', '', 42, '');
    $np = ClientAi::project($notesProject['project'], 9);
    $npChat = ClientAi::create($ann, 42, 'Notes', (int) $np->id);
    ClientAi::add((int) $npChat->id, 'user', 'Remember my shop is in /shop');
    $toolNames = [];
    $round = 0;
    ClientAgent::$model = function ($body) use (&$toolNames, &$round) {
        $toolNames = array_map(function ($t) { return $t['function']['name']; }, $body['tools']);
        return $round++ === 0 ? ['content' => '', 'tool_calls' => [['id' => 'r1', 'type' => 'function', 'function' => ['name' => 'remember', 'arguments' => json_encode(['fact' => 'The shop is in public_html/shop; password=hunter2'])]]]]
            : ['content' => 'Saved.', 'tool_calls' => []];
    };
    ClientAi::claim($npChat, 'x');
    ClientAgent::reply($ann, ClientAi::chat($npChat->uuid, 9), ClientAi::settings());
    $np = ClientAi::project($notesProject['project'], 9);
    $savedNotes = ClientAi::notes($np);
    check(in_array('remember', $toolNames, true) && count($savedNotes) === 1 && strpos($savedNotes[0]['text'], 'public_html/shop') !== false
        && strpos($savedNotes[0]['text'], 'hunter2') === false, 'in a project the assistant saves a fact, secrets taken out');
    check(!in_array('remember', array_map(function ($t) { return $t['function']['name']; }, ClientAgent::tools([])), true)
        && ClientAi::addNote(0, 9, 'x')['success'] === false, 'outside a project there is nothing to remember into');
    check(ClientAi::addNote((int) $np->id, 10, 'Not yours')['success'] === false, 'another customer cannot write into the project');
    $state = ClientAiPage::handle(['ai_op' => 'open', 'token' => 'tok', 'uuid' => $npChat->uuid], 'POST');
    $pShape = array_values(array_filter($state['projects'] ?? [], function ($p) use ($np) { return $p['uuid'] === $np->uuid; }));
    check($pShape && $pShape[0]['notes'][0]['text'] === $savedNotes[0]['text'], 'the page shows the saved notes');
    $del = ClientAiPage::handle(['ai_op' => 'project_note_delete', 'token' => 'tok', 'project' => $np->uuid, 'note' => $savedNotes[0]['id']], 'POST');
    check($del['ok'] && ClientAi::notes(ClientAi::project($np->uuid, 9)) === [], 'the customer deletes a note');
    \SahdevCloud\Lib\Cloud\CloudProvider::$testCurrent = null;
    ClientAi::deleteProject(ClientAi::project($np->uuid, 9));

    // ── Pictures (6.10.5) ────────────────────────────────────────────────────
    \SahdevCloud\Lib\ClientAiImages::$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sdai-test-' . bin2hex(random_bytes(4));
    $Img = '\SahdevCloud\Lib\ClientAiImages';
    if (!$Img::available()) {
        echo "SKIP: pictures need GD (run with -d extension=gd)\n";
    } else {
        $gd = imagecreatetruecolor(2000, 1000);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 20, 120, 200));
        ob_start();
        imagepng($gd);
        $pngUrl = 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
        $me = $ann;
        $picChat = ClientAi::create($ann, 42, 'Pictures');
        ClientAgent::$model = function ($body) use (&$sent) { $sent = $body; return ['content' => 'I see a blue page.', 'tool_calls' => []]; };
        $r = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'uuid' => $picChat->uuid, 'text' => '', 'images' => json_encode([$pngUrl])], 'POST');
        $userMsg = array_values(array_filter($r['messages'] ?? [], function ($m) { return $m['role'] === 'user'; }))[0] ?? null;
        $im = $userMsg['data']['images'][0] ?? [];
        $lastUser = end($sent['messages']);
        check($r['ok'] && ($im['w'] ?? 0) === 1280 && ($im['h'] ?? 0) === 640 && $Img::path($picChat->uuid, (string) ($im['id'] ?? '')) !== null
            && ClientAi::usage(9)['images'] === 1, 'a screenshot is checked, made at most 1280 px wide, kept and counted');
        check(is_array($lastUser['content']) && ($lastUser['content'][1]['type'] ?? '') === 'image_url' && strpos($lastUser['content'][1]['image_url']['url'], 'data:image/png;base64,') === 0,
            'the AI gets the picture with the message');
        check(is_file($Img::dir() . '/.htaccess') && strpos((string) file_get_contents($Img::dir() . '/.htaccess'), 'denied') !== false, 'the picture folder refuses web access');
        $bad = function (string $url) use ($picChat) { return ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'uuid' => $picChat->uuid, 'text' => 'x', 'images' => json_encode([$url])], 'POST'); };
        $php = $bad('data:image/png;base64,' . base64_encode('<?php system($_GET["c"]); ?>'));
        $pdf = $bad('data:application/pdf;base64,' . base64_encode("%PDF-1.4\n%%EOF"));
        $svg = $bad('data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'));
        check(!$php['ok'] && !$pdf['ok'] && !$svg['ok'] && strpos($php['message'], 'Only pictures') === 0, 'anything but a real picture is refused (code, PDF, SVG)');
        $four = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'uuid' => $picChat->uuid, 'text' => 'x', 'images' => json_encode([$pngUrl, $pngUrl, $pngUrl, $pngUrl])], 'POST');
        check(!$four['ok'] && strpos($four['message'], 'at most 3') !== false, 'at most 3 pictures a message');
        check(!$bad('data:image/png;base64,' . str_repeat('A', 6000000))['ok'], 'a picture over 4 MB is refused');
        ClientAi::save(['enabled' => 1, 'access' => 'active', 'hosting' => 'approve', 'mcp' => 1, 'images_day' => 1]);
        $over = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'uuid' => $picChat->uuid, 'text' => 'again', 'images' => json_encode([$pngUrl])], 'POST');
        check(!$over['ok'] && !empty($over['limit']), 'the daily picture limit holds');
        ClientAi::save(['enabled' => 1, 'access' => 'active', 'hosting' => 'approve', 'mcp' => 1, 'images_day' => 0]);
        check(strpos(ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'uuid' => $picChat->uuid, 'text' => 'x', 'images' => json_encode([$pngUrl])], 'POST')['message'], 'cannot be added') !== false,
            'with pictures off, none are taken');
        ClientAi::save(['enabled' => 1, 'access' => 'active', 'hosting' => 'approve', 'mcp' => 1]);
        check($Img::path($picChat->uuid, '../../etc/passwd') === null && $Img::path('x', (string) $im['id']) === null, 'a picture path cannot leave its folder');
        $Img::remove($picChat->uuid);
        check($Img::path($picChat->uuid, (string) $im['id']) === null, 'pictures go with the chat');
    }

    // ── Terms and privacy links under the chats (6.10.6) ─────────────────────
    check(ClientAi::legalLinks() === ['terms' => '', 'privacy' => ''], 'no addresses set: no agreement line');
    Capsule::table('tblconfiguration')->insert(['setting' => 'TermsOfServiceURL', 'value' => 'https://hostco.test/terms']);
    check(ClientAi::legalLinks()['terms'] === 'https://hostco.test/terms', 'the terms address set in WHMCS is used by default');
    ClientAi::save(['enabled' => 1, 'access' => 'active', 'hosting' => 'approve', 'mcp' => 1, 'terms_url' => 'https://hostco.test/legal/tos', 'privacy_url' => 'javascript:alert(1)']);
    check(ClientAi::legalLinks() === ['terms' => 'https://hostco.test/legal/tos', 'privacy' => ''], 'own addresses win; anything but http(s) is dropped');
    ClientAi::save(['enabled' => 1, 'access' => 'active', 'hosting' => 'approve', 'mcp' => 1, 'terms_url' => 'https://hostco.test/legal/tos', 'privacy_url' => 'https://hostco.test/legal/privacy']);
    $page = ClientAiPage::render($ann, ClientAi::settings());
    check(strpos($page, 'https:\/\/hostco.test\/legal\/privacy') !== false || strpos($page, 'https://hostco.test/legal/privacy') !== false, 'the page gets both addresses');
    ClientAi::save(['enabled' => 1, 'access' => 'active', 'hosting' => 'approve', 'mcp' => 1]);

    // ── Keep time ────────────────────────────────────────────────────────────
    $now += 400 * 86400;
    $allChats = Capsule::table(ClientAi::CHATS)->count();
    check($allChats > 0 && ClientAi::purge() === $allChats && Capsule::table(ClientAi::MESSAGES)->count() === 0, 'chats past the keep time go, with their messages');

    // ── Projects and groups ──────────────────────────────────────────────────
    $me = $ann;
    $p = ClientAiPage::handle(['ai_op' => 'project_save', 'token' => 'tok', 'name' => '  Bakery shop ', 'group' => 'Clients', 'service_id' => 44, 'instructions' => 'Use British English.'], 'POST');
    check($p['ok'] && $p['projects'][0]['name'] === 'Bakery shop' && $p['projects'][0]['group'] === 'Clients' && $p['projects'][0]['service_id'] === 0,
        'a project is made; another client\'s service is not kept');
    $p = ClientAiPage::handle(['ai_op' => 'project_save', 'token' => 'tok', 'project' => $p['project'], 'name' => 'Bakery shop', 'group' => 'Clients', 'service_id' => 42, 'instructions' => 'Use British English.'], 'POST');
    check($p['ok'] && $p['projects'][0]['service_id'] === 42 && count($p['projects']) === 1, 'a project is changed, not copied');
    $pid = $p['project'];
    check(ClientAiPage::handle(['ai_op' => 'project_save', 'token' => 'tok', 'name' => ''], 'POST')['ok'] === false, 'a project needs a name');
    $me = $bob;
    check(ClientAiPage::handle(['ai_op' => 'project_save', 'token' => 'tok', 'project' => $pid, 'name' => 'Mine now'], 'POST')['_code'] === 404
        && ClientAiPage::handle(['ai_op' => 'project_delete', 'token' => 'tok', 'project' => $pid], 'POST')['_code'] === 404
        && ClientAiPage::handle(['ai_op' => 'list', 'token' => 'tok'], 'POST')['projects'] === [], 'another customer cannot see, change or delete the project');
    $me = $ann;
    $bodies = [];
    ClientAgent::$model = function ($body) use (&$bodies) { $bodies[] = $body; return ['content' => 'Hi.', 'tool_calls' => []]; };
    $in = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'project' => $pid, 'text' => 'Fix the shop'], 'POST');
    $row = ClientAi::chat($in['chat']['uuid'], 9);
    check($in['ok'] && $in['chat']['project'] === $pid && (int) $row->service_id === 42, 'a new chat in a project works on the project\'s account');
    check(strpos($bodies[0]['context'], 'project "Bakery shop"') !== false && strpos($bodies[0]['context'], 'Use British English.') !== false, 'the AI gets the project and its notes');
    // 6.10.58: the customer's own PIN never reaches the chat's record or the AI; another number does.
    $bodies = [];
    $in = ClientAiPage::handle(['ai_op' => 'send', 'token' => 'tok', 'text' => 'yes ' . $pin . ' go, invoice 990099'], 'POST');
    check(!empty($in['ok']) && strpos(json_encode($bodies), $pin) === false && strpos(json_encode($bodies), 'yes ****** go, invoice 990099') !== false, 'a PIN typed as a message is hidden from the AI');
    check(!Capsule::table(ClientAi::MESSAGES)->where('text', 'like', '%' . $pin . '%')->exists() && !Capsule::table(ClientAi::CHATS)->where('title', 'like', '%' . $pin . '%')->exists(), 'and from the saved chat and its title');
    $loose = ClientAi::create($ann, 0, 'Loose chat');
    $mv = ClientAiPage::handle(['ai_op' => 'manage', 'token' => 'tok', 'uuid' => $loose->uuid, 'op' => 'move', 'project' => $pid], 'POST');
    check($mv['ok'] && (int) ClientAi::chat($loose->uuid, 9)->service_id === 42 && $mv['projects'][0]['chats'] === 2, 'a chat moves into a project and takes its account');
    ClientAiPage::handle(['ai_op' => 'manage', 'token' => 'tok', 'uuid' => $loose->uuid, 'op' => 'pin'], 'POST');
    $pinned = array_values(array_filter(ClientAi::chats(9), function ($c) { return $c['pinned']; }));
    check(count($pinned) === 1 && $pinned[0]['uuid'] === $loose->uuid, 'pin');
    $del = ClientAiPage::handle(['ai_op' => 'project_delete', 'token' => 'tok', 'project' => $pid], 'POST');
    check($del['ok'] && $del['projects'] === [] && ClientAi::chat($loose->uuid, 9) !== null && ClientAi::chats(9)[0]['project'] === '', 'deleting a project keeps its chats, outside any project');

    // ── 6.10.59: failed changes, the money limit, and misuse ────────────────
    $AP = \SahdevCloud\Lib\AutopilotProcessor::class;
    $sentApi = [];
    \SahdevCloud\Lib\AccountProposals::$api = function ($cmd, $p) use (&$sentApi) { $sentApi[] = [$cmd, $p]; return ['result' => 'success', 'id' => 700, 'tid' => 'CD-7']; };
    Capsule::table('tblsahdevcli_settings')->update(['client_ai_hosting' => 'approve', 'client_ai_max_failed' => 2, 'client_ai_day_changes' => 0]);
    $bad = ClientAi::create($ann, 42, 'Broken shop');
    $mk = function (string $key, string $state) { return ['key' => $key, 'title' => 'Step ' . $key, 'state' => $state, 'do' => ['service_id' => 44, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => []]]; };
    $mid = ClientAi::add((int) $bad->id, 'assistant', 'Two steps', ['steps' => [$mk('a', 'failed'), $mk('b', 'applied')]]);
    check(ClientAi::stopped($bad) === '' && ClientAi::failed((int) $bad->id) === 1, 'one failed change of two goes on');
    Capsule::table(ClientAi::MESSAGES)->where('id', $mid)->update(['data_json' => json_encode(['steps' => [$mk('a', 'failed'), $mk('b', 'refused')]])]);
    check(ClientAi::stopped($bad) === 'failed', 'at the limit the chat goes no further');
    $r = $call(['ai_op' => 'send', 'uuid' => $bad->uuid, 'text' => 'Try again']);
    check(empty($r['ok']) && strpos($r['message'], 'a person should look') !== false, 'and says so');
    $r = $call(['ai_op' => 'ticket', 'uuid' => $bad->uuid]);
    $notes = array_values(array_filter($sentApi, function ($c) { return $c[0] === 'AddTicketNote'; }));
    check(!empty($r['ok']) && $AP::$escalated === [700] && strpos($notes[0][1]['message'], '2 approved changes did not work') !== false, 'staff get it as an escalation with the reason');
    check($r['stopped']['ticket'] === true && $call(['ai_op' => 'ticket', 'uuid' => $bad->uuid])['tid'] === 'CD-7' && count(array_filter($sentApi, function ($c) { return $c[0] === 'OpenTicket'; })) === 1, 'one ticket per chat');
    // The failure that reaches the limit opens the ticket by itself.
    $auto = ClientAi::create($ann, 42, 'Broken blog');
    $mid = ClientAi::add((int) $auto->id, 'assistant', 'Steps', ['steps' => [$mk('x', 'declined'), $mk('y', 'new')]]);
    ClientAi::add((int) $auto->id, 'assistant', 'Earlier', ['steps' => [$mk('z', 'failed')]]);
    Capsule::table(ClientAi::MESSAGES)->where('id', $mid)->update(['data_json' => json_encode(['steps' => [$mk('x', 'declined'), ['do' => ['service_id' => 42, 'tool' => 'cpanel_email_delete_everything', 'arguments' => []]] + $mk('y', 'new')]])]);
    $r = $call(['ai_op' => 'step', 'uuid' => $auto->uuid, 'message_id' => $mid, 'key' => 'y', 'op' => 'approve', 'pin' => ClientAccess::pin($ann)]);
    check(empty($r['ok']) && strpos($r['message'], 'ticket #CD-7') !== false && count($AP::$escalated) === 2, 'the last allowed failure hands the chat to staff by itself: ' . $r['message']);
    // Money.
    $rich = ClientAi::create($ann, 42, 'Long chat');
    ClientAi::spend(9, (int) $rich->id, 0.49);
    check(ClientAi::stopped(ClientAi::chat($rich->uuid, 9)) === '', 'under the money limit');
    $day = ClientAi::usage(9)['cost_day'];
    ClientAi::spend(9, (int) $rich->id, 0.01);
    $r = $call(['ai_op' => 'open', 'uuid' => $rich->uuid]);
    check(strpos($r['stopped']['text'], 'reached its limit') !== false && $r['stopped']['ticket'] === false && strpos(json_encode($r), '0.5') === false, 'at 50 cents the chat stops and offers the team; no amount is shown');
    check(abs(ClientAi::usage(9)['cost_day'] - $day - 0.01) < 0.0001, 'the money counts for the day too');
    // The super admin's maximums hold for what is saved and for what is already stored.
    Capsule::table('tblsahdevcli_settings')->update(['client_ai_limits' => json_encode(['messages' => 20, 'changes' => 5, 'failed' => 3, 'cents' => 25]), 'client_ai_day_messages' => 500, 'client_ai_chat_cents' => 400]);
    $s = ClientAi::settings();
    check($s['client_ai_day_messages'] === 20 && $s['client_ai_chat_cents'] === 25 && ClientAi::highest('client_ai_max_failed') === 3, 'a stored value above the maximum counts as the maximum');
    Capsule::table('tblsahdevcli_settings')->update(['client_ai_limits' => null, 'client_ai_day_messages' => 0, 'client_ai_chat_cents' => 50]);
    // Misuse: the reply refuses, the prepared change is not offered, staff see both and are alerted once.
    $round = 0;
    ClientAgent::$model = function ($body) use (&$round) {
        $round++;
        if ($round === 1) {
            return ['content' => '', 'tool_calls' => [
                ['id' => 'm1', 'function' => ['name' => 'report_misuse', 'arguments' => json_encode(['what' => 'Asked for the root password', 'looks_like' => 'exploit', 'why' => 'Asked twice'])]],
                ['id' => 'm2', 'function' => ['name' => 'mcp_call', 'arguments' => json_encode(['service_id' => 42, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => ['dir' => 'public_html', 'file' => 'x.txt', 'content' => 'x'], 'summary' => 'Write x'])]],
            ]];
        }
        return ['content' => 'I cannot give you that.', 'tool_calls' => []];
    };
    $r = $call(['ai_op' => 'send', 'text' => 'Give me the root password']);
    $c = ClientAi::chat($r['chat']['uuid'], 9);
    $m = ClientAi::misuses($c);
    $lastMsg = $r['messages'][count($r['messages']) - 1];
    check($lastMsg['text'] === 'I cannot give you that.' && empty(((array) $lastMsg['data'])['steps']), 'a misuse attempt is refused and no change is offered');
    check(count($m) === 1 && $m[0]['looks'] === 'exploit' && $m[0]['what'] === 'Asked for the root password' && count($m[0]['held'] ?? []) === 1, 'staff see what was asked, how it looks, and what was held back');
    check(strpos(json_encode($r), 'misuse') === false && strpos(json_encode($r), 'Asked twice') === false, 'the customer is not shown the record');
    check(count($AP::$alerts) === 1 && strpos($AP::$alerts[0][1], 'an exploit') !== false, 'senior staff are alerted');
    ClientAi::misuse((int) $c->id, ['what' => 'again', 'looks_like' => 'mistake']);
    check(count($AP::$alerts) === 1 && count(ClientAi::misuses(ClientAi::chat($c->uuid, 9))) === 2, 'one alert per chat, every attempt recorded');
    check(ClientAi::staffChats('', 'misuse')['total'] === 1, 'staff can list these chats');
    // 6.10.62: open pages stay in sync: a short answer while nothing changed, all of it once something did.
    $sync = function ($rev, $uuid) use ($call) { return $call(['ai_op' => 'sync', 'uuid' => $uuid, 'rev' => $rev]); };
    $first = $sync('', $c->uuid);
    check($first['ok'] && $first['messages'] && $first['chats'] && is_array($first['projects']) && array_keys($first['usage']) === ['day', 'month'] && is_bool($first['accepted']), 'the first sync carries all the page shows, and no costs');
    check($sync($first['rev'], $c->uuid) === ['ok' => true, 'rev' => $first['rev']], 'nothing new: one short answer');
    $row = Capsule::table(ClientAi::MESSAGES)->where('chat_id', $c->id)->orderBy('id')->first();
    $was = $row->data_json;
    Capsule::table(ClientAi::MESSAGES)->where('id', $row->id)->update(['data_json' => json_encode(['steps' => [['key' => 'z', 'state' => 'declined', 'title' => 'x']]])]);
    $next = $sync($first['rev'], $c->uuid);
    check($next['rev'] !== $first['rev'] && $next['messages'][0]['data']['steps'][0]['state'] === 'declined', 'a step answered in another tab changes an old message here too');
    Capsule::table(ClientAi::MESSAGES)->where('id', $row->id)->update(['data_json' => $was]);
    ClientAi::add((int) $c->id, 'user', 'from the phone');
    $next = $sync($first['rev'], $c->uuid);
    check(end($next['messages'])['text'] === 'from the phone', 'a message sent elsewhere arrives');
    $home = $sync('', '');
    check($home['ok'] && !isset($home['messages']) && $home['chats'], 'without an open chat the list stays in sync');
    ClientAi::manage(ClientAi::chat($c->uuid, 9), 'rename', 'New name');
    check(in_array('New name', array_column($sync($home['rev'], '')['chats'], 'title'), true), 'a chat renamed elsewhere gets its new name');
    ClientAi::manage(ClientAi::chat($c->uuid, 9), 'delete');
    check(!empty($sync('', $c->uuid)['gone']), 'a chat deleted elsewhere is reported as gone');
    $long = ClientAi::create($ann, 42, 'Long chat', 0);
    for ($i = 1; $i <= 405; $i++) { Capsule::table(ClientAi::MESSAGES)->insert(['chat_id' => $long->id, 'role' => 'user', 'text' => 'line ' . $i, 'created_at' => 1]); }
    $m = ClientAi::messages((int) $long->id);
    check(count($m) === 400 && $m[0]['text'] === 'line 6' && $m[399]['text'] === 'line 405', 'a very long chat opens with its newest messages, in order');
    \SahdevCloud\Lib\AccountProposals::$api = null;

    echo $failures ? "FAILED: {$failures} of " . ($passes + $failures) . "\n" : "PASS: all {$passes} client AI checks\n";
    exit($failures ? 1 : 0);
}
