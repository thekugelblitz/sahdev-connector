<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/MonitorRules.php';

/**
 * HTML for "Monitoring rules" on the Incident & Server Monitoring page: templates (rule sets applied to many servers),
 * which template each server uses, and each server's checks with the rule in force and a per-server choice.
 * Every form posts monitor_action to AdminController::incidents(), which checks the permission and CSRF.
 */
class MonitorRulesPage
{
    /**
     * @param array $ctx action_url (escaped), csrf (token HTML), can_manage, servers (rows with server_id, server_name, server_type),
     *                   test (optional: ServerTelemetryService::testServer() result to show at the top),
     *                   compare (optional: MonitorRules::compare() result for "Build a template from servers")
     */
    public static function render(array $ctx): string
    {
        MonitorRules::ensureSchema();
        try {
            $templates = MonitorRules::templates();
            $rules = Capsule::table(MonitorRules::RULES)->orderBy('kind')->orderBy('id')->get()->all();
            $sids = array_map(function ($s) { return (int) $s->server_id; }, $ctx['servers']);
            $detail = MonitorRules::assignmentDetail($sids);
            $assign = array_map(function ($d) { return $d['template']; }, $detail);
            $custom = Capsule::table(MonitorRules::CUSTOM)->orderBy('id')->get()->all();
            $roleTpl = Capsule::table(MonitorRules::ROLE_TEMPLATES)->pluck('template_id', 'role')->all();
            $stats = [];
            foreach (Capsule::table('tblsahdevcli_server_telemetry')->whereIn('server_id', $sids ?: [0])->pluck('server_stats_json', 'server_id')->all() as $sid => $json) {
                $stats[(int) $sid] = (array) json_decode((string) $json, true);
            }
            $checks = [];
            foreach (Capsule::table(MonitorRules::CHECKS)->whereIn('server_id', $sids ?: [0])->orderBy('kind')->orderBy('name')->get() as $c) {
                $checks[(int) $c->server_id][] = $c;
            }
        } catch (\Throwable $e) {
            return '<div class="alert alert-warning">Monitoring rules are not available yet: ' . self::e($e->getMessage()) . '</div>';
        }
        $manage = !empty($ctx['can_manage']);
        $used = array_count_values($assign);
        $names = [];
        foreach ($templates as $t) {
            $names[(int) $t->id] = (string) $t->name;
        }

        $h = '<section class="ic-panel ic-rules" id="sdvMonitoringRules"><div class="ic-panel-head"><h3><i class="fas fa-sliders-h" aria-hidden="true"></i> Monitoring rules</h3></div>'
            . '<div class="ic-panel-body"><p class="ic-hint">What each server check means and what it does. A template is a set of rules: apply it to many servers, and a change to the template reaches all of them at the next poll. A choice on one server wins over its template.</p>';
        if (!empty($ctx['test'])) {
            $h .= self::testPanel($ctx['test'], $ctx);
        }

        // Templates and their rules.
        $h .= '<h4 style="margin-top: 0;">Templates</h4>';
        $datalist = 'sdvMonPatterns';
        $h .= '<datalist id="' . $datalist . '"><option value="*">';
        foreach (MonitorRules::CATEGORY_NAMES as $cat => $label) {
            $h .= '<option value="category:' . $cat . '">' . self::e($label) . '</option>';
        }
        $seen = [];
        foreach ($checks as $list) {
            foreach ($list as $c) {
                if ($c->kind === 'service' || $c->kind === 'disk') {
                    $seen[$c->name] = true;
                }
            }
        }
        foreach (array_keys($seen + array_fill_keys(array_keys(MonitorRules::CATEGORIES), true)) as $n) {
            $h .= '<option value="' . self::e($n) . '">';
        }
        $h .= '</datalist>';
        foreach ($templates as $t) {
            $tid = (int) $t->id;
            $h .= '<div class="ic-card ic-rules-template">'
                . '<div class="ic-card-head" style="align-items: center; flex-wrap: wrap;"><div><strong style="font-size: 15px;">' . DisplayText::label($t->name) . '</strong> '
                . ($t->is_default ? '<span class="label label-primary">Default</span> ' : '')
                . '<span class="text-muted" style="font-size: 12px;">used by ' . (int) ($used[$tid] ?? 0) . ' server(s)' . ($t->is_default ? ', and by any server without a template' : '') . '</span></div>';
            if ($manage) {
                $h .= '<div style="display: flex; gap: 6px; flex-wrap: wrap;">'
                    . self::form('template_rename', ['id' => $tid], $ctx, '<input type="text" name="name" class="form-control input-sm" style="width: 170px;" maxlength="100" value="' . self::e($t->name) . '" aria-label="Template name" /> <button type="submit" class="btn btn-default btn-sm">Rename</button>', 'display: flex; gap: 4px;')
                    . self::form('template_copy', ['id' => $tid], $ctx, '<button type="submit" class="btn btn-default btn-sm"><i class="fas fa-copy"></i> Duplicate</button>')
                    . (!$t->is_default ? self::form('template_default', ['id' => $tid], $ctx, '<button type="submit" class="btn btn-default btn-sm">Make default</button>')
                        . self::form('template_delete', ['id' => $tid], $ctx, '<button type="submit" class="btn btn-danger btn-sm" onclick="return confirm(\'Delete this template? Its servers will use the default template.\');"><i class="fas fa-trash"></i> Delete</button>') : '')
                    . '</div>';
            }
            $h .= '</div>' . self::rulesTable(array_values(array_filter($rules, function ($r) use ($tid) { return $r->server_id === null && (int) $r->template_id === $tid; })), $ctx, ['template_id' => $tid], $datalist)
                . self::customTable(array_values(array_filter($custom, function ($c) use ($tid) { return $c->server_id === null && (int) $c->template_id === $tid; })), $ctx, ['template_id' => $tid],
                    'Run from WHMCS for every server using this template. Use {host} for each server\'s hostname or IP.')
                . '</div>';
        }
        if ($manage) {
            $h .= self::form('template_new', [], $ctx, '<input type="text" name="name" class="form-control input-sm" style="width: 220px;" maxlength="100" placeholder="New template name" aria-label="New template name" /> '
                . '<button type="submit" class="btn btn-default btn-sm"><i class="fas fa-plus"></i> New template (copies the default)</button>', 'display: flex; gap: 6px; margin-bottom: 20px;');
        }

        // Build a template from servers: compare what they report, decide per check, save.
        if ($manage) {
            $h .= self::builder($ctx, $detail, $stats, $checks);
        }

        // Templates by server role: servers without their own template follow their role's.
        $roleCount = array_count_values(array_map(function ($d) { return $d['role']; }, $detail));
        $h .= '<h4>Templates by server role</h4><p class="text-muted" style="font-size: 12px;">Servers without their own template use the template of their role (set in Manage Servers &amp; Roles, or detected), including servers added later.</p>';
        $roleRows = '';
        foreach (MonitorRules::ROLES as $role => $label) {
            $sel = '<select name="roles[' . $role . ']" class="form-control input-sm" style="width: auto;" aria-label="Template for ' . self::e($label) . '"' . ($manage ? '' : ' disabled') . '><option value="0">Default template</option>';
            foreach ($templates as $t) {
                $sel .= '<option value="' . (int) $t->id . '"' . ((int) ($roleTpl[$role] ?? 0) === (int) $t->id ? ' selected' : '') . '>' . DisplayText::label($t->name) . '</option>';
            }
            $roleRows .= '<tr><td>' . self::e($label) . '</td><td>' . (int) ($roleCount[$role] ?? 0) . '</td><td>' . $sel . '</select></td></tr>';
        }
        $roleTable = '<table class="table table-condensed" style="font-size: 12px; width: auto;"><thead><tr><th>Role</th><th>Servers</th><th>Template</th></tr></thead><tbody>' . $roleRows . '</tbody></table>';
        $h .= $manage ? self::form('role_save', [], $ctx, $roleTable . '<button type="submit" class="btn btn-primary btn-sm">Save role templates</button>', 'margin-bottom: 20px;') : $roleTable;

        // Servers: which template, what they report now, and per-server choices.
        $h .= '<h4>Servers</h4>';
        if (!$ctx['servers']) {
            return $h . '<p class="text-muted">No active servers in WHMCS.</p></div></section>';
        }
        $options = function ($selected) use ($templates) {
            $o = '';
            foreach ($templates as $t) {
                $o .= '<option value="' . (int) $t->id . '"' . ((int) $t->id === (int) $selected ? ' selected' : '') . '>' . DisplayText::label($t->name) . '</option>';
            }
            return $o;
        };
        if ($manage) {
            $h .= '<form method="post" action="' . $ctx['action_url'] . '" id="sdvMonAssign" style="display: flex; gap: 6px; align-items: center; margin-bottom: 8px;">' . $ctx['csrf']
                . '<input type="hidden" name="monitor_action" value="assign" /><label for="sdvMonAssignTpl" style="margin: 0; font-weight: normal;">Apply template</label>'
                . '<select id="sdvMonAssignTpl" name="template_id" class="form-control input-sm" style="width: auto;">' . $options(-1) . '<option value="0">Use role template (remove own template)</option></select>'
                . '<span>to the servers ticked below</span> <button type="submit" class="btn btn-primary btn-sm">Apply</button></form>';
        }
        $h .= '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px;"><thead><tr>' . ($manage ? '<th><span class="sr-only">Select</span></th>' : '')
            . '<th>Server</th><th>Panel / role</th><th>Template</th><th>What Sahdev can read</th><th>Now</th>' . ($manage ? '<th></th>' : '') . '</tr></thead><tbody>';
        foreach ($ctx['servers'] as $s) {
            $sid = (int) $s->server_id;
            $list = $checks[$sid] ?? [];
            $incidents = count(array_filter($list, function ($c) { return (int) $c->alerted === 1; }));
            $warn = count(array_filter($list, function ($c) { return (int) $c->alerted === 0 && $c->level !== 'none'; }));
            $h .= '<tr>' . ($manage ? '<td><input type="checkbox" name="server_ids[]" value="' . $sid . '" form="sdvMonAssign" aria-label="Select ' . self::e($s->server_name) . '" /></td>' : '')
                . '<td><a href="#sdvMonServer' . $sid . '">' . DisplayText::label($s->server_name) . '</a></td><td>' . self::e($s->server_type) . ' / ' . self::e(MonitorRules::ROLES[$detail[$sid]['role'] ?? 'other'] ?? '') . '</td>'
                . '<td>' . DisplayText::label($names[$assign[$sid] ?? 0] ?? '') . ' <span class="text-muted">(' . ['server' => 'set here', 'role' => 'from role', 'default' => 'default'][$detail[$sid]['via'] ?? 'default'] . ')</span></td>'
                . '<td>' . self::readable($stats[$sid] ?? []) . '</td><td>'
                . (!$list ? '<span class="text-muted">Not checked yet</span>'
                    : ($incidents ? '<span class="label label-danger">' . $incidents . ' incident</span> ' : '') . ($warn ? '<span class="label label-warning">' . $warn . ' warning</span> ' : '')
                    . (!$incidents && !$warn ? '<span class="label label-success">All OK</span>' : ''))
                . '</td>' . ($manage ? '<td>' . self::form('test', ['server_id' => $sid], $ctx, '<button type="submit" class="btn btn-default btn-xs" title="Runs every check live and shows the answers. Saves nothing."><i class="fas fa-vial"></i> Test now</button>') . '</td>' : '')
                . '</tr>';
        }
        $h .= '</tbody></table></div>';

        foreach ($ctx['servers'] as $s) {
            $sid = (int) $s->server_id;
            $list = $checks[$sid] ?? [];
            $serverRules = MonitorRules::rulesFor($sid);
            $h .= '<details class="ic-more" id="sdvMonServer' . $sid . '"><summary>' . DisplayText::label($s->server_name)
                . ' <span class="ic-meta">(' . count($list) . ' checks, template ' . DisplayText::label($names[$assign[$sid] ?? 0] ?? '') . ')</span></summary>';
            $ownCustom = self::customTable(array_values(array_filter($custom, function ($c) use ($sid) { return (int) $c->server_id === $sid; })), $ctx, ['server_id' => $sid],
                'Run from WHMCS for this server only. Use {host} for its hostname or IP.');
            if (!$list) {
                $h .= '<p class="text-muted" style="margin: 8px 0;">No checks yet: they appear after the next poll. Test now shows them at once.</p>' . $ownCustom . '</details>';
                continue;
            }
            $h .= '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px; margin: 6px 0;"><thead><tr><th>Check</th><th>What it is</th><th>Now</th><th>Rule in force</th>'
                . ($manage ? '<th>On this server</th>' : '') . '</tr></thead><tbody>';
            foreach ($list as $c) {
                $res = MonitorRules::resolve(['kind' => $c->kind, 'name' => $c->name, 'state' => $c->state, 'value' => $c->value], $serverRules);
                $own = array_values(array_filter($serverRules, function ($r) use ($c) { return $r->server_id !== null && $r->kind === $c->kind && strtolower($r->pattern) === strtolower($c->name); }));
                $cat = $c->kind === 'service' ? MonitorRules::category($c->name) : '';
                $what = $c->kind === 'service' ? ($cat !== '' ? MonitorRules::CATEGORY_NAMES[$cat] : '<em>Not decided yet</em>') : self::e(ucfirst($c->kind));
                $inForce = $res['rules'] ? implode('<br>', array_map(function ($r) { return ($r->server_id !== null ? 'This server: ' : 'Template: ') . self::e(MonitorRules::describe($r)); }, $res['rules'])) : '<span class="text-muted">No rule</span>';
                $h .= '<tr><td>' . DisplayText::label($c->kind === 'disk' ? 'Disk ' . $c->name : $c->name) . '</td><td>' . $what . '</td><td>' . self::now($c) . '</td><td>' . $inForce . '</td>';
                if ($manage) {
                    $current = $own ? $own[0]->action : 'template';
                    $sel = '<select name="rule_action" class="form-control input-sm" style="width: auto;" aria-label="On this server">';
                    foreach (['template' => 'Follow template', 'incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore'] as $v => $l) {
                        $sel .= '<option value="' . $v . '"' . ($v === $current ? ' selected' : '') . '>' . $l . '</option>';
                    }
                    $h .= '<td><div style="display: flex; gap: 4px; align-items: center; flex-wrap: wrap;">'
                        . self::form('override', ['server_id' => $sid, 'kind' => $c->kind, 'name' => $c->name], $ctx, $sel . '</select> <button type="submit" class="btn btn-default btn-xs">Save</button>', 'display: flex; gap: 4px; align-items: center;')
                        . self::checkActions($c, $sid, $ctx) . '</div></td>';
                }
                $h .= '</tr>';
            }
            $h .= '</tbody></table></div>' . $ownCustom . '</details>';
        }

        return $h . '</div></section>';
    }

