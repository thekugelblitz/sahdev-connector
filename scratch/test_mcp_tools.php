<?php
// MCP connectors as Sahdev AI tools (lib/McpTools.php, McpServers.php, McpBinding.php). Offline: Cloud's mcp/tools,
// mcp/call and mcp/bind and cPanel's key calls are fakes.
require __DIR__ . '/copilot_fixture.php';

use SahdevCloud\Lib\AccountGateway;
use SahdevCloud\Lib\McpBinding;
use SahdevCloud\Lib\McpConnectorsPage;
use SahdevCloud\Lib\McpServers;
use SahdevCloud\Lib\McpTools;
use WHMCS\Database\Capsule;

$failures = 0;
function check($ok, $label)
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}
function fresh(array $settings)
{
    Capsule::$rows['tblsahdevcli_settings'] = [$settings + ['id' => 1]];
    $r = new ReflectionProperty(McpTools::class, 'catalogs');
    $r->setAccessible(true);
    $r->setValue(null, []);
}
function servers(array $list)
{
    return json_encode(['servers' => $list, 'roles' => [['id' => 1, 'name' => 'Full Administrator'], ['id' => 2, 'name' => 'Support']]]);
}

// WHMCS: two cPanel servers, two admins, three hosting accounts.
McpServers::$serverSource = function () { return [['id' => 1, 'name' => 'Kaiser', 'hostname' => 'kaiser.host.test'], ['id' => 2, 'name' => 'Lynx', 'hostname' => 'lynx.host.test']]; };
McpServers::$roleSource = function () { return [['id' => 1, 'name' => 'Full Administrator'], ['id' => 2, 'name' => 'Support']]; };
Capsule::$rows['tbladmins'] = [['id' => 5, 'roleid' => 1, 'firstname' => 'Ann', 'lastname' => 'Lee', 'username' => 'ann'], ['id' => 6, 'roleid' => 2, 'firstname' => 'Bo', 'lastname' => '', 'username' => 'bo']];
$accounts = [
    42 => ['service_id' => 42, 'client_id' => 9, 'domain' => 'shop.example.test', 'cp_user' => 'shopuser', 'server_id' => 1, 'hostname' => 'kaiser.host.test', 'port' => 2087],
    43 => ['service_id' => 43, 'client_id' => 9, 'domain' => 'blog.example.test', 'cp_user' => 'bloguser', 'server_id' => 2, 'hostname' => 'lynx.host.test'],
    44 => ['service_id' => 44, 'client_id' => 10, 'domain' => 'other.example.test', 'cp_user' => 'otheruser', 'server_id' => 1, 'hostname' => 'kaiser.host.test'],
];
McpBinding::$accounts = function ($id) use ($accounts) { return $accounts[$id] ?? null; };

// cPanel keys and Cloud, faked.
$keys = [];
$ro = [];
$listed = [];
$noReadOnly = false;
McpBinding::$keyMaker = function ($acct, $op, $name, $expires, $readOnly = false) use (&$keys, &$ro, &$listed, &$noReadOnly) {
    if ($op === 'list') {
        return ['ok' => $listed !== null, 'data' => $listed, 'error' => '', 'stage' => ''];
    }
    if ($readOnly && $noReadOnly) {
        return ['ok' => false, 'data' => null, 'error' => 'Unknown argument', 'stage' => 'cpanel'];
    }
    $keys[] = [$op, $acct['cp_user'], $name, $expires];
    if ($op === 'create') {
        $ro[] = $readOnly;
    }

    return $op === 'create' ? ['ok' => true, 'data' => ['token' => 'CPKEY' . str_repeat('x', 20)], 'error' => '', 'stage' => ''] : ['ok' => true, 'data' => null, 'error' => '', 'stage' => ''];
};
$binds = [];
$bindAnswer = function ($fields) { return ['code' => 200, 'json' => ['status' => 'success', 'connection_id' => 70 + $fields['service_id']]]; };
McpBinding::$binder = function ($fields) use (&$binds, &$bindAnswer) {
    $binds[] = $fields;

    return $bindAnswer($fields);
};
$tools = [
    ['name' => 'cpanel_email_list_pops', 'description' => 'List email accounts. Read-only: yes', 'input_schema' => ['type' => 'object'], 'writes' => false],
    ['name' => 'cpanel_lang_php_php_set_vhost_versions', 'description' => 'Set a PHP version', 'input_schema' => ['type' => 'object'], 'writes' => true],
];
McpTools::$catalogSource = function ($connectionId) use ($tools) {
    $all = [
        ['connection_id' => 7, 'server' => 'cpanel', 'name' => 'Typed in portal', 'mode' => 'full', 'source' => 'portal', 'tools' => $tools],
        ['connection_id' => 112, 'server' => 'cpanel', 'name' => 'shop.example.test (shopuser)', 'mode' => 'full', 'source' => 'whmcs', 'service_id' => 42, 'tools' => $tools],
        ['connection_id' => 113, 'server' => 'cpanel', 'name' => 'blog.example.test (bloguser)', 'mode' => 'safe', 'source' => 'whmcs', 'service_id' => 43, 'tools' => [$tools[0]]],
    ];

    return ['status' => 'success', 'connections' => $connectionId ? array_values(array_filter($all, function ($c) use ($connectionId) { return $c['connection_id'] === $connectionId; })) : $all];
};
$sent = [];
$answer = ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 5, 'outcome' => 'done', 'result' => ['content' => [['type' => 'text', 'text' => 'ok']]], 'error' => null, 'reversible' => true]]];
McpTools::$callSink = function (array $fields) use (&$sent, &$answer) {
    $sent[] = $fields;

    return is_callable($answer) ? $answer($fields) : $answer;
};

