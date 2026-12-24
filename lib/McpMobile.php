<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.88: MCP connectors in the staff app (app 2.2.35). The same settings as WHMCS > MCP connectors, and the changes
 * Sahdev AI made through MCP (kept in Sahdev Cloud) with Undo and Redo. MobileAccess::RULES requires the Site fixes
 * right (and POST for writes) before ajax.php hands the action here.
 *
 *   mobile_mcp_get       switches, token_hours, servers, roles, templates, always_blocked
 *   mobile_mcp_save      POST the same shape back (JSON); saved like the WHMCS page and sent to Sahdev Cloud
 *   mobile_mcp_actions   the changes Sahdev AI made through MCP in the last 48 hours (Sahdev Cloud)
 *   mobile_mcp_action    POST id, op (undo|redo), service_id: undo or redo one of them
 */
class McpMobile
{
    /** Test seams: callable(): array Cloud's mcp/actions JSON; callable(int $id, string $op, string $by): array ['code', 'json']. */
    public static $actionsSource = null;
    public static $actionSink = null;

    public static function handle(string $action, int $adminId, array $in): array
    {
        try {
            switch ($action) {
                case 'mobile_mcp_get':
                    return self::get();
                case 'mobile_mcp_save':
                    return self::save($in);
                case 'mobile_mcp_actions':
                    return self::actions();
                case 'mobile_mcp_action':
                    return self::again($adminId, $in);
            }
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => mb_strimwidth($e->getMessage(), 0, 300, '…')];
        }

        return ['status' => 'error', 'message' => 'Unsupported action'];
    }

    private static function get(): array
    {
        McpConnectorsPage::snapshot(); // this WHMCS's servers and roles, as the portal also shows them
        $s = (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
        $switches = [];
        foreach (array_keys(McpConnectorsPage::SWITCHES) as $key) {
            $switches[$key] = array_key_exists($key, $s) ? !empty($s[$key]) : in_array($key, ['mcp_tools_copilot', 'mcp_tools_fix_chat'], true);
        }
        $labels = [];
        foreach (McpConnectorsPage::SWITCHES as $key => $text) {
            $labels[$key] = ['label' => $text[0], 'help' => $text[1]];
        }

        return ['status' => 'success', 'switches' => $switches, 'switch_labels' => $labels,
            'token_hours' => max(1, min(24, (int) ($s['mcp_token_hours'] ?? 2))),
            'servers' => McpServers::servers($s), 'roles' => McpServers::roles(), 'templates' => McpServers::templates($s),
            'always_blocked' => McpServers::ALWAYS_BLOCKED];
    }

    /** Saves what the app sends, in the WHMCS page's own form, so both save the same way; then Sahdev Cloud gets it. */
    private static function save(array $in): array
    {
        // The app sends one form field, payload: JSON that WHMCS's input filter HTML-escaped on the way in.
        if (is_string($in['payload'] ?? null)) {
            $in = (array) json_decode(html_entity_decode($in['payload'], ENT_QUOTES), true);
        }
        $post = ['token_hours' => (int) ($in['token_hours'] ?? 2), 'sw' => [], 'servers' => [], 'templates' => []];
        foreach ((array) ($in['switches'] ?? []) as $key => $on) {
            if (isset(McpConnectorsPage::SWITCHES[$key]) && filter_var($on, FILTER_VALIDATE_BOOLEAN)) {
                $post['sw'][$key] = '1';
            }
        }
        foreach ((array) ($in['servers'] ?? []) as $s) {
            $s = (array) $s;
            $post['servers'][(int) ($s['id'] ?? 0)] = ['enabled' => !empty($s['enabled']) ? '1' : '', 'mode' => (string) ($s['mode'] ?? 'safe'),
                'roles' => array_map('intval', (array) ($s['roles'] ?? [])), 'template' => (string) ($s['template'] ?? '')];
        }
        foreach ((array) ($in['templates'] ?? []) as $t) {
            $t = (array) $t;
            $post['templates'][] = ['key' => (string) ($t['key'] ?? ''), 'name' => (string) ($t['name'] ?? ''),
                'ready' => !empty($t['ready']) ? '1' : '', 'looks_only' => !empty($t['looks_only']) ? '1' : '', 'delete' => !empty($t['delete']) ? '1' : '',
                'allow' => implode("\n", (array) ($t['allow'] ?? [])), 'block' => implode("\n", (array) ($t['block'] ?? []))];
        }
        $sync = Cloud\CloudSync::forCurrentInstall();
        $before = $sync ? $sync->snapshot(['settings']) : null;
        if (!McpConnectorsPage::save($post)) {
            return ['status' => 'error', 'message' => 'Could not save. Try again.'];
        }
        if ($sync) {
            try {
                $sync->pushChanges($before, ['settings']);
            } catch (\Throwable $e) {
                // saved here; the next Sahdev page view sends it to Sahdev Cloud
            }
        }

        return ['message' => 'Saved. Sahdev AI uses it from the next account it works on.'] + self::get();
    }

    /** The changes Sahdev AI made through MCP in the last 48 hours, newest first, as Sahdev Cloud keeps them. */
    private static function actions(): array
    {
        $json = self::$actionsSource ? call_user_func(self::$actionsSource) : self::cloud()->mcpActions();

        return ['status' => 'success', 'actions' => array_values(array_filter((array) ($json['actions'] ?? []), 'is_array')),
            'keep_hours' => (int) ($json['keep_hours'] ?? 48)];
    }

    private static function again(int $adminId, array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        $op = ($in['op'] ?? '') === 'redo' ? 'redo' : 'undo';
        $serviceId = (int) ($in['service_id'] ?? 0);
        if ($id < 1) {
            return ['status' => 'error', 'message' => 'Which change?'];
        }
        if ($serviceId > 0) {
            McpBinding::connection($serviceId, $adminId, false, (string) ($in['cp_user'] ?? ''), null, true); // a full key with time left (and the admin's role allowed on that server)
        }
        $by = AccountProposals::adminActor($adminId) . ' (staff app)';
        $resp = self::$actionSink ? call_user_func(self::$actionSink, $id, $op, $by) : self::cloud()->mcpAction($id, $op, $by);
        $json = (array) ($resp['json'] ?? []);
        if (($resp['code'] ?? 0) === 200 && ($json['status'] ?? '') === 'success' && ($json['action']['outcome'] ?? '') === 'done') {
            return ['status' => 'success', 'message' => $op === 'undo' ? 'Undone.' : 'Made again.'];
        }

        return ['status' => 'error', 'message' => mb_strimwidth((string) ($json['message'] ?? $json['action']['error'] ?? 'Sahdev Cloud did not ' . $op . ' it.'), 0, 300, '…')];
    }

    private static function cloud(): Cloud\CloudProvider
    {
        $cloud = Cloud\CloudProvider::current();
        if (!$cloud) {
            throw new \RuntimeException('Sahdev Cloud is not connected.');
        }

        return $cloud;
    }
}