    /** Pick servers (or a whole role), compare their checks, and save the decisions as a new template. */
    private static function builder(array $ctx, array $detail, array $stats, array $checks): string
    {
        // Tucked away until needed (owner, 6.8.0): it opens by itself when a comparison is on screen.
        $h = '<details class="ic-more" id="sdvMonBuilder"' . (!empty($ctx['compare']) ? ' open' : '') . '><summary><i class="fas fa-columns" aria-hidden="true"></i> Build a template from servers'
            . ' <span class="ic-meta">Compare servers and save what they report as a template</span></summary><div class="ic-more-body"><p class="ic-hint">Tick servers, or compare a whole role. Sahdev lists every service, disk and value their last poll found, which are on all of them and which only on some. Choose what each one does, name the template and save: those servers then follow it.</p>';
        $roles = '';
        foreach (array_count_values(array_map(function ($d) { return $d['role']; }, $detail)) as $role => $n) {
            $roles .= self::form('compare', ['role' => $role], $ctx, '<button type="submit" class="btn btn-default btn-xs">All ' . self::e(MonitorRules::ROLES[$role] ?? $role) . ' (' . (int) $n . ')</button>');
        }
        $boxes = '';
        foreach ($ctx['servers'] as $s) {
            $sid = (int) $s->server_id;
            $boxes .= '<label style="font-weight: normal; margin-right: 14px; white-space: nowrap;"><input type="checkbox" name="server_ids[]" value="' . $sid . '" form="sdvMonCompare" /> '
                . DisplayText::label($s->server_name) . ' <span class="text-muted">(' . self::e(MonitorRules::ROLES[$detail[$sid]['role'] ?? 'other'] ?? '') . ', ' . count($checks[$sid] ?? []) . ' checks)</span></label>';
        }
        $h .= '<div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center; margin-bottom: 6px;"><span>Compare:</span>' . $roles . '</div>'
            . '<form method="post" action="' . $ctx['action_url'] . '" id="sdvMonCompare" style="margin: 0;">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="compare" /></form>'
            . '<div style="margin-bottom: 6px;">' . $boxes . '</div><button type="submit" form="sdvMonCompare" class="btn btn-default btn-sm" style="margin-bottom: 14px;"><i class="fas fa-columns"></i> Compare ticked servers</button>';
        if (!empty($ctx['compare'])) {
            $h .= self::compareTable($ctx['compare'], $ctx);
        }

        return $h . '</div></details>';
    }