// --- Off by default.
fresh([]);
check(McpTools::definitions('copilot', ['admin_id' => 5, 'services' => [42]]) === [], 'off by default: no tools offered');
check(McpTools::run('copilot', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_email_list_pops'], 'x', ['admin_id' => 5, 'services' => [42]])['success'] === false && !$sent && !$keys, 'off: nothing is sent and no key is made');

// --- Servers off: only the portal login.
fresh(['mcp_tools_enabled' => 1, 'mcp_tools_changes' => 1]);
$desc = McpTools::definitions('copilot', ['admin_id' => 5, 'services' => [42, 43]])[0]['function']['description'];
check(strpos($desc, 'connection_id 7') !== false && strpos($desc, 'service_id') === false, 'a WHMCS server that is off is not offered; the portal login is');
check(strpos($desc, 'connection_id 112') === false, 'a WHMCS-bound login is never offered as a free login');

// --- The search: a long question still finds the rare word, and small words inside others do not count.
$kept = McpTools::$catalogSource;
McpTools::$catalogSource = function () {
    $t = function ($name, $text) { return ['name' => $name, 'description' => $text, 'input_schema' => ['type' => 'object'], 'writes' => false]; };
    $tools = [$t('cpanel_fileman_get_file_content', 'Return the content of a file'), $t('cpanel_fileman_list_files', 'List the files of a folder')];
    foreach (['directory_privacy', 'directory_protection', 'directory_indexes', 'restore_directory', 'forwarders', 'listing', 'domains', 'indexing', 'errors', 'origins'] as $n) {
        $tools[] = $t('cpanel_' . $n . '_list_directories', 'List the directory entries in or for the account and read them');
    }

    return ['status' => 'success', 'connections' => [['connection_id' => 7, 'server' => 'cpanel', 'name' => 'Typed in portal', 'mode' => 'full', 'source' => 'portal', 'tools' => $tools]]];
};
fresh(['mcp_tools_enabled' => 1]);
$found = array_column(McpTools::run('copilot', McpTools::FIND, ['query' => 'list or view files in public_html directory or read .htaccess file content', 'connection_id' => 7], 'x', ['admin_id' => 5, 'services' => []])['tools'] ?? [], 'tool');
check(array_slice($found, 0, 2) === ['cpanel_fileman_get_file_content', 'cpanel_fileman_list_files'], 'a long search finds the file tools: ' . json_encode($found));

// Long inputs: the answer stays under the 6000 characters a chat keeps, and what does not fit is there by name.
McpTools::$catalogSource = function () {
    $props = [];
    for ($i = 0; $i < 9; $i++) {
        $props['option' . $i] = ['type' => 'string', 'example' => 'an example', 'description' => str_repeat('A long text about this option. ', 12)];
    }
    $props['example'] = ['type' => 'string', 'description' => 'A real input with this name'];
    $tools = [];
    for ($i = 10; $i < 40; $i++) {
        $tools[] = ['name' => 'panel_file_change_' . $i, 'description' => "Change a file, way $i\nAPI: panel", 'input_schema' => ['type' => 'object', 'properties' => $props, 'required' => ['option1']], 'writes' => false];
    }

    return ['status' => 'success', 'connections' => [['connection_id' => 7, 'server' => 'cpanel', 'name' => 'Typed in portal', 'mode' => 'full', 'source' => 'portal', 'tools' => $tools]]];
};
fresh(['mcp_tools_enabled' => 1]);
$r = McpTools::run('copilot', McpTools::FIND, ['query' => 'change file', 'connection_id' => 7], 'x', ['admin_id' => 5, 'services' => []]);
$schema = $r['tools'][0]['input_schema'];
check(strlen(json_encode($r)) < 6000 && count($r['tools']) >= 1 && count($r['more']) === McpTools::MORE && strpos(implode(' ', $r['more']), 'way 1') !== false, 'a search answer fits, and further tools are there by name: ' . strlen(json_encode($r)));
check(!isset($schema['properties']['option1']['example']) && isset($schema['properties']['example']) && $schema['required'] === ['option1'] && strlen($schema['properties']['option1']['description']) < 210, 'an input schema loses examples and long texts, no inputs');
McpTools::$catalogSource = $kept;

// --- Kaiser on (full, Full Administrator only), Lynx on (safe, all roles).
$conf = servers([
    ['id' => 1, 'name' => 'Kaiser', 'hostname' => 'kaiser.host.test', 'enabled' => true, 'mode' => 'full', 'roles' => [1], 'template' => 'no_deletions'],
    ['id' => 2, 'name' => 'Lynx', 'hostname' => 'lynx.host.test', 'enabled' => true, 'mode' => 'safe', 'roles' => [], 'template' => ''],
]);
fresh(['mcp_tools_enabled' => 1, 'mcp_tools_changes' => 1, 'mcp_servers_json' => $conf]);
$ctx = ['admin_id' => 5, 'services' => [42, 43]];
$desc = McpTools::definitions('copilot', $ctx)[0]['function']['description'];
check(strpos($desc, 'service_id 42: shop.example.test') !== false && strpos($desc, 'service_id 43: blog.example.test') !== false, 'the page\'s accounts on servers that are on are offered');
check(strpos($desc, 'service_id 42: shop.example.test (cPanel user shopuser, server Kaiser, may change things') !== false && strpos($desc, 'server Lynx, look only') !== false, 'each account shows its server\'s mode');
check(!$keys, 'offering an account makes no key: only using it does');
$descBo = McpTools::definitions('copilot', ['admin_id' => 6, 'services' => [42, 43]])[0]['function']['description'];
check(strpos($descBo, 'service_id 42') === false && strpos($descBo, 'service_id 43') !== false, 'a staff role not ticked on a server does not get its accounts');

$r = McpTools::run('copilot', McpTools::FIND, ['query' => 'email', 'service_id' => 44], 'x', $ctx);
check($r['success'] === false && strpos($r['error'], 'not one of the accounts') !== false && !$keys, 'an account outside the page is refused before any key is made');

$r = McpTools::run('copilot', McpTools::FIND, ['query' => 'email accounts', 'service_id' => 42], 'x', $ctx);
check($r['success'] && $r['service_id'] === 42 && $r['tools'][0]['tool'] === 'cpanel_email_list_pops', 'search binds the account and finds its tools');
check(count($keys) === 1 && $keys[0][0] === 'create' && $keys[0][1] === 'shopuser' && $keys[0][3] > time() + 3500 && $keys[0][3] <= time() + 7200, 'a key for that one cPanel user, ending in 2 hours');
$b = $binds[0];
check($b['service_id'] === 42 && $b['login']['username'] === 'shopuser' && $b['login']['hostname'] === 'kaiser.host.test' && $b['login']['port'] === 2087 && $b['mode'] === 'full', 'Cloud gets the account, its server and the server\'s mode');
check(in_array('*delete*', $b['blocked_tools'], true) && in_array('cpanel_tokens_*', $b['blocked_tools'], true) && in_array('whm_*', $b['blocked_tools'], true), 'the template\'s blocks and the fixed blocks go with it');
$row = Capsule::$rows['tblsahdevcli_mcp_bindings'][0] ?? [];
check(($row['connection_id'] ?? 0) === 112 && strpos(json_encode(Capsule::$rows['tblsahdevcli_mcp_bindings']), 'CPKEY') === false, 'only the key\'s name is kept here, never the key');

McpTools::run('copilot', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_email_list_pops', 'arguments' => []], 'Ops Copilot (Ann Lee)', $ctx);
check(count($keys) === 1 && $sent[0]['connection_id'] === 112 && $sent[0]['by'] === 'Ops Copilot (Ann Lee)', 'the next call reuses the key and goes to that account');

$r = McpTools::run('copilot', McpTools::CALL, ['service_id' => 43, 'tool' => 'cpanel_lang_php_php_set_vhost_versions', 'arguments' => []], 'x', $ctx);
check($r['success'] === false && count($sent) === 1, 'a safe server\'s account cannot change things');
// An admin without the Run operations permission: Copilot may look, never change (the call never reaches Cloud).
$looker = $ctx + ['may_change' => false];
$r = McpTools::run('copilot', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_lang_php_php_set_vhost_versions', 'arguments' => ['vhost' => 'shop.example.test']], 'x', $looker);
check($r['success'] === false && strpos($r['error'], 'your role') !== false && count($sent) === 1, 'without permission to run operations a change is refused before Cloud');
check(strpos(McpTools::definitions('copilot', $looker)[0]['function']['description'], 'may change things') === false, 'without that permission no account is offered as changeable');
$r = McpTools::run('copilot', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_lang_php_php_set_vhost_versions', 'arguments' => ['vhost' => 'shop.example.test']], 'x', $ctx);
check($r['success'] && strpos($r['undo'], '48 hours') !== false && count($sent) === 2, 'a full server\'s account may change things, with undo');
$shop = array_values(array_filter($keys, function ($k) { return $k[1] === 'shopuser'; })); // account 43 has its own key
check($ro === [true, true, false] && count($shop) === 3 && $shop[2] === ['revoke', 'shopuser', $shop[0][2], 0] && $shop[1][3] <= time() + 3600, 'looks use a read-only key; the change gets a full one for an hour and the read-only one goes');
check(preg_match(AccountGateway::KEY_NAME, $keys[0][2]) === 1 && strpos($keys[0][2], 'Sahdev-Staff-') !== false && strlen($keys[0][2]) <= 50, 'the key names Sahdev staff: ' . $keys[0][2]);

// An expired key: refused before it ran, so a new key and one retry.
$answer = function ($fields) { return $fields['connection_id'] === 112 && !isset($GLOBALS['renewed']) ? ['code' => 409, 'json' => ['status' => 'error', 'code' => 'expired', 'message' => 'expired']] : ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 9, 'outcome' => 'done', 'result' => [], 'error' => null, 'reversible' => false]]]; };
$bindAnswer = function ($fields) { $GLOBALS['renewed'] = true; return ['code' => 200, 'json' => ['status' => 'success', 'connection_id' => 112]]; };
$before = count($keys);
$r = McpTools::run('copilot', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_email_list_pops'], 'x', $ctx);
check($r['success'] && count($sent) === 4 && count($keys) === $before + 2 && $keys[$before][0] === 'create' && $keys[$before + 1][0] === 'revoke', 'an expired key is renewed (old one revoked) and the call runs once more');

// One account on the page: no need to name it.
fresh(['mcp_tools_enabled' => 1, 'mcp_servers_json' => $conf]);
$r = McpTools::run('fix_chat', McpTools::FIND, ['query' => 'email'], 'x', ['admin_id' => 5, 'services' => [42]]);
check($r['success'] && $r['service_id'] === 42, 'the fix chat\'s one site is used without naming it');

// A bind Cloud refused: the new key is revoked at once.
$bindAnswer = function ($fields) { return ['code' => 403, 'json' => ['status' => 'error', 'code' => 'feature_not_in_plan', 'message' => 'cPanel connector is a paid add-on your workspace does not have.']]; };
Capsule::$rows['tblsahdevcli_mcp_bindings'] = [];
$before = count($keys);
$r = McpTools::run('fix_chat', McpTools::FIND, ['query' => 'email'], 'x', ['admin_id' => 5, 'services' => [42]]);
check($r['success'] === false && strpos($r['error'], 'paid add-on') !== false && $keys[$before][0] === 'create' && $keys[$before + 1][0] === 'revoke', 'a refused bind revokes the new key and says why');

// The cron sweep revokes keys that ran out.
Capsule::$rows['tblsahdevcli_mcp_bindings'] = [['id' => 1, 'service_id' => 42, 'connection_id' => 112, 'token_name' => 'sahdev-mcp-oldkey1', 'rules_hash' => '', 'expires_at' => date('Y-m-d H:i:s', time() - 60)]];
$before = count($keys);
$listed = null;
check(McpBinding::sweep() === 0 && count($keys) === $before && Capsule::$rows['tblsahdevcli_mcp_bindings'][0]['token_name'] === 'sahdev-mcp-oldkey1', 'a server that does not answer is tried again');
$listed = [['name' => 'sahdev-mcp-oldkey1', 'expires_at' => time() - 60], ['name' => 'Acme-Sahdev-Staff-lost1', 'expires_at' => time() - 9000],
    ['name' => 'Acme-Sahdev-Staff-live1', 'expires_at' => time() + 900], ['name' => 'my-own-token', 'expires_at' => time() - 60]];
check(McpBinding::sweep() === 1 && array_column(array_slice($keys, $before), 2) === ['sahdev-mcp-oldkey1', 'Acme-Sahdev-Staff-lost1'] && Capsule::$rows['tblsahdevcli_mcp_bindings'][0]['token_name'] === '', 'cron deletes our expired keys, also a lost one, and no other');
$listed = [];

// The company's name is in the key, and a cPanel without read-only keys gets a full one, as before.
fresh(['mcp_tools_enabled' => 1, 'mcp_servers_json' => $conf]);
Capsule::$rows['tblsahdevcli_mcp_bindings'] = [];
Capsule::$rows['tblconfiguration'] = [['setting' => 'CompanyName', 'value' => 'Kr&uuml;ger &amp; Sons Web Hosting Ltd.']];
$bindAnswer = function ($fields) { return ['code' => 200, 'json' => ['status' => 'success', 'connection_id' => 112]]; };
$noReadOnly = true;
[$before, $made] = [count($keys), count($ro)];
McpBinding::connection(42, 5);
McpBinding::connection(42, 5, false, '', null, true);
check(count($keys) === $before + 1 && array_slice($ro, $made) === [false] && preg_match('/^Kr-ger-Sons-Web-Host-Sahdev-Staff-[0-9a-f]{16}$/D', $keys[$before][2]) === 1, 'company name, and one full key when read-only is not known: ' . $keys[$before][2]);
$noReadOnly = false;

// Rules: a "looks only" template forces safe; fixed blocks are always there.
fresh(['mcp_templates_json' => json_encode(['templates' => McpServers::READY])]);
$rules = McpServers::rules(['mode' => 'full', 'template' => 'look_only']);
check($rules['mode'] === 'safe' && in_array('cpanel_execute', $rules['blocked'], true), 'a "Look only" template keeps a full server looking');
check(McpServers::rules(['mode' => 'full', 'template' => 'email_dns_only'])['allowed'][0] === 'cpanel_email_*', 'an allow-list template sends its patterns');
check(McpServers::patterns("cpanel_email_*\n/etc/passwd, *delete*") === ['cpanel_email_*', '*delete*'], 'only real tool-name patterns are kept');

// The page: saving keeps WHMCS's names, drops unknown roles and servers, makes a key for a new template.
fresh([]);
McpConnectorsPage::save(['sw' => ['mcp_tools_enabled' => '1'], 'token_hours' => '30',
    'servers' => [1 => ['enabled' => '1', 'mode' => 'full', 'roles' => ['2', '99'], 'template' => 'no_deletions'], 77 => ['enabled' => '1']],
    'templates' => [['key' => 'no_deletions', 'name' => 'No deletions', 'ready' => '1', 'block' => "*delete*\n*remove*"], ['key' => '', 'name' => 'Mail team', 'allow' => 'cpanel_email_*'], ['key' => '', 'name' => '']]]);
$s = Capsule::$rows['tblsahdevcli_settings'][0];
$saved = json_decode($s['mcp_servers_json'], true);
$tpl = json_decode($s['mcp_templates_json'], true)['templates'];
check((int) $s['mcp_tools_enabled'] === 1 && (int) $s['mcp_tools_changes'] === 0 && (int) $s['mcp_token_hours'] === 24, 'switches saved; hours kept within 1 to 24');
check(count($saved['servers']) === 2 && $saved['servers'][0]['name'] === 'Kaiser' && $saved['servers'][0]['roles'] === [2] && $saved['servers'][0]['template'] === 'no_deletions' && !$saved['servers'][1]['enabled'], 'servers saved under WHMCS\'s own names; unknown roles and servers left out');
check(count($tpl) === 2 && strpos($tpl[1]['key'], 'own_mail_team_') === 0 && $tpl[1]['allow'] === ['cpanel_email_*'], 'a new template gets its own key; an empty row is ignored');
// 6.9.98: WHMCS escapes POST values; a name is stored as typed, and one escaped by older saves shows plainly.
McpConnectorsPage::save(['templates' => [['key' => 'email_dns_only', 'name' => 'Email &amp;amp; DNS only', 'ready' => '1']]]);
$tpl = json_decode(Capsule::$rows['tblsahdevcli_settings'][0]['mcp_templates_json'], true)['templates'];
check($tpl[0]['name'] === 'Email & DNS only' && McpServers::templates(['mcp_templates_json' => json_encode(['templates' => [['key' => 'x', 'name' => 'A &amp;amp;amp; B']]])])[0]['name'] === 'A & B',
    'template names are not escaped again on every save');
$page = file_get_contents(dirname(__DIR__) . '/lib/McpConnectorsPage.php');
check(strpos($page, 'class="mcp-srv') !== false && strpos($page, 'details class="mcp-roles"') !== false && strpos($page, 'name="\' . $n . \'[mode]" value="full"') !== false,
    'the page keeps one compact row per server with the same form fields');

// --- 6.9.82 Site fixes through MCP: the AI proposes, staff apply, the history stays in WHMCS.
fresh(['mcp_tools_enabled' => 1, 'mcp_tools_changes' => 1, 'mcp_servers_json' => $conf]);
$bindAnswer = function ($fields) { return ['code' => 200, 'json' => ['status' => 'success', 'connection_id' => 70 + $fields['service_id']]]; };
Capsule::$rows['tblsahdevcli_mcp_bindings'] = [];
$answer = ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 501, 'outcome' => 'done', 'result' => ['content' => [['type' => 'text', 'text' => 'ok']]], 'error' => null, 'reversible' => true]]];
$fixCtx = ['admin_id' => 5, 'services' => [42], 'propose' => true];
check(strpos(McpTools::definitions('fix_chat', $fixCtx)[1]['function']['description'], 'does NOT run') !== false, 'in the fix chat the AI is told a change becomes a step');
$before = count($sent);
$p = McpTools::run('fix_chat', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_lang_php_php_set_vhost_versions', 'arguments' => ['vhost' => 'shop.example.test', 'version' => 'ea-php82'], 'summary' => 'Switch shop to PHP 8.2'], 'x', $fixCtx);
check(!empty($p['proposed']) && $p['proposal']['tool'] === 'cpanel_lang_php_php_set_vhost_versions' && $p['proposal']['summary'] === 'Switch shop to PHP 8.2' && count($sent) === $before, 'a change the AI wants is a proposal: nothing is sent');
$r = McpTools::run('fix_chat', McpTools::CALL, ['service_id' => 42, 'tool' => 'cpanel_email_list_pops'], 'x', $fixCtx);
check(empty($r['proposed']) && count($sent) === $before + 1, 'a read still runs at once');

Capsule::$rows['tblsahdevcli_account_ops'] = [];
$applied = SahdevCloud\Lib\McpChanges::apply(5, $p['proposal'], ['via' => 'fix_chat', 'source_id' => 3, 'domain' => 'shop.example.test']);
$row = Capsule::$rows['tblsahdevcli_account_ops'][0] ?? [];
$target = json_decode((string) ($row['target'] ?? ''), true);
check($applied['ok'] && $applied['status'] === 'kept' && $row['kind'] === 'mcp' && $row['status'] === 'kept' && $target['action_id'] === 501 && $row['label'] === 'Switch shop to PHP 8.2', 'Apply runs it once and writes it to the WHMCS change history');
check(end($sent)['tool'] === 'cpanel_lang_php_php_set_vhost_versions' && strpos(end($sent)['by'], 'Fix chat') === 0 && (int) $row['undo_until'] > time() + 47 * 3600, 'Cloud gets the change, from the fix chat, with 48 hours to undo');

$cloudOps = [];
$cloudAnswer = ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 502, 'outcome' => 'done'], 'action_status' => 'undone']];
SahdevCloud\Lib\McpChanges::$cloudAction = function ($id, $op, $by) use (&$cloudOps, &$cloudAnswer) { $cloudOps[] = [$id, $op, $by]; return $cloudAnswer; };
$u = SahdevCloud\Lib\AccountTransaction::undo((int) $row['id'], 'Ann Lee', 5);
check($u['ok'] && $cloudOps[0] === [501, 'undo', 'Ann Lee'] && Capsule::$rows['tblsahdevcli_account_ops'][0]['status'] === 'undone', 'Undo in WHMCS undoes it in Cloud and the history says so');
check(SahdevCloud\Lib\AccountTransaction::undo((int) $row['id'], 'Customer', 0)['ok'] === false, 'an undo without a staff member is refused');
$cloudAnswer = ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 503, 'outcome' => 'done'], 'action_status' => 'done']];
$re = SahdevCloud\Lib\AccountTransaction::redo((int) $row['id'], 'Ann Lee', [], 5);
check($re['ok'] && $cloudOps[1][1] === 'redo' && Capsule::$rows['tblsahdevcli_account_ops'][0]['status'] === 'kept', 'Redo makes it again through Cloud');
$cloudAnswer = ['code' => 422, 'json' => ['status' => 'error', 'code' => 'cannot_undo', 'message' => 'Only a change that went through can be undone.', 'action_status' => 'undone']];
$u = SahdevCloud\Lib\AccountTransaction::undo((int) $row['id'], 'Ann Lee', 5);
check($u['ok'] && Capsule::$rows['tblsahdevcli_account_ops'][0]['status'] === 'undone', 'a change already undone in Sahdev Cloud is marked undone here too');

