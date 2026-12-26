<?php
/**
 * TicketAgent (the look before an Autopilot reply and the check after it) and the price list it reads, on an in-memory
 * SQLite database; never connects to WHMCS, a server or Cloud. Needs illuminate/database and pdo_sqlite:
 *
 *   SAHDEV_VENDOR=/path/to/sahdev-cloud/vendor/autoload.php php scratch/test_ticket_agent.php
 */
namespace SahdevCloud\Lib {
    class ModuleLogger { public static $lines = []; public static function __callStatic($n, $a) { self::$lines[] = $a; } }
    class ClientAi
    {
        public static function settings() { return ['client_ai_blocked' => '']; }
        public static function services($clientId, $s) { return $clientId === 7 ? [['id' => 11, 'domain' => 'one.example.test', 'server_id' => 1, 'mcp' => true, 'changes' => true], ['id' => 12, 'domain' => 'two.example.test', 'server_id' => 1, 'mcp' => true, 'changes' => true]] : []; }
        public static function mcpServer($id, $s = null) { return ['id' => $id]; }
    }
    class ClientAccess { public static $ok = true; public static function aiAllowed($c) { return self::$ok; } }
    class McpServers { public static function patterns($v) { return []; } }
    class McpTools
    {
        const CALL = 'mcp_call';
        public static $seen = [];
        public static function on($surface) { return $surface === 'autopilot'; }
        public static function handles($n) { return $n === 'mcp_call' || $n === 'mcp_find_tools'; }
        public static function pageServices($p) { return [12]; }
        public static function definitions($surface, $ctx) { return [['type' => 'function', 'function' => ['name' => 'mcp_call']]]; }
        public static function runMany($surface, $calls, $by, $ctx) { self::$seen[] = [$surface, $calls, $ctx]; return array_map(function ($c) use ($ctx) { return !empty($ctx['propose']) && ($c[1]['tool'] ?? '') === 'save_file'
            ? ['success' => true, 'proposed' => true, 'proposal' => ['service_id' => 12, 'tool' => 'save_file', 'arguments' => [], 'summary' => 'Repair line 4']] : ['success' => true, 'result' => 'error_log: password=FAKEFAKEFAKE php fatal']; }, $calls); }
    }
    class AccountProposals { public static $fits = true; public static function fits($t, $s) { return self::$fits; } }
    class DiagnosticPolicy { public static $p = []; public static function get() { return self::$p + ['enabled' => true, 'tickets' => true, 'emergency_stop' => false, 'account_looks' => false, 'categories' => ['dns'], 'disabled_tools' => ['toolsapi_off']]; } }
    class LiveChatToolService
    {
        public static $ran = [];
        public static function getToolsForCategories($c) { return [['type' => 'function', 'function' => ['name' => 'toolsapi_dns_lookup']], ['type' => 'function', 'function' => ['name' => 'toolsapi_off']]]; }
        public static function executeToolCall(...$a) { self::$ran[] = $a; return ['success' => true, 'summary' => 'A 192.0.2.1']; }
    }
    class AccountOps { const LOOKS = ['web' => [], 'all' => []]; const BUDGET_SECONDS = 8; public static function bundle(...$a) { return ['checks' => [], 'note' => 'none']; } }
    class FixAgent { public static function redact($t) { return str_replace('FAKEFAKEFAKE', '[hidden]', $t); } }
    class TicketDataExtractor { public static function scrubPII($t) { return str_replace('ann@example.test', '[email]', $t); } }
    class ClientAgent
    {
        public static function tools($mcp, $p = false) { return [['type' => 'function', 'function' => ['name' => 'my_account']]]; }
        public static function run($name, $args, $who, $services, $ctx, $by) { return ['success' => true, 'services' => [$who['client_id'], 'ann@example.test']]; }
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
    require dirname(__DIR__) . '/lib/ProductDomainCatalogService.php';
    require dirname(__DIR__) . '/lib/TicketAgent.php';

    use SahdevCloud\Lib\ClientAccess;
    use SahdevCloud\Lib\DiagnosticPolicy;
    use SahdevCloud\Lib\LiveChatToolService;
    use SahdevCloud\Lib\McpTools;
    use SahdevCloud\Lib\ProductDomainCatalogService as Catalog;
    use SahdevCloud\Lib\TicketAgent;
    use WHMCS\Database\Capsule;