    /** The comparison: per check, where it is, how it is now, and the choice to save into the new template. */
    private static function compareTable(array $c, array $ctx): string
    {
        if (empty($c['ok'])) {
            return '<div class="alert alert-warning">' . self::e($c['message'] ?? 'Nothing to compare.') . '</div>';
        }
        $total = (int) $c['total'];
        $h = '<div style="border: 2px solid #805ad5; border-radius: 6px; padding: 12px; margin-bottom: 18px;"><strong>Comparing ' . $total . ' server(s):</strong><ul style="margin: 4px 0 8px; font-size: 12px;">';
        foreach ($c['servers'] as $sv) {
            $h .= '<li>' . DisplayText::label($sv['name']) . ' <span class="text-muted">(' . self::e(MonitorRules::ROLES[$sv['role']] ?? $sv['role']) . ', ' . (int) $sv['checks'] . ' checks, last poll ' . self::e($sv['polled'] !== '' ? substr($sv['polled'], 0, 16) : 'never') . ')</span>';
            foreach ($sv['notes'] as $n) {
                $h .= '<br><span class="text-warning"><i class="fas fa-exclamation-triangle"></i> ' . self::e($n) . '</span>';
            }
            $h .= '</li>';
        }
        $h .= '</ul>';
        if (!$c['rows']) {
            return $h . '<p class="text-muted">No checks yet for these servers: poll them first (Poll Servers Now).</p></div>';
        }
        $fid = 'sdvMonBuild';
        $h .= '<form method="post" action="' . $ctx['action_url'] . '" id="' . $fid . '" style="margin: 0;">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="template_from_servers" />';
        foreach (array_keys($c['servers']) as $sid) {
            $h .= '<input type="hidden" name="server_ids[]" value="' . (int) $sid . '" />';
        }
        $h .= '</form><div class="table-responsive"><table class="table table-condensed" style="font-size: 12px; margin: 0 0 8px;"><thead><tr><th>Check</th><th>What it is</th><th>Found on</th><th>Now</th><th>Action</th><th>Limit</th><th>For (min)</th><th>Severity</th></tr></thead><tbody>';
        $group = null;
        foreach ($c['rows'] as $i => $r) {
            $all = $r['count'] === $total;
            if ($group !== $all) {
                $group = $all;
                $h .= '<tr><td colspan="8" style="background: rgba(128,90,213,.08); font-weight: 600;">' . ($all ? 'On all ' . $total . ' servers' : 'Only on some servers') . '</td></tr>';
            }
            $where = $all ? 'All' : implode(', ', array_map(function ($sid) use ($c) { return $c['servers'][$sid]['name']; }, array_keys($r['on'])));
            $value = !in_array($r['kind'], MonitorRules::STATE_KINDS, true);
            if ($value) {
                $vals = array_filter(array_map(function ($o) { return $o['value']; }, $r['on']), function ($v) { return $v !== null; });
                $now = $vals ? self::num(min($vals)) . (count($vals) > 1 && min($vals) != max($vals) ? '–' . self::num(max($vals)) : '') . ($r['kind'] === 'load' ? '× CPUs' : '%') : '-';
            } else {
                $counts = array_count_values(array_map(function ($o) { return $o['state']; }, $r['on']));
                $words = ['ok' => 'up', 'problem' => 'down', 'off' => 'off', 'unknown' => 'unknown'];
                $now = implode(', ', array_map(function ($st, $n) use ($words) { return ($words[$st] ?? $st) . ' on ' . $n; }, array_keys($counts), $counts));
            }
            $p = "rows[{$i}]";
            $sg = $r['suggest'];
            $sel = '<select name="' . $p . '[rule_action]" form="' . $fid . '" class="form-control input-sm" style="width: auto;" aria-label="Action">';
            foreach (['incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore', 'fallback' => 'Leave to the general rules'] as $v => $l) {
                $sel .= '<option value="' . $v . '"' . ($v === $sg['rule_action'] ? ' selected' : '') . '>' . $l . '</option>';
            }
            $sev = '<select name="' . $p . '[severity]" form="' . $fid . '" class="form-control input-sm" style="width: auto;" aria-label="Severity">';
            foreach (MonitorRules::SEVERITIES as $v) {
                $sev .= '<option value="' . $v . '"' . ($v === $sg['severity'] ? ' selected' : '') . '>' . $v . '</option>';
            }
            $h .= '<tr><td>' . DisplayText::label(($r['kind'] === 'disk' ? 'Disk ' : '') . $r['name'])
                . '<input type="hidden" name="' . $p . '[kind]" value="' . self::e($r['kind']) . '" form="' . $fid . '" /><input type="hidden" name="' . $p . '[name]" value="' . self::e($r['name']) . '" form="' . $fid . '" /></td>'
                . '<td>' . ($r['kind'] === 'service' ? ($r['category'] !== '' ? self::e(MonitorRules::CATEGORY_NAMES[$r['category']]) : '<em>Not decided yet</em>') : self::e(ucfirst($r['kind']))) . '</td>'
                . '<td>' . ($all ? 'All' : (int) $r['count'] . ' of ' . $total . ': ' . DisplayText::label($where)) . '</td><td>' . self::e($now) . '</td><td>' . $sel . '</select></td>'
                . '<td>' . ($value ? '<input type="number" name="' . $p . '[threshold]" form="' . $fid . '" step="0.1" min="0" max="100" value="' . self::e(self::num($sg['threshold'] ?? ($r['kind'] === 'load' ? 3 : 90))) . '" class="form-control input-sm" style="width: 70px;" aria-label="Limit" />' : '<span class="text-muted">When down</span>') . '</td>'
                . '<td><input type="number" name="' . $p . '[for_minutes]" form="' . $fid . '" min="0" max="1440" value="' . (int) $sg['for_minutes'] . '" class="form-control input-sm" style="width: 65px;" aria-label="Minutes" /></td>'
                . '<td>' . $sev . '</select></td></tr>';
        }
        $h .= '</tbody></table></div><div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">'
            . '<input type="text" name="name" form="' . $fid . '" maxlength="100" placeholder="New template name" class="form-control input-sm" style="width: 220px;" aria-label="New template name" required />'
            . '<label style="font-weight: normal; margin: 0;"><input type="checkbox" name="apply" value="1" form="' . $fid . '" checked /> Apply it to these ' . $total . ' server(s)</label>'
            . '<button type="submit" form="' . $fid . '" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Save as template</button>'
            . '<span class="text-muted" style="font-size: 12px;">Anything new later (a service or disk not listed here) follows the default template\'s general rules.</span></div></div>';

        return $h;
    }