$answer = ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 504, 'outcome' => 'unknown', 'result' => [], 'error' => 'no answer', 'reversible' => false]]];
$x = SahdevCloud\Lib\McpChanges::apply(5, $p['proposal'], ['via' => 'fix_chat', 'source_id' => 3, 'domain' => 'shop.example.test']);
check($x['ok'] === false && $x['status'] === 'stuck' && strpos($x['message'], 'Check the panel') !== false, 'no answer from the panel: the line needs a person, and staff are told to check');
fresh(['mcp_tools_enabled' => 1, 'mcp_tools_changes' => 0, 'mcp_servers_json' => $conf]);
$n = count(Capsule::$rows['tblsahdevcli_account_ops']);
$y = SahdevCloud\Lib\McpChanges::apply(5, $p['proposal'], ['via' => 'fix_chat', 'source_id' => 3, 'domain' => 'shop.example.test']);
check($y['ok'] === false && $y['id'] === 0 && count(Capsule::$rows['tblsahdevcli_account_ops']) === $n, 'with changes switched off, Apply is refused and nothing is written');

$fixChat = file_get_contents(dirname(__DIR__) . '/lib/FixChat.php');
check(strpos($fixChat, 'McpChanges::forSite($acct') !== false && strpos($fixChat, "'mcp' => true") !== false && strpos($fixChat, "'survey' => null") !== false, 'the fix chat uses MCP (no Sahdev checks) when the site\'s server is on');
check(strpos($fixChat, 'return self::applyMcp($actor, $chat, $msg, $i, $card);') !== false && strpos($fixChat, 'A step through MCP connectors is applied by staff only.') !== false, 'Apply on an MCP step runs McpChanges, and it is never offered to a customer');

