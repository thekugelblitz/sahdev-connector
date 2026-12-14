<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.81: WHMCS > Sahdev > Operations > MCP connectors. The switches for Sahdev AI's MCP tools, each cPanel server of
 * this WHMCS (on/off, mode, staff roles, block template) and the block templates. Saved in the settings row, so the
 * page wrapper (CloudSync::aroundPage) sends them to Sahdev Cloud, whose Portal > MCP connectors shows the same.
 */
class McpConnectorsPage
{
    const SWITCHES = [
        'mcp_tools_enabled' => ['Let Sahdev AI use MCP connectors', 'Off: the AI never calls them.'],
        'mcp_tools_copilot' => ['In Ops Copilot', 'On the ticket, client or service the admin is looking at.'],
        'mcp_tools_fix_chat' => ['In the fix chat', 'On the site the fix chat is about.'],
        'mcp_tools_changes' => ['Allow changes', 'Off: the AI only looks, even on servers in full mode. On: it may change things on servers in full mode; every change can be undone for 48 hours in Sahdev Cloud.'],
    ];

    public static function render(int $adminId): string
    {
        $notice = '';
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && isset($_POST['mcp_save'])) {
            check_token('WHMCS.admin.default');
            $notice = self::save($_POST) ? 'Saved. Sahdev AI uses it from the next account it works on.' : 'Could not save. Try again.';
        } else {
            self::snapshot(); // the portal lists the same servers and roles
        }
        $settings = (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
        $servers = McpServers::servers($settings);
        $templates = McpServers::templates($settings);
        $roles = McpServers::roles();
        $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $token = function_exists('generate_token') ? generate_token('form') : '';

        $h = '<div class="sahdev-ui sahdev-mcp" style="padding:16px;max-width:1100px">';
        $h .= '<h2>MCP connectors</h2><p class="text-muted">Let Sahdev AI look in, and if you allow it, change, a customer\'s cPanel account while staff work on their ticket. '
            . 'It reaches only the account of the ticket, client or service on the page. For each account WHMCS makes a cPanel key that stops working by itself after a few hours. '
            . 'The MCP connector itself is a paid add-on in Sahdev Cloud; these settings are the same as Sahdev Cloud › Portal › MCP connectors.</p>';
        if ($notice !== '') {
            $h .= '<div class="alert alert-info">' . $e($notice) . '</div>';
        }
        $h .= '<form method="post">' . $token . '<input type="hidden" name="mcp_save" value="1">';

        $h .= '<h3>Switches</h3><table class="table"><tbody>';
        foreach (self::SWITCHES as $key => $text) {
            $default = in_array($key, ['mcp_tools_copilot', 'mcp_tools_fix_chat'], true);
            $on = array_key_exists($key, $settings) ? !empty($settings[$key]) : $default;
            $h .= '<tr><td style="width:40px"><input type="checkbox" name="sw[' . $e($key) . ']" value="1" id="mcp-' . $e($key) . '"' . ($on ? ' checked' : '') . '></td>'
                . '<td><label for="mcp-' . $e($key) . '"><strong>' . $e($text[0]) . '</strong></label><div class="text-muted small">' . $e($text[1]) . '</div></td></tr>';
        }
        $hours = max(1, min(24, (int) ($settings['mcp_token_hours'] ?? 2)));
        $h .= '<tr><td></td><td><label for="mcp-hours"><strong>Hours an account key lives</strong></label> <input type="number" min="1" max="24" class="form-control" style="width:90px;display:inline-block" name="token_hours" id="mcp-hours" value="' . $hours . '">'
            . '<div class="text-muted small">Sahdev makes a new key when it needs the account again.</div></td></tr></tbody></table>';

        $h .= '<h3>Servers</h3>';
        if (!$servers) {
            $h .= '<p class="text-muted">This WHMCS has no active cPanel servers.</p>';
        } else {
            $h .= '<table class="table table-striped"><thead><tr><th>Server</th><th>On</th><th>Mode</th><th>Staff roles (none ticked: all)</th><th>Block template</th></tr></thead><tbody>';
            foreach ($servers as $s) {
                $id = (int) $s['id'];
                $h .= '<tr><td><strong>' . $e($s['name']) . '</strong><div class="text-muted small">' . $e($s['hostname']) . '</div></td>'
                    . '<td><input type="checkbox" name="servers[' . $id . '][enabled]" value="1" aria-label="Use ' . $e($s['name']) . '"' . ($s['enabled'] ? ' checked' : '') . '></td>'
                    . '<td><select class="form-control" name="servers[' . $id . '][mode]" aria-label="Mode for ' . $e($s['name']) . '">'
                    . '<option value="safe"' . ($s['mode'] === 'safe' ? ' selected' : '') . '>Safe: looks only</option>'
                    . '<option value="full"' . ($s['mode'] === 'full' ? ' selected' : '') . '>Full: may change things</option></select></td><td>';
                foreach ($roles as $r) {
                    $h .= '<label class="small" style="display:block;font-weight:normal"><input type="checkbox" name="servers[' . $id . '][roles][]" value="' . (int) $r['id'] . '"'
                        . (in_array((int) $r['id'], $s['roles'], true) ? ' checked' : '') . '> ' . $e($r['name']) . '</label>';
                }
                $h .= '</td><td><select class="form-control" name="servers[' . $id . '][template]" aria-label="Block template for ' . $e($s['name']) . '"><option value="">None</option>';
                foreach ($templates as $t) {
                    $h .= '<option value="' . $e($t['key']) . '"' . ($s['template'] === $t['key'] ? ' selected' : '') . '>' . $e($t['name']) . '</option>';
                }
                $h .= '</select></td></tr>';
            }
            $h .= '</tbody></table>';
        }

        $h .= '<h3>Block templates</h3><p class="text-muted small">Tool names, one per line. * matches anything, for example *delete*. '
            . '"Only these" leaves every other tool out; "Never these" wins. Keys, sessions, run-anything tools and server-wide WHM tools are always blocked.</p>';
        $rows = $templates;
        $rows[] = ['key' => '', 'name' => '', 'looks_only' => false, 'ready' => false, 'allow' => [], 'block' => []]; // a new one
        foreach ($rows as $i => $t) {
            $new = $t['key'] === '';
            $h .= '<div class="panel panel-default" style="padding:12px;margin-bottom:10px">'
                . '<input type="hidden" name="templates[' . $i . '][key]" value="' . $e($t['key']) . '">'
                . '<input type="hidden" name="templates[' . $i . '][ready]" value="' . ($t['ready'] ? '1' : '') . '">'
                . '<input type="text" class="form-control" style="max-width:320px;display:inline-block" name="templates[' . $i . '][name]" value="' . $e($t['name']) . '" placeholder="' . ($new ? 'Name of a new template' : '') . '" aria-label="Template name"> '
                . ($t['ready'] ? '<span class="label label-default">Ready-made</span> ' : '')
                . '<label style="font-weight:normal;margin-left:8px"><input type="checkbox" name="templates[' . $i . '][looks_only]" value="1"' . ($t['looks_only'] ? ' checked' : '') . '> Looks only</label>'
                . (!$new && !$t['ready'] ? '<label style="font-weight:normal;margin-left:8px"><input type="checkbox" name="templates[' . $i . '][delete]" value="1"> Delete</label>' : '')
                . '<div class="row" style="margin-top:8px"><div class="col-sm-6"><label class="small">Only these tools (empty: all)</label><textarea class="form-control" rows="3" style="font-family:monospace" name="templates[' . $i . '][allow]">' . $e(implode("\n", $t['allow'])) . '</textarea></div>'
                . '<div class="col-sm-6"><label class="small">Never these tools</label><textarea class="form-control" rows="3" style="font-family:monospace" name="templates[' . $i . '][block]">' . $e(implode("\n", $t['block'])) . '</textarea></div></div></div>';
        }
        $h .= '<button type="submit" class="btn btn-primary">Save</button></form></div>';

        return $h;
    }