    /** "What Sahdev can read" for a server: sources, the login's level, and what the panel refused. */
    private static function readable(array $stats): string
    {
        $h = '';
        foreach ((array) ($stats['sources'] ?? []) as $line) {
            $h .= self::e($line) . '<br>';
        }
        foreach ((array) ($stats['notes'] ?? []) as $line) {
            $h .= '<span class="text-warning"><i class="fas fa-exclamation-triangle"></i> ' . self::e($line) . '</span><br>';
        }

        return $h !== '' ? $h : '<span class="text-muted">Not polled with 6.4 yet</span>';
    }

    /** Custom checks of a template or a server, each row its own form, plus an add row. */
    private static function customTable(array $list, array $ctx, array $owner, string $hint): string
    {
        $manage = !empty($ctx['can_manage']);
        if (!$list && !$manage) {
            return '';
        }
        $h = '<div style="margin-top: 10px;"><strong style="font-size: 13px;">Custom checks</strong> <span class="text-muted" style="font-size: 12px;">' . self::e($hint) . '</span>'
            . '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px; margin: 4px 0 0;"><thead><tr><th>Type</th><th>Name</th><th>Target</th><th>Port</th><th>Expect</th><th>For (min)</th><th>Action</th><th>Severity</th><th>On</th>'
            . ($manage ? '<th></th>' : '') . '</tr></thead><tbody>';
        $forms = '';
        $rows = $list;
        if ($manage) {
            $rows[] = (object) ['id' => 0, 'type' => 'port', 'label' => '', 'target' => '{host}', 'port' => null, 'expect' => '', 'for_minutes' => 5, 'action' => 'incident', 'severity' => 'High', 'enabled' => 1];
        }
        foreach ($rows as $c) {
            $id = (int) $c->id;
            if (!$manage) {
                $h .= '<tr><td>' . self::e(MonitorRules::CUSTOM_TYPES[$c->type] ?? $c->type) . '</td><td>' . DisplayText::label($c->label) . '</td><td>' . self::e($c->target) . '</td><td>' . self::e($c->port) . '</td><td>' . self::e($c->expect) . '</td>'
                    . '<td>' . (int) $c->for_minutes . '</td><td>' . self::e($c->action) . '</td><td>' . self::e($c->severity) . '</td><td>' . ($c->enabled ? 'Yes' : 'No') . '</td></tr>';
                continue;
            }
            $fid = 'sdvMonCustom' . ($id ?: 'New' . md5(json_encode($owner)));
            $forms .= '<form method="post" action="' . $ctx['action_url'] . '" id="' . $fid . '">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="custom_save" /><input type="hidden" name="id" value="' . $id . '" />'
                . '<input type="hidden" name="enabled" value="0" />';
            foreach ($owner as $k => $v) {
                $forms .= '<input type="hidden" name="' . self::e($k) . '" value="' . (int) $v . '" />';
            }
            $forms .= '</form>' . ($id ? '<form method="post" action="' . $ctx['action_url'] . '" id="' . $fid . 'd">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="custom_delete" /><input type="hidden" name="id" value="' . $id . '" /></form>' : '');
            $in = function ($name, $value, $width, $placeholder = '', $type = 'text') use ($fid) {
                return '<input type="' . $type . '" name="' . $name . '" form="' . $fid . '" value="' . self::e($value) . '" placeholder="' . self::e($placeholder) . '" class="form-control input-sm" style="width: ' . $width . 'px;" aria-label="' . ucfirst($name) . '" />';
            };
            $h .= '<tr><td>' . self::select('type', MonitorRules::CUSTOM_TYPES, (string) $c->type, $fid) . '</td>'
                . '<td>' . $in('label', $c->label, 130, 'e.g. MySQL port') . '</td><td>' . $in('target', $c->target, 170, '{host}, IP, name or https://…') . '</td>'
                . '<td>' . $in('port', $c->port, 70, 'port', 'number') . '</td><td>' . $in('expect', $c->expect, 110, 'code, word or IP') . '</td>'
                . '<td>' . $in('for_minutes', $c->for_minutes, 65, '', 'number') . '</td>'
                . '<td>' . self::select('rule_action', ['incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore'], (string) $c->action, $fid) . '</td>'
                . '<td>' . self::select('severity', array_combine(MonitorRules::SEVERITIES, MonitorRules::SEVERITIES), (string) $c->severity, $fid) . '</td>'
                . '<td><input type="checkbox" name="enabled" value="1" form="' . $fid . '"' . ($c->enabled ? ' checked' : '') . ' aria-label="Enabled" /></td>'
                . '<td style="white-space: nowrap;">' . ($id ? '<button type="submit" form="' . $fid . '" class="btn btn-default btn-xs">Save</button> <button type="submit" form="' . $fid . 'd" class="btn btn-link btn-xs" aria-label="Remove check">Remove</button>'
                    : '<button type="submit" form="' . $fid . '" class="btn btn-primary btn-xs"><i class="fas fa-plus"></i> Add</button>') . '</td></tr>';
        }

        return $forms . $h . '</tbody></table></div></div>';
    }