// --- 6.9.88: a reseller's sub-account is bound as itself, never as the reseller.
fresh(['mcp_tools_enabled' => 1, 'mcp_tools_changes' => 1, 'mcp_servers_json' => $conf]);
Capsule::$rows['tblsahdevcli_mcp_bindings'] = [];
$bindAnswer = function ($fields) { return ['code' => 200, 'json' => ['status' => 'success', 'connection_id' => $fields['login']['username'] === 'subsite' ? 142 : 112]]; };
$subAcct = ['service_id' => 42, 'client_id' => 9, 'domain' => 'sub.example.test', 'cp_user' => 'subsite', 'server_id' => 1, 'hostname' => 'kaiser.host.test', 'reseller' => 'shopuser'];
$seen = [];
McpBinding::$accounts = function ($id, $user = '') use ($accounts, $subAcct, &$seen) {
    $seen[] = [$id, $user];

    return $user === 'subsite' ? $subAcct : ($accounts[$id] ?? null);
};
McpTools::$catalogSource = function ($connectionId) use ($tools) {
    return ['status' => 'success', 'connections' => [['connection_id' => $connectionId ?: 142, 'server' => 'cpanel', 'name' => 'sub', 'mode' => 'full', 'source' => 'whmcs', 'tools' => $tools]]];
};
$keysBefore = count($keys);
$r = McpTools::run('fix_chat', McpTools::FIND, ['query' => 'email'], 'x', ['admin_id' => 5, 'services' => [42], 'acct' => $subAcct, 'propose' => true]);
check($r['success'] && $keys[$keysBefore][1] === 'subsite' && end($binds)['login']['username'] === 'subsite', 'the fix chat on a sub-account makes the key for the sub-account, not its reseller');
check(Capsule::$rows['tblsahdevcli_mcp_bindings'][0]['cp_user'] === 'subsite', 'the binding is kept per cPanel user');
$p = McpTools::run('fix_chat', McpTools::CALL, ['tool' => 'cpanel_lang_php_php_set_vhost_versions', 'arguments' => ['vhost' => 'sub.example.test'], 'summary' => 'PHP'], 'x', ['admin_id' => 5, 'services' => [42], 'acct' => $subAcct, 'propose' => true]);
check($p['proposal']['cp_user'] === 'subsite', 'a proposed step remembers the sub-account');
$seen = [];
SahdevCloud\Lib\McpChanges::apply(5, $p['proposal'], ['via' => 'fix_chat', 'source_id' => 3, 'domain' => 'sub.example.test']);
check(in_array([42, 'subsite'], $seen, true) && end($sent)['connection_id'] === 142, 'Apply runs it on the sub-account');
McpBinding::$accounts = function ($id, $user = '') use ($accounts) { return $accounts[$id] ?? null; };