    /** Stores the form. Returns false when the settings row could not be written. */
    public static function save(array $post): bool
    {
        $values = [];
        foreach (array_keys(self::SWITCHES) as $key) {
            $values[$key] = !empty($post['sw'][$key]) ? 1 : 0;
        }
        $values['mcp_token_hours'] = max(1, min(24, (int) ($post['token_hours'] ?? 2)));
        $templates = [];
        foreach ((array) ($post['templates'] ?? []) as $t) {
            $t = (array) $t;
            $name = trim((string) ($t['name'] ?? ''));
            if (!empty($t['delete']) || $name === '') {
                continue;
            }
            $key = (string) ($t['key'] ?? '');
            if ($key === '') {
                $key = 'own_' . substr(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), 0, 24) . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
            }
            $templates[] = ['key' => $key, 'name' => $name, 'looks_only' => !empty($t['looks_only']), 'ready' => !empty($t['ready']),
                'allow' => McpServers::patterns($t['allow'] ?? ''), 'block' => McpServers::patterns($t['block'] ?? '')];
        }
        $servers = [];
        foreach ((array) ($post['servers'] ?? []) as $id => $s) {
            $s = (array) $s;
            $servers[] = ['id' => (int) $id, 'enabled' => !empty($s['enabled']), 'mode' => ($s['mode'] ?? '') === 'full' ? 'full' : 'safe',
                'roles' => array_map('intval', (array) ($s['roles'] ?? [])), 'template' => (string) ($s['template'] ?? '')];
        }
        try {
            Capsule::table('tblsahdevcli_settings')->update($values + McpServers::store($servers, $templates));

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Writes this WHMCS's server and role names into the synced setting when they changed. */
    public static function snapshot(): void
    {
        try {
            $settings = (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
            $next = McpServers::store(McpServers::servers($settings), McpServers::templates($settings));
            $update = [];
            foreach ($next as $k => $v) {
                if ((string) ($settings[$k] ?? '') !== $v) {
                    $update[$k] = $v;
                }
            }
            if ($update) {
                Capsule::table('tblsahdevcli_settings')->update($update);
            }
        } catch (\Throwable $e) {
            // shown from the stored copy
        }
    }
}