    /** The "Test now" result: each call, what the login may read, each check and what the rules would do. */
    private static function testPanel(array $t, array $ctx): string
    {
        if (empty($t['ok'])) {
            return '<div class="alert alert-warning">' . self::e($t['message'] ?? 'Test failed.') . '</div>';
        }
        $sid = (int) $t['server_id'];
        $h = '<div style="border: 2px solid #805ad5; border-radius: 6px; padding: 12px; margin-bottom: 18px;"><h4 style="margin-top: 0;"><i class="fas fa-vial"></i> Test now: ' . DisplayText::label($t['server'])
            . ' <span class="text-muted" style="font-size: 12px; font-weight: normal;">(' . self::e($t['type']) . ', ' . (int) $t['ms'] . ' ms, nothing saved, no incident opened)</span></h4>'
            . '<p style="margin: 4px 0;"><strong>Reachable:</strong> ' . ($t['reachable'] ? 'yes' : 'no' . ($t['error'] !== '' ? ' (' . self::e($t['error']) . ')' : ''))
            . ($t['access'] !== '' ? ' · <strong>Login level:</strong> ' . self::e($t['access']) : '') . '</p>'
            . '<p style="margin: 4px 0;"><strong>What Sahdev can read:</strong><br>' . self::readable(['sources' => $t['sources'], 'notes' => $t['notes']]) . '</p>';
        $h .= '<details open><summary style="cursor: pointer; font-weight: 600;">Calls made (' . count($t['calls']) . ')</summary><div class="table-responsive"><table class="table table-condensed" style="font-size: 12px; margin: 4px 0;"><thead><tr><th>Call (keys removed)</th><th>HTTP</th><th>Time</th><th>Answer</th></tr></thead><tbody>';
        foreach ($t['calls'] as $c) {
            $answer = (string) ($c['answer'] ?? '') !== '' ? $c['answer'] : ($c['ok'] ? 'OK' : ($c['error'] !== '' ? $c['error'] : 'failed'));
            $h .= '<tr><td style="word-break: break-all;">' . self::e($c['call']) . (!empty($c['auth']) ? ' <span class="text-muted">(' . self::e($c['auth']) . ')</span>' : '') . '</td><td>' . ((int) $c['code'] ?: '-') . '</td><td>' . (int) $c['ms'] . ' ms</td>'
                . '<td>' . ($c['ok'] && strpos($answer, 'WHM: OK') !== false || $answer === 'OK' ? '<span class="text-success">' . self::e($answer) . '</span>' : '<span class="text-danger">' . self::e($answer) . '</span>') . '</td></tr>';
        }
        $h .= '</tbody></table></div></details>';
        $h .= '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px; margin: 4px 0;"><thead><tr><th>Check</th><th>Now</th><th>Rule in force</th><th>What the rules do</th>'
            . (!empty($ctx['can_manage']) ? '<th>On this server</th>' : '') . '</tr></thead><tbody>';
        foreach ($t['checks'] as $c) {
            $now = $c['state'] === 'unknown' ? 'Could not be read' : ($c['value'] !== null && !in_array($c['kind'], MonitorRules::STATE_KINDS, true)
                ? self::num($c['value']) . ($c['kind'] === 'load' ? '× CPUs' : '%') : (['ok' => 'Up', 'problem' => 'Down', 'off' => 'Off'][$c['state']] ?? $c['state']));
            $inForce = $c['rules'] ? implode('<br>', array_map(function ($r) { return ($r->server_id !== null ? 'This server: ' : 'Template: ') . self::e(MonitorRules::describe($r)); }, $c['rules'])) : '<span class="text-muted">No rule</span>';
            $tone = $c['level'] === 'incident' ? 'danger' : ($c['level'] === 'warning' ? 'warning' : 'success');
            $h .= '<tr><td>' . DisplayText::label(($c['kind'] === 'disk' ? 'Disk ' : ($c['kind'] === 'custom' ? 'Custom: ' : '')) . $c['name']) . '</td>'
                . '<td>' . self::e($now) . ($c['detail'] !== '' && $c['kind'] !== 'disk' ? ' <span class="text-muted">' . self::e(mb_strimwidth((string) $c['detail'], 0, 140, '…')) . '</span>' : '') . '</td>'
                . '<td>' . $inForce . '</td><td><span class="text-' . $tone . '">' . self::e($c['verdict']) . '</span></td>';
            if (!empty($ctx['can_manage'])) {
                $sel = '<select name="rule_action" class="form-control input-sm" style="width: auto;" aria-label="On this server">';
                foreach (['template' => 'Follow template', 'incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore'] as $v => $l) {
                    $sel .= '<option value="' . $v . '">' . $l . '</option>';
                }
                $h .= '<td>' . self::form('override', ['server_id' => $sid, 'kind' => $c['kind'], 'name' => $c['name']], $ctx, $sel . '</select> <button type="submit" class="btn btn-default btn-xs">Save</button>', 'display: flex; gap: 4px; align-items: center;') . '</td>';
            }
            $h .= '</tr>';
        }

        return $h . '</tbody></table></div></div>';
    }