// --- 6.9.88: the staff app.
fresh(['mcp_tools_enabled' => 1, 'mcp_tools_copilot' => 0, 'mcp_servers_json' => $conf, 'mcp_templates_json' => json_encode(['templates' => McpServers::READY])]);
$g = SahdevCloud\Lib\McpMobile::handle('mobile_mcp_get', 5, []);
check($g['status'] === 'success' && $g['switches']['mcp_tools_enabled'] === true && $g['switches']['mcp_tools_copilot'] === false && $g['switches']['mcp_tools_fix_chat'] === true
    && count($g['servers']) === 2 && count($g['templates']) === 3 && in_array('whm_*', $g['always_blocked'], true), 'the app gets the switches, servers, roles and templates');
// As WHMCS hands the app's form field over: its input filter HTML-escapes quotes and ampersands.
$payload = htmlspecialchars(json_encode(['switches' => ['mcp_tools_enabled' => true, 'mcp_tools_changes' => true], 'token_hours' => 3,
    'servers' => [['id' => 2, 'enabled' => true, 'mode' => 'full', 'roles' => [2], 'template' => 'look_only']],
    'templates' => array_merge(McpServers::READY, [['key' => '', 'name' => 'Mail & "DNS"', 'allow' => ['cpanel_email_*'], 'block' => []]])]), ENT_QUOTES);
