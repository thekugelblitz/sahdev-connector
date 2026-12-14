<?php
// 6.9.80: MCP connectors as Sahdev AI tools (lib/McpTools.php). Offline: Cloud's mcp/tools and mcp/call are fakes.
require __DIR__ . '/copilot_fixture.php';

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
function settings(array $s)
{
    Capsule::$rows['tblsahdevcli_settings'] = [$s + ['id' => 1]];
    $r = new ReflectionProperty(McpTools::class, 'catalog');
    $r->setAccessible(true);
    $r->setValue(null, null);
}

$catalogCalls = 0;
McpTools::$catalogSource = function () use (&$catalogCalls) {
    $catalogCalls++;

    return ['status' => 'success', 'connections' => [
        ['connection_id' => 7, 'server' => 'cpanel', 'name' => 'Main server', 'mode' => 'full', 'tools' => [
            ['name' => 'cpanel_email_list_pops', 'description' => 'List email accounts. Read-only: yes', 'input_schema' => ['type' => 'object'], 'writes' => false],
            ['name' => 'cpanel_lang_php_php_set_vhost_versions', 'description' => 'Set a virtual host PHP version', 'input_schema' => ['type' => 'object', 'properties' => ['vhost' => ['type' => 'string']]], 'writes' => true],
        ]],
        ['connection_id' => 9, 'server' => 'cpanel', 'name' => 'Shop', 'mode' => 'safe', 'tools' => [
            ['name' => 'cpanel_email_list_pops', 'description' => 'List email accounts. Read-only: yes', 'input_schema' => ['type' => 'object'], 'writes' => false],
        ]],
        ['connection_id' => 11, 'server' => 'webuzo', 'name' => 'Lapsed', 'mode' => 'full', 'tools' => [], 'error' => ['code' => 'feature_not_in_plan']],
    ]];
};
$sent = [];
$answer = ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 5, 'outcome' => 'done', 'result' => ['content' => [['type' => 'text', 'text' => 'ok: main@example.test']]], 'error' => null, 'reversible' => true]]];
McpTools::$callSink = function (array $fields) use (&$sent, &$answer) {
    $sent[] = $fields;

    return $answer;
};