    /** A template's rules, each row its own form (HTML form attribute), plus an add row. */
    private static function rulesTable(array $rules, array $ctx, array $owner, string $datalist): string
    {
        $manage = !empty($ctx['can_manage']);
        $h = '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px; margin: 8px 0 0;"><thead><tr><th>What</th><th>Limit</th><th>For (min)</th><th>Action</th><th>Severity</th>'
            . ($manage ? '<th></th>' : '') . '</tr></thead><tbody>';
        $forms = '';
        foreach ($rules as $r) {
            $fid = 'sdvMonRule' . (int) $r->id;
            if (!$manage) {
                $h .= '<tr><td>' . self::what($r->kind, $r->pattern) . '</td><td colspan="4">' . self::e(MonitorRules::describe($r)) . '</td></tr>';
                continue;
            }
            $forms .= '<form method="post" action="' . $ctx['action_url'] . '" id="' . $fid . '">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="rule_save" />'
                . '<input type="hidden" name="id" value="' . (int) $r->id . '" /><input type="hidden" name="kind" value="' . self::e($r->kind) . '" /><input type="hidden" name="pattern" value="' . self::e($r->pattern) . '" /></form>'
                . '<form method="post" action="' . $ctx['action_url'] . '" id="' . $fid . 'd">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="rule_delete" /><input type="hidden" name="id" value="' . (int) $r->id . '" /></form>';
            $h .= '<tr><td>' . self::what($r->kind, $r->pattern) . '</td><td>' . self::limit($r->kind, $r->threshold, $fid) . '</td>'
                . '<td><input type="number" name="for_minutes" form="' . $fid . '" min="0" max="1440" value="' . (int) $r->for_minutes . '" class="form-control input-sm" style="width: 75px;" aria-label="Minutes" /></td>'
                . '<td>' . self::select('rule_action', ['incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore'], $r->action, $fid) . '</td>'
                . '<td>' . self::select('severity', array_combine(MonitorRules::SEVERITIES, MonitorRules::SEVERITIES), $r->severity, $fid) . '</td>'
                . '<td style="white-space: nowrap;"><button type="submit" form="' . $fid . '" class="btn btn-default btn-xs">Save</button> <button type="submit" form="' . $fid . 'd" class="btn btn-link btn-xs" aria-label="Remove rule">Remove</button></td></tr>';
        }
        if ($manage) {
            $fid = 'sdvMonNew' . md5(json_encode($owner));
            $forms .= '<form method="post" action="' . $ctx['action_url'] . '" id="' . $fid . '">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="rule_save" /><input type="hidden" name="id" value="0" />';
            foreach ($owner as $k => $v) {
                $forms .= '<input type="hidden" name="' . self::e($k) . '" value="' . (int) $v . '" />';
            }
            $forms .= '</form>';
            $h .= '<tr><td style="display: flex; gap: 4px;">' . self::select('kind', ['service' => 'Service', 'disk' => 'Disk', 'load' => 'Load', 'memory' => 'Memory', 'swap' => 'Swap', 'reachable' => 'Reachable'], 'service', $fid)
                . '<input type="text" name="pattern" form="' . $fid . '" list="' . $datalist . '" placeholder="name, category: or *" class="form-control input-sm" style="width: 150px;" maxlength="128" aria-label="Which ones" /></td>'
                . '<td><input type="number" name="threshold" form="' . $fid . '" step="0.1" min="0" max="100" class="form-control input-sm" style="width: 75px;" placeholder="%" aria-label="Limit (disk, load, memory, swap)" /></td>'
                . '<td><input type="number" name="for_minutes" form="' . $fid . '" min="0" max="1440" value="10" class="form-control input-sm" style="width: 75px;" aria-label="Minutes" /></td>'
                . '<td>' . self::select('rule_action', ['incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore'], 'incident', $fid) . '</td>'
                . '<td>' . self::select('severity', array_combine(MonitorRules::SEVERITIES, MonitorRules::SEVERITIES), 'High', $fid) . '</td>'
                . '<td><button type="submit" form="' . $fid . '" class="btn btn-primary btn-xs"><i class="fas fa-plus"></i> Add</button></td></tr>';
        }

        return $forms . $h . '</tbody></table></div>';
    }