$saved = SahdevCloud\Lib\McpMobile::handle('mobile_mcp_save', 5, ['payload' => $payload]);
$row = Capsule::$rows['tblsahdevcli_settings'][0];
$sv = json_decode($row['mcp_servers_json'], true)['servers'];
$tp = json_decode($row['mcp_templates_json'], true)['templates'];
check($saved['status'] === 'success' && (int) $row['mcp_tools_changes'] === 1 && (int) $row['mcp_tools_copilot'] === 0 && (int) $row['mcp_token_hours'] === 3, 'the app saves the switches like the WHMCS page');
check($sv[1]['enabled'] && $sv[1]['mode'] === 'full' && $sv[1]['roles'] === [2] && $sv[1]['template'] === 'look_only' && !$sv[0]['enabled'], 'the app saves each server');
check(end($tp)['name'] === 'Mail & "DNS"' && end($tp)['allow'] === ['cpanel_email_*'], 'a new template from the app keeps its name as typed, quotes and ampersand too');

SahdevCloud\Lib\McpMobile::$actionsSource = function () { return ['status' => 'success', 'actions' => [['id' => 9, 'tool' => 'cpanel_email_add_pop', 'can_undo' => true, 'service_id' => 42, 'cp_user' => 'shopuser']], 'keep_hours' => 48]; };
$list = SahdevCloud\Lib\McpMobile::handle('mobile_mcp_actions', 5, []);
check($list['status'] === 'success' && $list['actions'][0]['id'] === 9, 'the app lists the AI changes from Cloud');
$ops = [];
SahdevCloud\Lib\McpMobile::$actionSink = function ($id, $op, $by) use (&$ops) { $ops[] = [$id, $op, $by]; return ['code' => 200, 'json' => ['status' => 'success', 'action' => ['outcome' => 'done']]]; };
Capsule::$rows['tblsahdevcli_mcp_bindings'] = [];
$keysBefore = count($keys);
$u = SahdevCloud\Lib\McpMobile::handle('mobile_mcp_action', 6, ['id' => 9, 'op' => 'undo', 'service_id' => 43, 'cp_user' => 'bloguser']); // server 2 is on for role 2 (Bo)
check($u['status'] === 'success' && $ops[0][0] === 9 && $ops[0][1] === 'undo' && strpos($ops[0][2], '(staff app)') !== false && count($keys) === $keysBefore + 1, 'undo from the app renews the account key, then Cloud undoes it');
check(SahdevCloud\Lib\McpMobile::handle('mobile_mcp_action', 5, ['id' => 9, 'op' => 'undo', 'service_id' => 43, 'cp_user' => 'bloguser'])['status'] === 'error', 'an admin whose role may not use the server cannot undo there');

$access = file_get_contents(dirname(__DIR__) . '/lib/MobileAccess.php');
check(preg_match("/'mobile_mcp_save'\s*=> \[\[\], PermissionService::PERM_SETTINGS_MANAGE, true\]/", $access) && preg_match("/'mobile_mcp_action'\s*=> \[\[\], PermissionService::PERM_SETTINGS_MANAGE, true\]/", $access), 'app writes need the Site fixes right and POST');

// AccountGateway makes only Sahdev's own keys.
check(AccountGateway::accountKey(['cp_user' => 'x'], 'create', 'someone-elses-key', time() + 60)['stage'] === 'refused', 'a key name that is not Sahdev\'s is refused');
check(AccountGateway::accountKey(['cp_user' => 'x'], 'create', 'sahdev-mcp-abcd1234', time() - 1)['stage'] === 'refused', 'a key without a future end is refused');

// The connector's own loops offer and route the tools with the page's accounts.
$chat = file_get_contents(dirname(__DIR__) . '/lib/ChatService.php');
$fix = file_get_contents(dirname(__DIR__) . '/lib/FixAgent.php');
check(strpos($chat, "McpTools::definitions('copilot', \$mcpCtx)") !== false && strpos($chat, 'McpTools::pageServices($pageContext)') !== false, 'Ops Copilot offers only the page\'s accounts');
check(strpos($fix, "'Already proposed as step '") !== false && strpos($fix, 'Propose each change once.') !== false, 'the fix chat shows a step the AI proposes twice only once');
check(strpos($fix, "McpTools::definitions('fix_chat', \$mcpCtx)") !== false && strpos($fix, "\$acct['service_id']") !== false, 'the fix chat offers only its site\'s account');
$provider = file_get_contents(dirname(__DIR__) . '/lib/Cloud/CloudProvider.php');
check(strpos($provider, "post('mcp/call', \$fields, 150, false)") !== false && strpos($provider, "post('mcp/bind', \$fields, 90, false)") !== false, 'calls and binds are never retried by the Cloud client');

