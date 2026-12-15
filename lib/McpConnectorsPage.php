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

        $master = !empty($settings['mcp_tools_enabled']);
        $changes = !empty($settings['mcp_tools_changes']);
        $onCount = count(array_filter($servers, function ($s) { return !empty($s['enabled']); }));
        $fullCount = count(array_filter($servers, function ($s) { return !empty($s['enabled']) && $s['mode'] === 'full'; }));
        $roleSummary = function (array $ids) use ($roles, $e) {
            $names = [];
            foreach ($roles as $r) {
                if (in_array((int) $r['id'], $ids, true)) {
                    $names[] = $r['name'];
                }
            }
            return !$names ? 'All staff' : (count($names) < 3 ? $e(implode(', ', $names)) : count($names) . ' roles');
        };

        // 6.9.98: one page of toggles and compact server rows instead of a wide table; templates folded away.
        $h = IncidentCenterPage::assets() . self::styles() . '<div class="sahdev-ui sdv-ic sdv-mcp" style="padding:16px;max-width:1100px">';
        $h .= '<div class="ic-head"><div><h2 class="ic-title">MCP connectors</h2><div class="ic-status"><span class="ic-dot ' . ($master ? 'is-ok' : 'is-off') . '"></span><strong>' . ($master ? 'On' : 'Off') . '</strong>'
            . ' · ' . $onCount . ' of ' . count($servers) . ' servers · ' . ($master && $changes && $fullCount ? 'may change things on ' . $fullCount : 'looks only') . '</div></div></div>';
        $h .= '<p class="ic-hint">Sahdev AI looks into the cPanel account of the ticket, client or service a staff member has open, and, if you allow it, fixes it. '
            . 'Every change can be undone for 48 hours. A paid add-on in Sahdev Cloud; the same settings are in Sahdev Cloud › Portal › MCP connectors.</p>';
        if ($notice !== '') {
            $h .= '<div class="alert alert-info">' . $e($notice) . '</div>';
        }
        $h .= '<form method="post">' . $token . '<input type="hidden" name="mcp_save" value="1">';

        $h .= '<section class="ic-panel"><div class="ic-panel-head"><h3>Where Sahdev AI may use it</h3></div>';
        foreach (self::SWITCHES as $key => $text) {
            $default = in_array($key, ['mcp_tools_copilot', 'mcp_tools_fix_chat'], true);
            $on = array_key_exists($key, $settings) ? !empty($settings[$key]) : $default;
            $h .= '<div class="mcp-opt' . ($key === 'mcp_tools_enabled' ? '' : ' mcp-sub') . '"><input type="checkbox" class="mcp-sw" name="sw[' . $e($key) . ']" value="1" id="mcp-' . $e($key) . '"' . ($on ? ' checked' : '') . '>'
                . '<div><label for="mcp-' . $e($key) . '">' . $e($text[0]) . '</label><div class="ic-muted">' . $e($text[1]) . '</div></div></div>';
        }
        $hours = max(1, min(24, (int) ($settings['mcp_token_hours'] ?? 2)));
        $h .= '<details class="ic-more is-flat"><summary>More <span class="ic-meta">account key lasts ' . $hours . ' h</span></summary><div class="ic-more-body">'
            . '<label for="mcp-hours"><strong>Hours an account key lives</strong></label> <input type="number" min="1" max="24" class="form-control" style="width:90px;display:inline-block" name="token_hours" id="mcp-hours" value="' . $hours . '">'
            . '<div class="ic-muted">For each account WHMCS makes a cPanel key that stops working by itself. Sahdev makes a new one when it needs the account again.</div></div></details></section>';

        $h .= '<section class="ic-panel"><div class="ic-panel-head"><h3>Servers <span class="ic-meta" data-count>' . $onCount . ' of ' . count($servers) . ' on</span></h3>'
            . ($servers ? '<div class="ic-actions"><button type="button" class="ic-btn is-xs" data-all="1">All on</button><button type="button" class="ic-btn is-xs" data-all="0">All off</button></div>' : '') . '</div>';
        if (!$servers) {
            $h .= '<div class="ic-panel-body ic-muted">This WHMCS has no active cPanel servers.</div>';
        } else {
            $h .= '<div class="mcp-note ic-muted" data-mcp-looks' . ($changes ? ' hidden' : '') . '>"Allow changes" is off, so Sahdev AI only looks on every server.</div>';
            foreach ($servers as $s) {
                $id = (int) $s['id'];
                $n = 'servers[' . $id . ']';
                $h .= '<div class="mcp-srv' . ($s['enabled'] ? '' : ' is-off') . '">'
                    . '<input type="checkbox" class="mcp-sw" data-on name="' . $n . '[enabled]" value="1" aria-label="Use ' . $e($s['name']) . '"' . ($s['enabled'] ? ' checked' : '') . '>'
                    . '<div><strong>' . $e($s['name']) . '</strong><div class="ic-muted ic-mono">' . $e($s['hostname']) . '</div></div>'
                    . '<div class="mcp-seg" role="radiogroup" aria-label="What Sahdev AI may do on ' . $e($s['name']) . '">'
                    . '<input type="radio" id="mcp-m' . $id . 's" name="' . $n . '[mode]" value="safe"' . ($s['mode'] === 'full' ? '' : ' checked') . '><label for="mcp-m' . $id . 's">Looks only</label>'
                    . '<input type="radio" id="mcp-m' . $id . 'f" name="' . $n . '[mode]" value="full"' . ($s['mode'] === 'full' ? ' checked' : '') . '><label for="mcp-m' . $id . 'f">May change</label></div>'
                    . '<select name="' . $n . '[template]" aria-label="Block template for ' . $e($s['name']) . '"><option value="">No block template</option>';
                foreach ($templates as $t) {
                    $h .= '<option value="' . $e($t['key']) . '"' . ($s['template'] === $t['key'] ? ' selected' : '') . '>' . $e($t['name']) . '</option>';
                }
                $h .= '</select><details class="mcp-roles"><summary>Staff: <span data-roles>' . $roleSummary($s['roles']) . '</span></summary><div class="mcp-role-list">'
                    . '<span class="ic-muted">None ticked: all staff.</span>';
                foreach ($roles as $r) {
                    $h .= '<label><input type="checkbox" name="' . $n . '[roles][]" value="' . (int) $r['id'] . '"' . (in_array((int) $r['id'], $s['roles'], true) ? ' checked' : '') . '> ' . $e($r['name']) . '</label>';
                }
                $h .= '</div></details></div>';
            }
        }
        $h .= '</section>';

        $h .= '<details class="ic-more" style="margin-top:16px"><summary>Block templates <span class="ic-meta">' . count($templates) . ' · choose one per server above</span></summary><div class="ic-more-body">'
            . '<p class="ic-hint">Tool names, one per line. * matches anything, for example *delete*. "Only these" leaves every other tool out; "Never these" wins. '
            . 'Keys, sessions, run-anything tools and server-wide WHM tools are always blocked.</p>';
        $rows = $templates;
        $rows[] = ['key' => '', 'name' => '', 'looks_only' => false, 'ready' => false, 'allow' => [], 'block' => []]; // a new one
        foreach ($rows as $i => $t) {
            $new = $t['key'] === '';
            $h .= '<details class="ic-more"><summary>' . ($new ? '+ New template' : $e($t['name']))
                . ($t['ready'] ? ' <span class="ic-pill is-plain">Ready-made</span>' : '') . ($t['looks_only'] ? ' <span class="ic-pill is-plain">Looks only</span>' : '') . '</summary><div class="ic-more-body">'
                . '<input type="hidden" name="templates[' . $i . '][key]" value="' . $e($t['key']) . '">'
                . '<input type="hidden" name="templates[' . $i . '][ready]" value="' . ($t['ready'] ? '1' : '') . '">'
                . '<input type="text" class="form-control" style="max-width:320px;display:inline-block" name="templates[' . $i . '][name]" value="' . $e($t['name']) . '" placeholder="' . ($new ? 'Name of a new template' : '') . '" aria-label="Template name"> '
                . '<label style="font-weight:normal;margin-left:8px"><input type="checkbox" name="templates[' . $i . '][looks_only]" value="1"' . ($t['looks_only'] ? ' checked' : '') . '> Looks only</label>'
                . (!$new && !$t['ready'] ? '<label style="font-weight:normal;margin-left:8px"><input type="checkbox" name="templates[' . $i . '][delete]" value="1"> Delete</label>' : '')
                . '<div class="row" style="margin-top:8px"><div class="col-sm-6"><label class="small">Only these tools (empty: all)</label><textarea class="form-control" rows="3" style="font-family:monospace" name="templates[' . $i . '][allow]">' . $e(implode("\n", $t['allow'])) . '</textarea></div>'
                . '<div class="col-sm-6"><label class="small">Never these tools</label><textarea class="form-control" rows="3" style="font-family:monospace" name="templates[' . $i . '][block]">' . $e(implode("\n", $t['block'])) . '</textarea></div></div></div></details>';
        }
        $h .= '</div></details>';
        $h .= '<div class="mcp-save"><span class="ic-muted" data-dirty hidden>Unsaved changes</span><button type="submit" class="ic-btn is-primary">Save changes</button></div></form></div>' . self::script();

        return $h;
    }

    private static function styles(): string
    {
        return '<style>'
            // 6.9.99: the admin theme styles every checkbox under #contentarea (one id), so the switch rules carry it too.
            . '.sdv-mcp input.mcp-sw,#contentarea .sdv-mcp input.mcp-sw{-webkit-appearance:none;appearance:none;width:36px;height:20px;border:0;border-radius:999px;background:var(--ic-line) none;box-shadow:none;position:relative;cursor:pointer;flex:none;margin:2px 0 0;transition:background-color .15s}'
            . '.sdv-mcp input.mcp-sw::after{content:"";position:absolute;top:2px;left:2px;width:16px;height:16px;border-radius:50%;background:#fff;box-shadow:0 1px 2px rgb(0 0 0/.3);transition:transform .15s}'
            . '.sdv-mcp input.mcp-sw:checked,#contentarea .sdv-mcp input.mcp-sw:checked{background:var(--ic-accent) none}.sdv-mcp input.mcp-sw:checked::after{transform:translateX(16px)}'
            . '.sdv-mcp input.mcp-sw:focus-visible,#contentarea .sdv-mcp input.mcp-sw:focus-visible{outline:2px solid var(--ic-accent);outline-offset:2px;box-shadow:none}'
            . '.sdv-mcp .mcp-opt{display:flex;gap:14px;align-items:flex-start;padding:12px 18px;border-top:1px solid var(--ic-line)}'
            . '.sdv-mcp .ic-panel-head + .mcp-opt{border-top:0}.sdv-mcp .mcp-opt label{margin:0;font-weight:600;color:var(--ic-fg) !important}'
            . '.sdv-mcp .mcp-opt .ic-muted,.sdv-mcp .mcp-note{font-size:13px}.sdv-mcp .mcp-sub{padding-left:40px}.sdv-mcp .is-dim{opacity:.45}'
            . '.sdv-mcp .mcp-note{padding:10px 18px;background:var(--ic-warn-bg);color:var(--ic-warn)}'
            . '.sdv-mcp .mcp-srv{display:grid;grid-template-columns:auto minmax(150px,1fr) auto minmax(150px,200px) auto;gap:8px 14px;align-items:center;padding:12px 18px;border-top:1px solid var(--ic-line)}'
            . '.sdv-mcp .mcp-srv.is-off > :nth-child(n+3){opacity:.4}.sdv-mcp .mcp-srv .ic-mono{font-size:11.5px}'
            . '.sdv-mcp .mcp-seg{display:inline-flex;border:1px solid var(--ic-line);border-radius:9px;padding:2px;background:var(--ic-sand)}'
            . '.sdv-mcp .mcp-seg input{position:absolute;opacity:0;width:1px;height:1px;margin:0}'
            . '.sdv-mcp .mcp-seg label{margin:0;padding:4px 10px;border-radius:7px;font-size:12.5px;font-weight:500;color:var(--ic-mute) !important;cursor:pointer;white-space:nowrap}'
            . '.sdv-mcp .mcp-seg input:checked + label{background:var(--ic-sheet);color:var(--ic-fg) !important;box-shadow:0 1px 2px rgb(23 19 15/.12)}'
            . '.sdv-mcp .mcp-seg input:focus-visible + label{outline:2px solid var(--ic-accent)}'
            . '.sdv-mcp details.mcp-roles > summary{cursor:pointer;font-size:13px;color:var(--ic-link);white-space:nowrap}.sdv-mcp details.mcp-roles[open]{grid-column:2/-1}'
            . '.sdv-mcp .mcp-role-list{display:flex;flex-wrap:wrap;gap:6px 16px;padding:8px 0 2px}.sdv-mcp .mcp-role-list label{font-weight:400;margin:0;display:inline-flex;gap:6px;align-items:center}'
            . '.sdv-mcp .ic-more-body details.ic-more{margin:0 0 8px}'
            . '.sdv-mcp .mcp-save{position:sticky;bottom:0;z-index:2;display:flex;justify-content:flex-start;align-items:center;gap:12px;padding:12px 0;margin-top:8px;background:var(--ic-paper)}'
            . '@media (max-width:900px){.sdv-mcp .mcp-srv{grid-template-columns:auto 1fr}.sdv-mcp .mcp-srv > :nth-child(n+3){grid-column:2}}'
            . '</style>';
    }

    private static function script(): string
    {
        return <<<'HTML'
<script>(function () {
    var r = document.querySelector('.sdv-mcp');
    if (!r) { return; }
    function sync() {
        var m = r.querySelector('#mcp-mcp_tools_enabled'), ch = r.querySelector('#mcp-mcp_tools_changes'), note = r.querySelector('[data-mcp-looks]'), on = 0, all = 0;
        r.querySelectorAll('.mcp-sub').forEach(function (x) { x.classList.toggle('is-dim', !m.checked); });
        if (note) { note.hidden = ch.checked; }
        r.querySelectorAll('.mcp-srv').forEach(function (s) {
            var c = s.querySelector('input[data-on]'), names = [];
            all++; if (c.checked) { on++; }
            s.classList.toggle('is-off', !c.checked);
            s.querySelectorAll('.mcp-role-list input:checked').forEach(function (i) { names.push(i.parentNode.textContent.trim()); });
            s.querySelector('[data-roles]').textContent = !names.length ? 'All staff' : (names.length < 3 ? names.join(', ') : names.length + ' roles');
        });
        var count = r.querySelector('[data-count]');
        if (count) { count.textContent = on + ' of ' + all + ' on'; }
    }
    function dirty() { sync(); r.querySelector('[data-dirty]').hidden = false; }
    r.addEventListener('change', dirty);
    r.addEventListener('click', function (e) {
        var b = e.target.closest('[data-all]');
        if (!b) { return; }
        r.querySelectorAll('.mcp-srv input[data-on]').forEach(function (c) { c.checked = b.getAttribute('data-all') === '1'; });
        dirty();
    });
    sync();
})();</script>
HTML;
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
            $name = trim(McpServers::plain((string) ($t['name'] ?? '')));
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