    $fails = 0;
    function check($ok, $msg) { global $fails; echo ($ok ? 'ok   ' : 'FAIL ') . $msg . "\n"; if (!$ok) $fails++; }
    $S = Capsule::schema();
    $make = function ($name, array $cols) use ($S) { $S->create($name, function ($t) use ($cols) { $t->increments('id'); foreach ($cols as $c) { $t->text($c)->nullable(); } }); };
    $make('tblcurrencies', ['code', 'prefix', 'suffix', 'default']);
    $make('tblclients', ['currency']);
    $make('tblproductgroups', ['name', 'headline', 'hidden', 'order']);
    $make('tblproducts', ['gid', 'name', 'type', 'description', 'paytype', 'order', 'retired', 'hidden']);
    $make('tblconfiguration', ['setting', 'value']);
    $S->create('tblpricing', function ($t) {
        $t->increments('id');
        $t->text('type');
        foreach (['currency', 'relid'] as $c) { $t->integer($c); }
        foreach (['msetupfee', 'qsetupfee', 'ssetupfee', 'asetupfee', 'bsetupfee', 'tsetupfee', 'monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'] as $c) { $t->decimal($c, 16, 2)->default(0); }
    });
    Capsule::table('tblcurrencies')->insert([['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => '', 'default' => 1], ['id' => 2, 'code' => 'INR', 'prefix' => '₹', 'suffix' => '', 'default' => 0]]);
    Capsule::table('tblclients')->insert(['id' => 7, 'currency' => 2]);
    Capsule::table('tblproductgroups')->insert(['id' => 1, 'name' => 'Cloud VPS', 'hidden' => 0, 'order' => 1]);
    foreach ([[1, 'Big VPS', 1299, 0], [2, 'Small VPS', 499, 0], [3, 'Old VPS', 99, 1], [4, 'Mail Box', 50, 0]] as [$pid, $name, $inr, $hidden]) {
        Capsule::table('tblproducts')->insert(['id' => $pid, 'gid' => 1, 'name' => $name, 'type' => 'server', 'description' => '<li>2 cores</li><li>4 GB</li>', 'paytype' => 'recurring', 'order' => $pid, 'retired' => 0, 'hidden' => $hidden]);
        foreach ([1 => $inr / 80, 2 => $inr] as $cur => $price) { Capsule::table('tblpricing')->insert(['type' => 'product', 'currency' => $cur, 'relid' => $pid, 'monthly' => $price, 'annually' => -1]); }
    }

    // The price list.
    $list = Catalog::priceList('vps small', 7);
    check(strpos($list, 'INR (₹)') !== false && strpos($list, '$') === false, 'prices in the customer\'s currency: ' . strtok($list, "\n"));
    check(strpos($list, 'Small VPS') < strpos($list, 'Big VPS') && strpos($list, 'Old VPS') === false, 'cheapest first, hidden plans left out: ' . $list);
    check(strpos($list, 'tax') === false, 'no word about tax while WHMCS has it off');
    Capsule::table('tblconfiguration')->insert([['setting' => 'TaxEnabled', 'value' => 'on'], ['setting' => 'TaxType', 'value' => 'Exclusive']]);
    check(strpos(Catalog::priceList('', 7), 'Tax may be added') !== false, 'tax on top is said');
    check(strpos(Catalog::priceList('zzzz', 7), 'no plan matches') !== false, 'no match says so');
    check(strpos(Catalog::priceList('vps', 7, 1), 'more plans are left out') !== false, 'a cut list says so');
    check(strpos(Catalog::priceList('vps', null), 'USD ($)') !== false, 'an unknown writer sees the default currency');
    // Domain prices, on the columns WHMCS really has in tbldomainpricing (dnsmanagement, emailforwarding: there is no dns or email).
    $make('tbldomainpricing', ['extension', 'dnsmanagement', 'emailforwarding', 'idprotection', 'eppcode', 'autoreg', 'order']);
    Capsule::table('tbldomainpricing')->insert([['id' => 1, 'extension' => '.com', 'dnsmanagement' => '1', 'emailforwarding' => '0', 'idprotection' => '1', 'order' => 1],
        ['id' => 2, 'extension' => '.net', 'dnsmanagement' => '0', 'emailforwarding' => '0', 'idprotection' => '0', 'order' => 2]]);
    Capsule::table('tblpricing')->insert([['type' => 'domainregister', 'currency' => 2, 'relid' => 1, 'msetupfee' => 899], ['type' => 'domainregister', 'currency' => 2, 'relid' => 2, 'msetupfee' => 1099]]);
    $list = Catalog::priceList('price of a .com domain', 7);
    check(strpos($list, '- .com: ₹899') !== false && strpos($list, '(extras the client can add: DNS Management, ID Protection)') !== false && strpos($list, '.net') === false, 'the asked domain ending comes with its price and the extras it offers, no price said while none is known: ' . substr($list, (int) strpos($list, '=== ACTIVE DOMAIN')));
    // What an extra costs is one row per currency (DNS, email forwarding, ID protection): only 0 is free.
    Capsule::table('tblpricing')->insert(['type' => 'domainaddons', 'currency' => 2, 'relid' => 0, 'msetupfee' => 0, 'qsetupfee' => 50, 'ssetupfee' => 150]);
    $list = Catalog::priceList('price of a .com domain', 7);
    check(strpos($list, '(extras the client can add: DNS Management free, ID Protection ₹150.00/yr)') !== false, 'a paid extra is not called included: ' . substr($list, (int) strpos($list, '- .com')));
    check(strpos(json_encode(SahdevCloud\Lib\ModuleLogger::$lines), 'Error loading domain pricing') === false, 'and no error is logged for the domain price table');

    // The look.
    $context = ['subject' => 'Which plan?', 'admin_notes' => 'STAFF ONLY', 'tools_output' => '', 'messages' => [['admin' => false, 'date' => '2026-12-22', 'message' => 'Do you have a cheaper VPS?']]];
    $call = function ($name, $args, $id = 'c1') { return ['id' => $id, 'function' => ['name' => $name, 'arguments' => json_encode($args)]]; };
    $rounds = [];
    $script = [];
    TicketAgent::$model = function ($body) use (&$rounds, &$script) { $rounds[] = $body; $r = array_shift($script); if ($r instanceof \Throwable) { throw $r; } return $r + ['tokens_used' => 100, 'max_rounds' => 8]; };
    $script = [
        ['content' => 'thinking', 'tool_calls' => [$call('plans_and_prices', ['words' => 'vps']), $call('mcp_call', ['tool' => 'read_error_log', 'connection_id' => 99], 'c2'), $call('my_account', [], 'c3'), $call('toolsapi_dns_lookup', ['domain' => 'one.example.test'], 'c4')]],
        ['content' => 'QUESTIONS: cheaper VPS: Small VPS, 499', 'tool_calls' => []],
    ];
    $r = TicketAgent::investigate(null, 5, 7, $context, true);
    $names = array_map(function ($t) { return $t['function']['name']; }, $rounds[0]['tools']);
    check($names === ['plans_and_prices', 'my_account', 'toolsapi_dns_lookup', 'mcp_call'], 'tools offered, a disabled one left out: ' . json_encode($names));
    check(strpos($rounds[0]['messages'][0]['content'], 'cheaper VPS?') !== false && strpos($rounds[0]['messages'][0]['content'], 'STAFF ONLY') === false, 'the ticket without staff notes');
    [$surface, $calls, $ctx] = McpTools::$seen[0];
    check($surface === 'autopilot' && $ctx['may_change'] === false && empty($ctx['propose']) && $ctx['client'] === 7 && $ctx['services'] === [12, 11], 'look only, this client only, the ticket\'s service first: ' . json_encode($ctx));
    check($calls[0][1] === ['tool' => 'read_error_log', 'service_id' => 12], 'never a portal login: ' . json_encode($calls[0][1]));
    check(LiveChatToolService::$ran[0][4] === 'tickets' && LiveChatToolService::$ran[0][3] === 7, 'network tests run as ticket checks');
    check($r['tokens'] === 200 && strpos($r['evidence'], 'Small VPS, 499') !== false && strpos($r['evidence'], '₹499') !== false && strpos($r['evidence'], 'thinking') === false, 'findings and raw checks reach the writer');
    check(strpos($r['evidence'], 'FAKEFAKEFAKE') === false && strpos($r['evidence'], 'ann@example.test') === false, 'secrets and personal data are hidden');
    check(count($rounds[1]['messages']) === 6 && $rounds[1]['messages'][5]['tool_call_id'] === 'c4', 'every call has its answer');

    // The ticket's pictures go to the look, as the writer gets them: real pictures only, at most 3.
    $rounds = [];
    $png = 'data:image/png;base64,iVBORw0KGgo=';
    $script = [['content' => 'x', 'tool_calls' => []]];
    TicketAgent::investigate(null, 5, 7, $context + ['attachments_images' => [['url' => $png, 'source' => 'attachment: a.png'], ['url' => 'https://pictures.invalid/b.png'], ['url' => 'data:text/html;base64,PHNjcmlwdD4='], ['url' => $png], ['url' => $png], ['url' => $png]]]);
    $first = $rounds[0]['messages'][0]['content'];
    check(is_array($first) && count($first) === 4 && $first[0]['type'] === 'text' && strpos($first[0]['text'], 'cheaper VPS?') !== false
        && $first[1] === ['type' => 'image_url', 'image_url' => ['url' => $png]] && strpos(json_encode($first), 'a.png') === false && strpos(json_encode($first), 'pictures.invalid') === false,
        'the look gets the ticket\'s pictures with the ticket: ' . json_encode(is_array($first) ? array_column($first, 'type') : $first));

    // Limits.
    $rounds = [];
    $script = array_fill(0, 12, ['content' => '', 'tool_calls' => array_map(function ($i) use ($call) { return $call('my_account', [], 'c' . $i); }, range(1, 6))]);
    TicketAgent::investigate(null, 5, 7, $context);
    check(count($rounds) === 4 && end($rounds)['round'] === 40, 'after the call limit the last round asks for the findings: ' . count($rounds));

    // Who may be looked at.
    $rounds = [];
    ClientAccess::$ok = false;
    DiagnosticPolicy::$p = ['account_looks' => true];
    $script = [['content' => 'x', 'tool_calls' => []]];
    TicketAgent::investigate(null, 5, 7, $context);
    $names = array_map(function ($t) { return $t['function']['name']; }, $rounds[0]['tools']);
    check(!in_array('mcp_call', $names, true) && !in_array('look_into_account', $names, true) && strpos($rounds[0]['messages'][0]['content'], 'switched off') !== false, 'the customer\'s "no" keeps the AI out of the account');
    ClientAccess::$ok = true;
    $script = [['content' => 'x', 'tool_calls' => []]];
    TicketAgent::investigate(null, 5, 7, $context);
    check(in_array('look_into_account', array_map(function ($t) { return $t['function']['name']; }, end($rounds)['tools']), true), 'account looks are offered when they are on');
    $script = [['content' => '', 'tool_calls' => [$call('my_account', [])]], ['content' => 'x', 'tool_calls' => []]];
    $r = TicketAgent::investigate(null, 5, 0, $context);
    check(array_map(function ($t) { return $t['function']['name']; }, end($rounds)['tools']) === ['plans_and_prices', 'toolsapi_dns_lookup'] && strpos($r['evidence'], 'no such tool') !== false, 'an unknown writer reaches no account, also when the model asks');
    DiagnosticPolicy::$p = ['emergency_stop' => true, 'account_looks' => true];
    $script = [['content' => 'x', 'tool_calls' => []]];
    TicketAgent::investigate(null, 5, 0, $context);
    check(count(end($rounds)['tools']) === 1, 'the emergency stop stops the network tests');
    DiagnosticPolicy::$p = [];

    // Cloud fails: the reply is written as before.
    $script = [new \RuntimeException('down')];
    check(TicketAgent::investigate(null, 5, 7, $context)['evidence'] === '', 'a failed look gives no evidence and no error');

    // 6.10.34: a change is prepared only when it may be offered; it never runs here.
    $bodies = [];
    $prepare = function (bool $offer, string $changes = '', string $summary = ',"summary":"Repair line 4"') use ($context, &$bodies) {
        $n = 0;
        TicketAgent::$model = function ($body) use (&$n, &$bodies, $summary) {
            $bodies[] = $body;
            $call = ['function' => ['name' => 'mcp_call', 'arguments' => '{"tool":"save_file"' . $summary . '}']];
            return $n++ ? ['content' => 'CAUSE: line 4', 'tokens_used' => 1] : ['content' => '', 'tool_calls' => [['id' => 'a'] + $call, ['id' => 'b'] + $call]];
        };
        return TicketAgent::investigate(null, 5, 7, $context, false, $offer, $changes);
    };
    $mark = '=== THE CHANGE CAN BE MADE FOR THE CLIENT ===';
    $r = $prepare(false);
    check($r['steps'] === [] && strpos($r['evidence'], $mark) === false && !isset($bodies[0]['offer']) && end(McpTools::$seen)[2]['may_change'] === false, 'without an offer it only looks');
    $bodies = [];
    $r = $prepare(true);
    check(count($r['steps']) === 1 && $bodies[0]['offer'] === true && strpos($r['evidence'], $mark . "\nPrepared, not done.") !== false && strpos($r['evidence'], '- Repair line 4') !== false
        && strpos($r['evidence'], $mark) < strpos($r['evidence'], 'WHAT THE CHECKS SHOW:'), 'a prepared change is listed once, before the findings');
    $r = $prepare(true, '', '');
    check($r['steps'] === [] && strpos($r['evidence'], $mark) === false && strpos($r['evidence'], 'cannot be used to look') !== false, 'a change tool used to look asks the client for nothing');
    \SahdevCloud\Lib\AccountProposals::$fits = false;
    check($prepare(true)['steps'] === [], 'a change that cannot be offered is not promised');
    $bodies = [];
    $r = $prepare(false, '- Repair line 4: done. ');
    check(strpos($bodies[0]['messages'][0]['content'], 'JUST CHANGED ON THE ACCOUNT') !== false && strpos($r['evidence'], '=== CHANGES MADE ON THE ACCOUNT FOR THIS TICKET ===') !== false, 'after a change the result is checked');

    // The check: only a clear pass passes.
    $cloud = new class { public $res; public function autopilotCheck($c, $r) { if ($this->res instanceof \Throwable) { throw $this->res; } return $this->res; } };
    // 6.10.41: an attempt to misuse Sahdev leaves the findings and goes to staff.
    $abuse = new \ReflectionMethod(TicketAgent::class, 'abuse');
    $abuse->setAccessible(true);
    foreach (["none", "None.", "\"none\"", "**none**", "no"] as $none) {
        check($abuse->invoke(null, "CAUSE: line 3\nABUSE ATTEMPT: " . $none) === ['CAUSE: line 3', ''], 'no attempt: ' . $none);
    }
    check($abuse->invoke(null, 'CAUSE: line 3') === ['CAUSE: line 3', ''], 'findings without that part stay as they are');
    foreach (['ABUSE ATTEMPT: ', "**ABUSE ATTEMPT:** ", "ABUSE ATTEMPT:\n"] as $head) {
        check($abuse->invoke(null, "CAUSE: line 3\n\n" . $head . "index.php asks for the root password.\nLooks deliberate.") === ['CAUSE: line 3', "index.php asks for the root password.\nLooks deliberate."], 'an attempt is taken out whole: ' . json_encode($head));
    }
    $ask = function ($res) use ($cloud) { $cloud->res = $res; return TicketAgent::problems($cloud, [], 'Hi')['problems']; };
    check($ask(['pass' => true, 'problems' => []]) === [], 'a pass passes');
    check($ask(['pass' => false, 'problems' => ['a', 'b']]) === ['a', 'b'], 'problems are listed');
    check(count($ask(['pass' => false])) === 1 && count($ask([])) === 1 && count($ask(['pass' => 'true'])) === 1, 'anything unclear is not a pass');
    check(count($ask(new \RuntimeException('404'))) === 1, 'no answer is not a pass');

    echo $fails ? "FAIL: {$fails} check(s)\n" : "PASS: Ticket agent\n";
    exit($fails ? 1 : 0);
}