// --- 6.10.37 Part of a file: the AI sends the text to replace, never a whole file it saw masked. Long descriptions stay searchable.
$keptSource = McpTools::$catalogSource;
$keptSink = McpTools::$callSink;
McpTools::$catalogSource = function () {
    $t = function ($name, $writes, $about) { return ['name' => $name, 'writes' => $writes, 'description' => $about, 'input_schema' => ['type' => 'object']]; };

    return ['status' => 'success', 'connections' => [['connection_id' => 7, 'server' => 'cpanel', 'name' => 'Typed in portal', 'mode' => 'full', 'source' => 'portal', 'tools' => [
        $t('cpanel_fileman_get_file_content', false, 'Return file content'), $t('cpanel_fileman_save_file_content', true, 'Save file'),
        $t('cpanel_fileman_fileop', true, 'Work with archives. ' . str_repeat('More about archives. ', 35) . 'Also supports chmod.')]]]];
};
fresh(['mcp_tools_enabled' => 1, 'mcp_tools_changes' => 1]);
$disk = "<?php\r\n\$to = 'owner@example.test';\r\n\$title = 'Contact us'\r\n\$a = 1;\r\n\$b = 1;\r\n";
$charset = 'utf-8';
$posted = [];
McpTools::$callSink = function (array $f) use (&$posted, &$disk, &$charset) {
    $posted[] = $f;
    $a = (array) $f['arguments'];
    if ($f['tool'] === 'cpanel_fileman_save_file_content') {
        $disk = $a['content'];
    }
    $text = json_encode(['data' => ['data' => ['from_charset' => $charset, 'content' => $disk]]]);

    return ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 9, 'outcome' => 'done', 'result' => ['content' => [['type' => 'text', 'text' => $text]]], 'error' => null, 'reversible' => true]]];
};
$editCtx = ['admin_id' => 5, 'services' => []];
$editCall = ['connection_id' => 7, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => ['dir' => '/home/x', 'file' => 'index.php'], 'summary' => 'Add the missing semicolon',
    'edit' => ['find' => "'Contact us'\n", 'replace' => "'Contact us';\n"]];
$r = McpTools::run('copilot', McpTools::FIND, ['query' => 'chmod', 'connection_id' => 7], 'x', $editCtx);
check(array_column($r['tools'] ?? [], 'tool') === ['cpanel_fileman_fileop'], 'a word late in a long description is found');
$before = $disk;
$p = McpTools::run('copilot', McpTools::CALL, $editCall, 'x', $editCtx + ['propose' => true]);
check(!empty($p['proposed']) && $disk === $before && count($posted) === 1 && !isset($p['proposal']['arguments']['content']) && $p['proposal']['edit'] === $editCall['edit'], 'a proposed edit reads the file, writes nothing and keeps no copy of it');
$disk = str_replace("\$b = 1", "\$b = 2", $disk); // the customer changes the file before the approval
$r = McpTools::run('copilot', McpTools::CALL, ['connection_id' => 7, 'tool' => $p['proposal']['tool'], 'arguments' => $p['proposal']['arguments'], 'edit' => $p['proposal']['edit']], 'x', $editCtx);
check(!empty($r['success']) && $disk === "<?php\r\n\$to = 'owner@example.test';\r\n\$title = 'Contact us';\r\n\$a = 1;\r\n\$b = 2;\r\n", 'the approved edit changes only that text in the file as it is then: ' . json_encode($r));
$n = count($posted);
foreach (['is not in the file' => ['find' => "'[REDACTED_EMAIL]'", 'replace' => 'x'], 'times' => ['find' => '$', 'replace' => 'x'], 'needs "find"' => ['find' => '', 'replace' => 'x']] as $why => $edit) {
    $r = McpTools::run('copilot', McpTools::CALL, ['edit' => $edit] + $editCall, 'x', $editCtx);
    check(empty($r['success']) && strpos($r['error'], $why) !== false, 'refused: ' . $why);
}
$r = McpTools::run('copilot', McpTools::CALL, ['tool' => 'cpanel_fileman_fileop'] + $editCall, 'x', $editCtx);
check(empty($r['success']) && strpos($r['error'], 'works only with') !== false, 'an edit needs the tool that saves a file');
$charset = 'iso-8859-1';
$r = McpTools::run('copilot', McpTools::CALL, ['edit' => ['find' => '$a = 1', 'replace' => '$a = 3']] + $editCall, 'x', $editCtx);
check(empty($r['success']) && strpos($r['error'], 'UTF-8') !== false, 'another character set is left alone');
$r = McpTools::run('copilot', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => ['dir' => '/home/x', 'file' => 'index.php'], 'summary' => 'x'], 'x', $editCtx + ['propose' => true]);
check(empty($r['success']) && strpos($r['error'], 'would empty the file') !== false, 'a save without content is refused, not offered: the panel would write an empty file');
$r = McpTools::run('copilot', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => ['dir' => '/home/x', 'file' => 'index.php', 'edit' => ['old' => 'a', 'new' => 'b']], 'summary' => 'x'], 'x', $editCtx + ['propose' => true]);
check(empty($r['success']) && strpos($r['error'], 'needs "find"') !== false, 'an edit with other names is explained, not ignored');
check(!in_array('cpanel_fileman_save_file_content', array_column(array_slice($posted, $n), 'tool'), true), 'a refused edit writes nothing');
$charset = 'utf-8';
$p = McpTools::run('copilot', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_fileman_save_file_content', 'arguments' => ['dir' => '/home/x', 'file' => 'index.php', 'edit' => ['find' => '$a = 1', 'replace' => '$a = 3']], 'summary' => 'x'], 'x', $editCtx + ['propose' => true]);
check(!empty($p['proposed']) && $p['proposal']['edit'] === ['find' => '$a = 1', 'replace' => '$a = 3'] && $p['proposal']['arguments'] === ['dir' => '/home/x', 'file' => 'index.php'], 'an edit beside the file name works too');
McpTools::$catalogSource = $keptSource;
McpTools::$callSink = $keptSink;

// --- 6.10.60: the AI's inputs are held against the tool's schema before anything is sent or offered.
$flag = ['type' => 'integer', 'enum' => [0, 1]];
$listFiles = ['type' => 'object', 'properties' => ['dir' => ['type' => 'string'], 'show_hidden' => $flag], 'required' => ['dir'], 'additionalProperties' => false];
$siteErrors = ['type' => 'object', 'properties' => ['domain' => ['type' => 'string'], 'log' => ['type' => 'string', 'enum' => ['error', 'suexec']]], 'required' => ['domain'], 'additionalProperties' => false];
$setPhp = ['type' => 'object', 'properties' => ['vhost' => ['type' => 'string'], 'force' => $flag], 'required' => ['vhost'], 'additionalProperties' => false];
McpTools::$catalogSource = function ($connectionId) use ($listFiles, $siteErrors, $setPhp) {
    $own = [['name' => 'list_files', 'description' => 'List files', 'input_schema' => $listFiles, 'writes' => false],
        ['name' => 'site_errors', 'description' => 'Errors of a site', 'input_schema' => $siteErrors, 'writes' => false],
        ['name' => 'set_php', 'description' => 'Set a PHP version', 'input_schema' => $setPhp, 'writes' => true]];

    return ['status' => 'success', 'connections' => [['connection_id' => 112, 'server' => 'cpanel', 'name' => 'shop.example.test (shopuser)', 'mode' => 'full', 'source' => 'whmcs', 'service_id' => 42, 'tools' => $own]]];
};
fresh(['mcp_tools_enabled' => 1, 'mcp_tools_changes' => 1, 'mcp_servers_json' => $conf]);
$answer = ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 6, 'outcome' => 'done', 'result' => ['content' => [['type' => 'text', 'text' => 'ok']]], 'error' => null, 'reversible' => false]]];
$inCtx = ['admin_id' => 5, 'services' => [42]];
$ask = function (string $tool, array $arguments, array $more = []) use ($inCtx, &$sent) {
    $sent = [];

    return McpTools::run('copilot', McpTools::CALL, ['service_id' => 42, 'tool' => $tool, 'arguments' => $arguments], 'x', $inCtx + $more);
};
foreach ([true, 'true', '1', 1] as $on) {
    $r = $ask('list_files', ['dir' => 'public_html', 'show_hidden' => $on]);
    check(!empty($r['success']) && (array) $sent[0]['arguments'] === ['dir' => 'public_html', 'show_hidden' => 1] && !isset($r['note']), 'a yes becomes the 1 the tool wants: ' . json_encode($on) . ' ' . json_encode($r));
}
$ask('list_files', ['dir' => 'x', 'show_hidden' => false]);
check(((array) $sent[0]['arguments'])['show_hidden'] === 0, 'a no becomes 0');
$r = $ask('list_files', ['dir' => 'x', 'include_hidden' => true]);
check(!empty($r['success']) && (array) $sent[0]['arguments'] === ['dir' => 'x'] && strpos($r['note'], '"include_hidden"') !== false, 'a look runs without an input the tool lacks, and says so');
$r = $ask('list_files', ['file' => 'a.php']);
check(empty($r['success']) && !$sent && strpos($r['error'], '"dir" is missing') !== false && isset($r['input_schema']['properties']['dir']), 'a missing input is explained with the schema and nothing is sent');
$r = $ask('site_errors', []);
check(!empty($r['success']) && ((array) $sent[0]['arguments'])['domain'] === 'shop.example.test' && strpos($r['note'], 'shop.example.test') !== false, 'a look without a domain is for the account\'s own, and says so: ' . json_encode($r));
$r = $ask('site_errors', ['domain' => 'blog.example.test', 'log' => 'modsec']);
check(empty($r['success']) && !$sent && strpos($r['error'], '["error","suexec"]') !== false, 'a value that is not in the list is refused with the list');
$r = $ask('set_php', ['vhost' => 'shop.example.test', 'forced' => 1], ['propose' => true]);
check(empty($r['success']) && empty($r['proposed']) && !$sent && strpos($r['error'], 'no input "forced"') !== false, 'a change with an unknown input is not offered for approval');
$r = $ask('set_php', [], ['propose' => true]);
check(empty($r['proposed']) && strpos($r['error'], '"vhost" is missing') !== false, 'a change with a missing input is not offered');
$r = $ask('set_php', ['vhost' => 'shop.example.test', 'force' => true], ['propose' => true]);
check(!empty($r['proposed']) && $r['proposal']['arguments'] === ['vhost' => 'shop.example.test', 'force' => 1], 'a right change is offered, with the value the tool wants');
McpTools::$catalogSource = $keptSource;