    private static function what(string $kind, string $pattern): string
    {
        if ($kind === 'service') {
            if ($pattern === '*') {
                return 'Any other service <span class="text-muted">(not decided yet)</span>';
            }
            if (strpos($pattern, 'category:') === 0) {
                $cat = substr($pattern, 9);
                return self::e((MonitorRules::CATEGORY_NAMES[$cat] ?? $cat) . ' services');
            }
            return 'Service ' . DisplayText::label($pattern);
        }
        if ($kind === 'custom') {
            return 'Custom check ' . DisplayText::label($pattern);
        }
        $names = ['disk' => 'Disk', 'load' => 'Load per CPU', 'memory' => 'Memory', 'swap' => 'Swap', 'reachable' => 'Server not reachable'];
        $base = $names[$kind] ?? ucfirst($kind);
        if ($kind === 'disk') {
            return $pattern === '*' ? 'Any disk' : 'Disk ' . DisplayText::label($pattern);
        }

        return self::e($base);
    }

    private static function limit(string $kind, $threshold, string $fid): string
    {
        if (in_array($kind, MonitorRules::STATE_KINDS, true)) {
            return '<span class="text-muted">When down</span>';
        }

        return '<span style="white-space: nowrap;">≥ <input type="number" name="threshold" form="' . $fid . '" step="0.1" min="0" max="100" value="' . self::e(self::num($threshold)) . '" class="form-control input-sm" style="width: 70px; display: inline-block;" aria-label="Limit" /> '
            . ($kind === 'load' ? '× CPUs' : '%') . '</span>';
    }