// Off by default: nothing offered, nothing run, Cloud not asked.
settings([]);
check(McpTools::definitions('copilot') === [] && McpTools::definitions('fix_chat') === [], 'off by default: no tools offered');
check(McpTools::run('copilot', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_email_list_pops'], 'x')['success'] === false && !$sent, 'off: a call is refused and never sent');
check($catalogCalls === 0, 'off: Cloud is not asked for the tools');

// Master on, Copilot on, fix chat off.
settings(['mcp_tools_enabled' => 1, 'mcp_tools_copilot' => 1, 'mcp_tools_fix_chat' => 0, 'mcp_tools_changes' => 0]);
$defs = McpTools::definitions('copilot');
check(count($defs) === 2 && $defs[0]['function']['name'] === 'mcp_find_tools' && $defs[1]['function']['name'] === 'mcp_call', 'Copilot gets two tools, never the whole catalog');
$desc = $defs[0]['function']['description'];
check(strpos($desc, 'connection_id 7: Main server') !== false && strpos($desc, 'connection_id 9: Shop') !== false && strpos($desc, 'Lapsed') === false, 'the description lists usable logins only');
check(strpos($desc, 'look only') !== false && strpos($desc, 'may change things') === false, 'with changes off every login is look only');
check(McpTools::definitions('fix_chat') === [], 'fix chat switch off: no tools there');

$found = McpTools::run('copilot', McpTools::FIND, ['query' => 'php version'], 'x');
check($found['success'] === false, 'changes off: a tool that changes things is not even found');
$found = McpTools::run('copilot', McpTools::FIND, ['query' => 'email accounts', 'connection_id' => 9], 'x');
check($found['success'] && count($found['tools']) === 1 && $found['tools'][0]['connection_id'] === 9, 'search finds a tool on the chosen login');

$r = McpTools::run('copilot', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_lang_php_php_set_vhost_versions', 'arguments' => ['vhost' => 'a.test']], 'x');
check($r['success'] === false && strpos($r['error'], 'only to look') !== false && !$sent, 'changes off: a change is refused here and never sent');

$r = McpTools::run('copilot', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_email_list_pops', 'arguments' => []], 'Ops Copilot (Ann)');
check($r['success'] && $r['outcome'] === 'done' && strpos($r['result'], 'ok:') === 0 && !isset($r['undo']), 'a look runs and its answer comes back');
check(count($sent) === 1 && $sent[0]['connection_id'] === 7 && $sent[0]['tool'] === 'cpanel_email_list_pops' && $sent[0]['by'] === 'Ops Copilot (Ann)', 'Cloud gets the login, tool and who asked');

$r = McpTools::run('copilot', McpTools::CALL, ['connection_id' => 99, 'tool' => 'cpanel_email_list_pops'], 'x');
check($r['success'] === false && count($sent) === 1, 'an unknown login is refused here');
$r = McpTools::run('copilot', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_execute'], 'x');
check($r['success'] === false && count($sent) === 1, 'a tool Cloud did not offer is refused here');

// Changes on: only full-mode logins may change.
settings(['mcp_tools_enabled' => 1, 'mcp_tools_changes' => 1]);
check(strpos(McpTools::definitions('fix_chat')[0]['function']['description'], 'connection_id 7: Main server (cpanel, may change things') !== false, 'fix chat defaults on; a full-mode login may change with the switch on');
$r = McpTools::run('fix_chat', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_lang_php_php_set_vhost_versions', 'arguments' => ['vhost' => 'a.test']], 'Fix chat (Ann)');
check($r['success'] && strpos($r['undo'], '48 hours') !== false && count($sent) === 2, 'a change runs once and says it can be undone');

$answer = ['code' => 200, 'json' => ['status' => 'success', 'action' => ['id' => 6, 'outcome' => 'unknown', 'result' => [], 'error' => 'no answer', 'reversible' => false]]];
$r = McpTools::run('fix_chat', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_lang_php_php_set_vhost_versions', 'arguments' => []], 'x');
check($r['success'] === false && strpos($r['error'], 'Do not try again') !== false && count($sent) === 3, 'no answer: sent once, and the AI is told not to retry');

$answer = ['code' => 403, 'json' => ['status' => 'error', 'code' => 'safe_mode', 'message' => 'Main server is in safe mode: Sahdev may only look.']];
$before = $catalogCalls;
$r = McpTools::run('fix_chat', McpTools::CALL, ['connection_id' => 7, 'tool' => 'cpanel_lang_php_php_set_vhost_versions', 'arguments' => []], 'x');
check($r['success'] === false && strpos($r['error'], 'safe mode') !== false, "Cloud's refusal is passed on in its own words");
McpTools::definitions('fix_chat');
check($catalogCalls === $before + 1, 'a refusal about the login makes the next turn ask Cloud again');

// A Cloud outage never breaks Copilot.
McpTools::$catalogSource = function () { throw new \Exception('Sahdev Cloud did not answer.'); };
settings(['mcp_tools_enabled' => 1]);
check(McpTools::definitions('copilot') === [], 'Cloud down: no MCP tools, Copilot keeps working');

// The connector's own loops offer and route the tools.
$chat = file_get_contents(dirname(__DIR__) . '/lib/ChatService.php');
$fix = file_get_contents(dirname(__DIR__) . '/lib/FixAgent.php');
check(strpos($chat, "McpTools::definitions('copilot')") !== false && strpos($chat, "McpTools::run('copilot'") !== false, 'Ops Copilot offers and routes the MCP tools');
check(strpos($fix, "McpTools::definitions('fix_chat')") !== false && strpos($fix, "McpTools::run('fix_chat'") !== false, 'the fix chat offers and routes the MCP tools');
$provider = file_get_contents(dirname(__DIR__) . '/lib/Cloud/CloudProvider.php');
check(strpos($provider, "post('mcp/call', \$fields, 150, false)") !== false, 'mcp/call is never retried by the Cloud client');

echo $failures ? "\n{$failures} FAILED\n" : "\nPASS: all\n";
exit($failures ? 1 : 0);