// 6.10.64: long lists reach the AI as tables, so a normal website folder is not cut off.
$text = new ReflectionMethod(McpTools::class, 'text');
$text->setAccessible(true);
$answer = static function (array $rows) use ($text): string {
    return $text->invoke(null, ['content' => [['type' => 'text', 'text' => json_encode(['status' => 'ok', 'data' => ['data' => $rows]], JSON_PRETTY_PRINT)]]]);
};
$file = static function (int $i): array {
    return ['absdir' => '/home/shopuser/public_html', 'nicemode' => '0755', 'ctime' => 1798048000 + $i, 'mode' => 16877, 'mtime' => 1798048000 + $i, 'uid' => 1922, 'exists' => 1,
        'humansize' => $i . ' bytes', 'file' => "file{$i}.php", 'size' => (string) $i, 'fullpath' => "/home/shopuser/public_html/file{$i}.php", 'path' => '/home/shopuser/public_html', 'gid' => 1926, 'type' => 'file'];
};
$out = $answer(array_map($file, range(1, 40)));
$list = json_decode($out, true)['data']['data'] ?? [];
$at = array_flip($list['columns'] ?? []);
check(count($list['rows'] ?? []) === 40 && !isset($list['rows_left_out']) && $list['rows'][39][$at['file']] === 'file40.php' && $list['rows'][39][$at['size']] === '40', 'all 40 files of a folder reach the AI: ' . strlen($out));
check(($list['same_in_every_row']['type'] ?? '') === 'file' && !isset($at['type']), 'what is the same in every row is said once');
$out = $answer(array_map($file, range(1, 900)));
$list = json_decode($out, true)['data']['data'] ?? [];
$shown = count($list['rows'] ?? []);
check($shown > 30 && $shown < 900 && strpos($list['rows_left_out'] ?? '', (900 - $shown) . ' of 900') === 0, "a very long list keeps whole rows and says how many are left out: {$shown}");
check(strlen(json_encode(['success' => true, 'result' => $out])) < 5600, 'and is not cut again inside the answer');
$out = $answer([['name' => 'a', 'password' => 'fake-pass-one', 'n' => 1], ['name' => 'b', 'password' => 'fake-pass-two', 'note' => 'api_key: fake-key-text', 'n' => null]]);
check(strpos($out, 'fake-') === false && strpos($out, '[redacted]') !== false, 'secrets stay out of a table: ' . $out);
$out = $answer([['type' => 'A', 'address' => '192.0.2.1'], ['type' => 'MX', 'exchange' => 'mail.example.test']]);
check(strpos($out, '"rows":[["A","192.0.2.1",null],["MX",null,"mail.example.test"]]') !== false, 'rows with different fields line up: ' . $out);
check($text->invoke(null, ['content' => [['type' => 'text', 'text' => 'plain words']]]) === 'plain words', 'an answer that is not JSON stays as it is');
$long = $text->invoke(null, ['content' => [['type' => 'text', 'text' => json_encode(['log' => str_repeat('line ', 3000), 'rows' => [['a' => 1], ['a' => 2]]])]]]);
check(mb_strlen($long) === McpTools::OUT_CHARS && strpos($long, '{"log":"line line') === 0, 'one long text is cut as before');

echo $failures ? "\n{$failures} FAILED\n" : "\nPASS: all\n";
exit($failures ? 1 : 0);