    private static function now($c): string
    {
        // 6.9.17: a check the panel stopped listing (a renamed service) shows when it was last seen, not a state.
        if (!empty($c->last_seen_at) && \Carbon\Carbon::parse((string) $c->last_seen_at)->lessThan(\Carbon\Carbon::now()->subDay())) {
            return '<span class="text-muted">Not reported since ' . self::e(substr((string) $c->last_seen_at, 0, 16)) . '</span>';
        }
        if ($c->state === 'unknown') {
            $t = '<span class="text-muted">Unknown</span>';
        } elseif ($c->value !== null && !in_array($c->kind, MonitorRules::STATE_KINDS, true)) {
            $t = self::e(self::num($c->value) . ($c->kind === 'load' ? '× CPUs' : '%'));
        } else {
            $t = ['ok' => 'Up', 'problem' => 'Down', 'off' => 'Off (not watched by the panel)'][$c->state] ?? self::e($c->state);
        }
        if ($c->kind === 'custom' && (string) $c->detail !== '') {
            $t .= ' <span class="text-muted">' . self::e(mb_strimwidth((string) $c->detail, 0, 120, '…')) . '</span>';
        }
        if ((int) $c->alerted === 1) {
            $t .= ' <span class="label label-danger">Incident</span>';
        } elseif ($c->level !== 'none') {
            $t .= ' <span class="label label-warning">' . ($c->level === 'incident' ? 'Waiting' : 'Warning') . '</span>';
        }
        if ($c->level !== 'none' && !empty($c->level_since)) {
            $t .= ' <span class="text-muted">since ' . self::e(substr((string) $c->level_since, 0, 16)) . '</span>';
        }
        if (!empty($c->dismissed)) {
            $t .= ' <span class="label label-default">' . ($c->dismissed === 'false_positive' ? 'False positive' : 'Resolved') . '</span>'
                . (!empty($c->dismissed_by) ? ' <span class="text-muted">by ' . self::e($c->dismissed_by) . '</span>' : '');
        }
        if (!empty($c->status_page_skip) && $c->level !== 'none') {
            $t .=' <span class="label label-default">Not on status page</span>';
        }

        return $t;
    }

    /** 6.9.17: close an open warning (resolved or false positive), and keep it off the status page or count it again. */
    private static function checkActions($c, int $sid, array $ctx): string
    {
        $h = '';
        $fields = ['server_id' => $sid, 'check_key' => (string) $c->check_key];
        if ($c->level !== 'none' && (int) $c->alerted !== 1) {
            $h .= self::form('check_dismiss', $fields + ['how' => 'resolved'], $ctx, '<button type="submit" class="btn btn-default btn-xs" title="Close this warning. It comes back only if the check fails again after it was fine.">Resolved</button>')
                . self::form('check_dismiss', $fields + ['how' => 'false_positive'], $ctx, '<button type="submit" class="btn btn-default btn-xs" title="Not a real problem: close it, and take its time off the status page\'s history.">False positive</button>');
        }
        if ($c->level !== 'none') {
            $skip = !empty($c->status_page_skip);
            $h .= self::form('check_status_page', $fields + ['skip' => $skip ? 0 : 1], $ctx, '<button type="submit" class="btn btn-default btn-xs"'
                . ($skip ? '>Count on status page' : ' title="The server shows as working on the status page while this lasts, and its time so far comes off the history.">Hide from status page') . '</button>');
        }

        return $h;
    }

    private static function select(string $name, array $options, string $selected, string $fid): string
    {
        $h = '<select name="' . $name . '" form="' . $fid . '" class="form-control input-sm" style="width: auto;" aria-label="' . str_replace('_', ' ', ucfirst($name)) . '">';
        foreach ($options as $v => $l) {
            $h .= '<option value="' . self::e($v) . '"' . ((string) $v === $selected ? ' selected' : '') . '>' . self::e($l) . '</option>';
        }

        return $h . '</select>';
    }

    private static function form(string $op, array $fields, array $ctx, string $inner, string $style = ''): string
    {
        $h = '<form method="post" action="' . $ctx['action_url'] . '" style="margin: 0;' . $style . '">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="' . $op . '" />';
        foreach ($fields as $k => $v) {
            $h .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e($v) . '" />';
        }

        return $h . $inner . '</form>';
    }

    /** 80 → "80", 2.50 → "2.5": trims decimals only. */
    private static function num($v): string
    {
        return $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
